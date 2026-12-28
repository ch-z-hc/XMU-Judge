"""单个出题程序的编译和多次运行。每个连接由 systemd 分配独立用户和私有临时文件系统。"""
import base64
import json
import math
import os
from pathlib import Path
import resource
import signal
import stat
import subprocess
import sys
import tempfile
import time

MIB = 1024 * 1024
LIMIT = 8 * MIB
INPUT_LIMIT = 32 * MIB
OUTPUT_LIMIT = 64 * MIB


def reply(**data):
    payload = data.pop('payload', None)
    if payload is not None:
        data['outputSize'] = len(payload)
    print(json.dumps(data, ensure_ascii=False), flush=True)
    if payload is not None:
        sys.stdout.buffer.write(payload)
        sys.stdout.buffer.flush()


def checker_reason(feedback, err):
    # 比较器可回显任意输入或答案。只识别固定类别，反馈文件也可能是符号链接或管道。
    err.seek(0)
    text = err.read(1024)
    try:
        directory = os.open(feedback, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            fd = os.open('judgemessage.txt', os.O_RDONLY | os.O_NONBLOCK | os.O_NOFOLLOW, dir_fd=directory)
            try:
                if stat.S_ISREG(os.fstat(fd).st_mode):
                    text += b'\n' + os.read(fd, 1024)
            finally:
                os.close(fd)
        finally:
            os.close(directory)
    except OSError:
        pass
    text = text.decode('utf-8', errors='replace').lower()
    for category, phrases in (
        ('missing_output', ('unexpected eof', 'premature end', 'unexpected end', 'missing output',
                            '输出不足', '缺少输出', '输出不完整', '输出过少', '输出提前结束')),
        ('extra_output', ('extra output', 'extra token', 'trailing output', 'extra information',
                          '多余输出', '输出多余', '额外输出', '输出过多')),
        ('invalid_format', ('wrong output format', 'presentation error', 'invalid format',
                            '格式错误', '格式不正确', '格式不符')),
        ('out_of_range', ('out of range', 'violates the range', 'outside the range',
                          '超出范围', '超出取值范围', '不在范围内', '越界')),
        ('precision', ('tolerance', 'relative error', 'absolute error', '精度', '相对误差', '绝对误差')),
        ('not_connected', ('graph is disconnected', 'graph is not connected', '图不连通', '不是连通图', '图未连通')),
        ('wrong_value', ('wrong answer', 'wrong value', 'mismatch', 'does not match',
                         '答案错误', '答案不正确', '答案不匹配', '输出错误', '与答案不符')),
    ):
        if any(phrase in text for phrase in phrases):
            return category
    return None


def run(args, data, seconds, memory, compiling=False, checker_files=None, output_limit=LIMIT):
    if type(output_limit) is not int or not 0 < output_limit <= OUTPUT_LIMIT:
        raise ValueError('Invalid output limit')
    file_limit = 32 * MIB if compiling else output_limit + 1
    if checker_files is not None:
        # 比较器的反馈可能包含两份完整答案，标准输出仍单独按 output_limit 检查。
        file_limit = min(OUTPUT_LIMIT, max(file_limit, len(checker_files[1]) + len(data) + 4096))

    def restrict():
        for kind, bound in ((resource.RLIMIT_CPU, math.ceil(seconds) + 1),
                            (resource.RLIMIT_AS, memory * MIB),
                            (resource.RLIMIT_FSIZE, file_limit)):
            resource.setrlimit(kind, (bound, bound))
        if not compiling:
            resource.setrlimit(resource.RLIMIT_NPROC, (1, 1))

    with (tempfile.TemporaryDirectory() as cwd, tempfile.TemporaryFile() as src,
          tempfile.TemporaryFile() as out, tempfile.TemporaryFile() as err):
        if checker_files is not None:
            # 比较器与待测程序各自使用独立的连接和文件系统。每个测试点重新创建反馈目录。
            input_path, answer_path, feedback = (Path(cwd, name) for name in ('input', 'answer', 'feedback'))
            input_path.write_bytes(checker_files[0])
            answer_path.write_bytes(checker_files[1])
            feedback.mkdir()
            args = [args[0], str(input_path), str(answer_path), str(feedback) + '/', *args[1:]]
        src.write(data)
        src.seek(0)
        proc = subprocess.Popen(args, stdin=src, stdout=out, stderr=err, cwd=cwd,
                                env={'PATH': '/usr/bin:/bin', 'LANG': 'C.UTF-8', 'HOME': cwd, 'TMPDIR': cwd},
                                start_new_session=True, preexec_fn=restrict)
        start = time.monotonic()
        end = start + 2 * seconds + 1
        wall_timeout = False
        while True:
            pid, status, usage = os.wait4(proc.pid, os.WNOHANG)
            if pid:
                break
            if time.monotonic() >= end:
                try:
                    os.killpg(proc.pid, signal.SIGKILL)
                except ProcessLookupError:
                    pass
                _, status, usage = os.wait4(proc.pid, 0)
                wall_timeout = True
                break
            time.sleep(.005)
        proc.returncode = os.waitstatus_to_exitcode(status)
        cpu = usage.ru_utime + usage.ru_stime
        result = {'status': 'ok', 'ms': round(cpu * 1000), 'kb': usage.ru_maxrss}
        if wall_timeout or cpu > seconds or proc.returncode == -signal.SIGXCPU:
            result.update(status='tle', timeout='wall' if wall_timeout else 'cpu',
                          wallMs=round((time.monotonic() - start) * 1000))
        elif not compiling and (os.fstat(out.fileno()).st_size > output_limit or proc.returncode == -signal.SIGXFSZ):
            result['status'] = 'ole'
        elif checker_files is not None:
            result['exitCode'] = proc.returncode
            if proc.returncode == 43:
                reason = checker_reason(feedback, err)
                if reason:
                    result['checkerReason'] = reason
        elif proc.returncode:
            result['status'] = 're'
            # 正数为程序的退出码，负数表示被信号终止。校验器拒绝输入与程序崩溃需分别提示。
            result['exitCode'] = proc.returncode
            err.seek(0)
            if compiling:
                result['detail'] = '\n'.join(err.read(8192).decode(errors='replace').splitlines()[:80]).strip()
            else:
                result['detail'] = err.read(1500).decode(errors='replace').strip()
        elif not compiling:
            out.seek(0)
            if output_limit > LIMIT:
                # 大答案紧跟响应头传输，避免多份 Base64 和 JSON 同时驻留内存。
                result['payload'] = out.read(output_limit)
            else:
                result['output'] = base64.b64encode(out.read(output_limit)).decode('ascii')
        return result


def read_file(size, limit):
    if type(size) is not int or not 0 <= size <= limit:
        raise ValueError('Invalid file size')
    data = sys.stdin.buffer.read(size)
    if len(data) != size:
        raise ValueError('Incomplete file')
    return data


def execute(program, checker, msg):
    args = msg['args']
    if (not isinstance(args, list) or len(args) > 100 or
            any(not isinstance(a, str) or '\0' in a or len(a) > 1024 for a in args)):
        raise ValueError('Invalid arguments')
    # 大输入和比较器的文件按声明长度紧跟在 JSON 行后面，逐点释放，不复制成 Base64。
    if checker:
        input_size, answer_size, output_size = msg['sizes']
        files = read_file(input_size, INPUT_LIMIT), read_file(answer_size, OUTPUT_LIMIT)
        return run(program + args, read_file(output_size, OUTPUT_LIMIT), 30, 2048, checker_files=files)
    if 'sizes' in msg:
        size, = msg['sizes']
        data = read_file(size, INPUT_LIMIT)
    else:
        data = base64.b64decode(msg['input'], validate=True)
        if len(data) > LIMIT:
            raise ValueError('Invalid file size')
    return run(program + args, data, max(.01, min(float(msg['seconds']), 60)),
               max(1, min(int(msg['memory']), 2048)), output_limit=msg.get('outputLimit', LIMIT))


def compile_program(compiler, checker):
    built = run(compiler, b'', 20, 1536, True)
    if checker:
        built.pop('detail', None)
    elif built['status'] != 'ok':
        built['compiler'] = compiler
        try:
            version = subprocess.run([compiler[0], '--version'], stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                                     stderr=subprocess.DEVNULL, timeout=2, check=True)
            built['compilerVersion'] = version.stdout[:200].decode(errors='replace').partition('\n')[0]
        except (OSError, subprocess.SubprocessError):
            pass
    return built


def main():
    # DynamicUser 的 PrivateTmp 会覆盖 /tmp 挂载，编译和运行共用独立的内存盘。
    work = Path('/srv')
    if not work.is_mount():
        return reply(status='error')
    os.chdir(work)
    tempfile.tempdir = str(work)
    spec = json.loads(sys.stdin.buffer.readline(1024 * 1024))
    lang = spec['lang']
    code = spec['code'].encode()
    if not 0 < len(code) <= 128 * 1024 or lang not in ('cpp', 'cpp23', 'py3', 'checker'):
        return reply(status='re')
    if lang == 'py3':
        source = work / 'main.py'
        source.write_bytes(code)
        program = ['/usr/bin/python3', '-IB', str(source)]
        compiler = ['/usr/bin/python3', '-IB', '-m', 'py_compile', str(source)]
    else:
        source = work / 'main.cpp'
        source.write_bytes(code)
        program = [str(work / 'solution')]
        compiler = ['/usr/bin/g++', '-O2', '-pipe', '-std=gnu++23' if lang == 'cpp23' else '-std=gnu++17']
        if lang != 'checker':
            compiler.append('-DONLINE_JUDGE')
        compiler.extend(['-I/usr/local/share/xmu-judge-build', str(source), '-o', program[0]])
    built = compile_program(compiler, lang == 'checker')
    reply(**built)
    if built['status'] != 'ok':
        return
    while line := sys.stdin.buffer.readline(12 * MIB):
        if not line.endswith(b'\n'):
            return reply(status='error')
        reply(**execute(program, lang == 'checker', json.loads(line)))


if __name__ == '__main__':
    try:
        main()
    except (BrokenPipeError, ConnectionResetError):
        os._exit(0)
    except (OSError, ValueError, TypeError, KeyError):
        reply(status='error')
