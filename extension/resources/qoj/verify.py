"""通过本机隔离服务编译、对拍、筛选数据并用最终题包验题。"""
import contextlib
import hashlib
import io
import json
import os
from pathlib import Path
import socket
import zipfile

from generator import Hold

MIB = 1024 * 1024
ROLES = {'solution': '标程', 'reference': '复核解', 'brute': '暴力解',
         'generator': '造数器', 'validator': '校验器', 'wrong': '错解'}


class Reject(Exception):
    """验收失败，允许 Codex 根据阶段和种子重新生成。"""


class Program:
    def __init__(self, stack, role, code):
        self.role = ROLES[role]
        self.validator = role == 'validator'
        self.requires_text = role == 'generator'
        self.peak = 0
        if not 10 <= len(code.encode()) <= 65000:
            raise Reject(self.role + '源码长度异常')
        self.sock = stack.enter_context(socket.socket(socket.AF_UNIX))
        self.sock.settimeout(130)
        self.sock.connect(os.getenv('XMU_QOJ_SOCKET', '/run/xmu-judge-qoj-run.sock'))
        self.reader = stack.enter_context(self.sock.makefile('rb'))
        self.request(code=code)

    def request(self, **msg):
        self.sock.sendall(json.dumps(msg, ensure_ascii=False).encode() + b'\n')
        line = self.reader.readline(18 * MIB)
        if not line.endswith(b'\n'):
            raise Hold('隔离服务异常退出或程序输出超限，请检查沙箱。')
        result = json.loads(line)
        if 'error' in result:
            error = {'timeout': '超时', 'runtime': '运行错误', 'compile': '编译失败',
                     'encoding': '输出编码错误', 'output_limit': '输出超过 8 MiB 上限'}
            raise Reject(self.role + error.get(result['error'], '执行失败'))
        return result

    def __call__(self, text, seconds=5, memory=1024):
        result = self.request(input=text, seconds=seconds, memory=memory, validator=self.validator)
        self.peak = max(self.peak, result['ms'])
        output = result['output']
        if len(output.encode()) >= 8 * MIB:
            raise Hold(self.role + '输出已达到单文件上限，请处理大文件。')
        if (self.requires_text and not output.strip()) or '\0' in output:
            raise Reject(self.role + '输出为空或含异常字符')
        if self.validator:
            return result.get('exitCode', 0), normalized(output)
        return output


def normalized(text):
    # 使用较严格的 token 比较。错解仅大小写不同不计为成功识别。
    return ' '.join(text.split())


def key(text):
    return hashlib.sha256(normalized(text).encode()).digest()


def build(problem, cases):
    stream = io.BytesIO()
    used = 0
    with zipfile.ZipFile(stream, 'w') as z:
        def put(path, text):
            nonlocal used
            data = text.encode()
            used += len(data)
            if len(data) > 8 * MIB or used > 32 * MIB:
                raise Hold('完整数据超过题包大小限制，需要大文件导入。')
            z.writestr(zipfile.ZipInfo(path), data, compress_type=zipfile.ZIP_DEFLATED)

        put('domjudge-problem.ini', f"short-name = Q{problem['id']}\ntimelimit = {problem['time']}\n")
        put('problem.yaml', 'name: ' + json.dumps(problem['title'], ensure_ascii=False)
            + f"\nlimits:\n  memory: {problem['memory']}\n  output: 8\n")
        put('problem_statement/problem.txt', problem['statement'].rstrip() + '\n')
        for group, rows in [('sample', problem['samples']), ('secret', cases)]:
            for i, row in enumerate(rows, 1):
                put(f'data/{group}/{i:04d}.in', row['input'])
                put(f'data/{group}/{i:04d}.ans', row['output'])
    if len(stream.getbuffer()) > 8 * MIB:
        raise Hold('压缩题包超过 8 MiB，需要大文件导入。')
    return stream.getvalue()


def fit(problem, cases):
    try:
        return build(problem, cases)
    except Hold:
        # 仅压缩冗余覆盖。保留各类代表点、极限规模和至少一个确能卡掉错解的反例。
        keep = {next(i for i, row in enumerate(cases) if row['hit'])}
        for mode in {row['seed'].split()[0] for row in cases}:
            keep.add(next(i for i, row in enumerate(cases) if row['seed'].startswith(mode + ' ')))
        candidates = [i for i in range(len(cases)) if i not in keep]
        candidates.sort(key=lambda i: len(cases[i]['input']) + len(cases[i]['output']), reverse=True)
        removed = set()
        for i in candidates:
            removed.add(i)
            reduced = [r for j, r in enumerate(cases) if j not in removed]
            try:
                blob = build(problem, reduced)
            except Hold:
                continue
            cases[:] = reduced
            return blob
        raise


def verify(problem, sources, report, dest, *, allow_legacy=False):
    if len({normalized(sources[role]) for role in ROLES}) != len(ROLES):
        raise Reject('部分程序重复，不能独立复核')
    with contextlib.ExitStack() as stack:
        run = {}
        for i, role in enumerate(ROLES):
            report('隔离编译', 45 + i, f'第 {i+1} / {len(ROLES)} 个程序，{ROLES[role]}')
            run[role] = Program(stack, role, sources[role])
        sol, check, brute = run['solution'], run['reference'], run['brute']
        validator, gen, wrong = run['validator'], run['generator'], run['wrong']
        samples = problem['samples']
        report('检查公开样例', 51, f'共 {len(samples)} 组，检查校验器和各解法')
        empty = validator('')
        # 旧缓存只凭输出判定，不能直接作为按退出码判定的验题校验器。
        legacy = allow_legacy and empty == (0, 'INVALID')
        accepted = {(0, 'OK')} if legacy else {(0, ''), (0, 'OK')}
        rejected = {(0, 'INVALID')} if legacy else {(1, ''), (1, 'INVALID')}
        if empty not in rejected:
            raise Reject('校验器未识别空输入')
        for row in samples:
            text = row['input']
            if validator(text) not in accepted or validator(text + '\n__XMU_INVALID__\n') not in rejected:
                raise Reject('校验器误拒样例或未识别尾部多余内容')
            for fn in (sol, check, wrong):
                if normalized(fn(text)) != normalized(row['output']):
                    raise Reject(fn.role + '与公开样例不符')
        seen = {key(row['input']) for row in samples}
        cases, counts = [], {}
        strong = small = 0
        plans = [('small', 32, '小规模对拍'), ('edge', 6, '边界数据'), ('attack', 4, '错解反例'),
                 ('random', 5, '随机数据'), ('max', 1, '极限数据')]
        planned = sum(total for _, total, _ in plans)
        done = 0
        for mode, total, stage in plans:
            for seed in range(1, total + 1):
                hint = f'{mode} {seed}'
                if seed == 1 or seed % 4 == 0 or seed == total:
                    report(stage, 53 + done * 29 // planned, f'正在验证第 {seed} / {total} 组，已选 {len(cases)} 个正式测试点')
                try:
                    text = gen(hint + '\n')
                    if validator(text) not in accepted:
                        raise Reject('生成的输入不合法')
                    answer = sol(text, max(3, problem['time']), problem['memory'])
                    if normalized(answer) != normalized(check(text, max(8, problem['time']), 2048)):
                        raise Reject('标程和独立复核解结果不一致')
                    if mode == 'small':
                        if normalized(answer) != normalized(brute(text, 2)):
                            raise Reject('标程和暴力解结果不一致')
                        small += 1
                    done += 1
                    # 例如仅含根的树可以没有任何查询结果。先对拍，再跳过纯空答案文件。
                    if not normalized(answer):
                        continue
                    fingerprint = key(text)
                    if fingerprint in seen:
                        continue
                    seen.add(fingerprint)
                    bad = normalized(wrong(text, max(3, problem['time']), problem['memory']))
                    hit = bool(bad) and bad.casefold() != normalized(answer).casefold()
                except Reject as exc:
                    # 只保存失败种子，绝不把输入、模型输出或编译日志写入任务详情。
                    raise Reject(f'{hint}，{exc}')
                counts[mode] = counts.get(mode, 0) + 1
                if mode != 'small' or counts[mode] <= 4:
                    cases.append(dict(input=text, output=answer, seed=hint, hit=hit))
                    strong += int(hit)
                elif hit and not strong:
                    cases[-1] = dict(input=text, output=answer, seed=hint, hit=True)
                    strong += 1
        if not strong:
            raise Reject('样例可通过的错解仍通过全部正式数据，需要补充针对性反例')
        if not counts.get('max') or len(cases) < 3 or counts.get('small', 0) < 2:
            raise Reject('极限数据重复或有效输入的多样性不足')
        blob = fit(problem, cases)
        strong = sum(row['hit'] for row in cases)
        report('打包', 83, f'{small} 组对拍通过，{len(cases)} 个正式测试点，{strong} 个可识别错解')
        with zipfile.ZipFile(io.BytesIO(blob)) as z:
            files = [s for s in z.namelist() if s.endswith('.in')]
            killed = False
            for i, name in enumerate(files, 1):
                text, answer = z.read(name).decode(), z.read(name[:-3] + '.ans').decode()
                report('隔离验题', 84 + 12 * (i-1) // len(files), f'测试点 {i} / {len(files)}，按题目时空限制回放')
                out = sol(text, problem['time'], problem['memory'])
                if normalized(out) != normalized(answer):
                    raise Reject('验题结果与打包答案不一致')
                bad = normalized(wrong(text, problem['time'], problem['memory']))
                if bad and bad.casefold() != normalized(answer).casefold():
                    killed = True
            if not killed:
                raise Reject('错解未被最终题包识别')
        Path(dest).write_bytes(blob)
        return {'count': len(cases), 'samples': len(samples), 'peak': sol.peak, 'validatorCompatible': not legacy,
                'digest': hashlib.sha256(blob).hexdigest(), 'seeds': [r['seed'] for r in cases]}
