"""单题任务。标准输出只传递可展示的进度，不打印题面、程序或沙箱输出。"""
import hashlib
import json
import os
from pathlib import Path
import re
import signal
import sys
import time

sys.path.insert(0, str(Path(__file__).resolve().parent))
from generator import Hold, icpc_statement, programs
from sources import LoginRequired, load
from verify import Reject, verify


def emit(**msg):
    print(json.dumps(msg, ensure_ascii=False), flush=True)


def report(stage, percent, detail='', **values):
    emit(stage=stage, percent=percent, detail=detail, **values)


def save(path, data):
    temp = path.with_suffix('.part')
    temp.write_text(json.dumps(data, ensure_ascii=False))
    temp.replace(path)


def build(job, dest):
    store = Path(os.environ['XMU_QOJ_STORE'])
    store.mkdir(mode=0o700, parents=True, exist_ok=True)
    private = store / str(int(job['userid']))
    private.mkdir(mode=0o700, exist_ok=True)
    # 每位作者的构建记录保留 30 天，过期后下次构建时清理。
    for entry in private.glob('*.json'):
        if entry.stat().st_mtime < time.time() - 30 * 86400:
            entry.unlink()
    source, payload = job['source'], job['payload']
    if not re.fullmatch(r'(?:contest|problem)/[1-9]\d{0,7}', source):
        raise Hold('无效的 QOJ 来源。')
    cached = private / ('index-' + source.split('/')[-1] + '.json')
    account_page = job.get('account_page')
    indexed = account_page is None and not payload and source.startswith('problem/') and cached.is_file()
    if indexed and time.time() - cached.stat().st_mtime < 86400:
        report('读取题面', 6, '复用 24 小时内核实的公开索引')
        problem, origin = json.loads(cached.read_text())
    else:
        problem, origin = load(source, payload, store, report, account_page, job.get('account_pdf'))
        if origin.startswith('Codex'):
            save(cached, [problem, origin])
    if isinstance(problem, list):
        emit(contest=problem)
        return
    # 网页、PDF、补充文件和旧索引缓存共用同一份全量约束来造数、复核和打包。
    problem = problem | {'statement': icpc_statement(problem['statement'], report)}
    report('题面已核对', 15, f"{origin}，{len(problem['samples'])} 组样例", title=problem['title'])
    version = hashlib.sha256(json.dumps([problem, origin], ensure_ascii=False, sort_keys=True).encode()).hexdigest()
    # 复用同一作者相同题面版本的程序，仍重新编译、对拍并验题。
    saved = private / (version + '.json')
    feedback = ''
    for attempt in range(3):
        allow_legacy = False
        if not attempt and saved.exists():
            report('复用已验证程序', 36, '重新生成数据并验题')
            cached_build = json.loads(saved.read_text())
            bundle = cached_build['programs']
            allow_legacy = not cached_build.get('report', {}).get('validatorCompatible')
        else:
            bundle = programs(problem, report, feedback)
        try:
            result = verify(problem, bundle, report, dest, allow_legacy=allow_legacy)
        except Reject as e:
            if attempt == 2:
                raise Hold(f'两轮修复后仍未通过，{e}。')
            report('自动修复', 18, f'第 {attempt+1} / 2 轮，{e}')
            feedback = f'A previous build failed this check: {e}. Correct the issue without changing any limits or samples.'
            continue
        save(saved, {'problem': problem, 'origin': origin, 'programs': bundle,
                     'report': result, 'verified': int(time.time())})
        report('准备导入', 97, f"{result['count']} 个正式测试点，标程全部通过，错解已识别")
        emit(result=result | {'version': version})
        return


if __name__ == '__main__':
    os.umask(0o077)
    # Symfony 取消时先退出 Python，subprocess.run 会终止正在等待的 Codex 子进程。
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(143))
    try:
        build(json.load(sys.stdin), Path(sys.argv[1]))
    except LoginRequired:
        emit(login=True)
    except Hold as err:
        emit(blocked=str(err))
    except (OSError, TimeoutError):
        emit(failed='隔离编译或存储服务暂不可用，请检查服务后重试。')
    except Exception:
        emit(failed='题面或生成结果格式异常，无法完成验证。')
