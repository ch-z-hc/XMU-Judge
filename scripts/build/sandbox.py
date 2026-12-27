"""单个出题程序的编译和多次运行。每个连接由 systemd 分配独立用户和私有临时文件系统。"""
import base64
import json
import math
import os
from pathlib import Path
import resource
import signal
import subprocess
import sys
import tempfile
import time

MIB = 1024 * 1024
LIMIT = 8 * MIB


def reply(**data):
    print(json.dumps(data, ensure_ascii=False), flush=True)


def run(args, data, seconds, memory, compiling=False):
    def restrict():
        for kind, bound in ((resource.RLIMIT_CPU, math.ceil(seconds) + 1),
                            (resource.RLIMIT_AS, memory * MIB),
                            (resource.RLIMIT_FSIZE, 32 * MIB if compiling else LIMIT + 1)):
            resource.setrlimit(kind, (bound, bound))
        if not compiling:
            resource.setrlimit(resource.RLIMIT_NPROC, (1, 1))

    with (tempfile.TemporaryDirectory() as cwd, tempfile.TemporaryFile() as src,
          tempfile.TemporaryFile() as out, tempfile.TemporaryFile() as err):
        src.write(data)
        src.seek(0)
        proc = subprocess.Popen(args, stdin=src, stdout=out, stderr=err, cwd=cwd,
                                env={'PATH': '/usr/bin:/bin', 'LANG': 'C.UTF-8', 'HOME': cwd},
                                start_new_session=True, preexec_fn=restrict)
        end = time.monotonic() + 2 * seconds + 1
        while True:
            pid, status, usage = os.wait4(proc.pid, os.WNOHANG)
            if pid:
                break
            if time.monotonic() >= end:
                try:
                    os.killpg(proc.pid, signal.SIGKILL)
                except ProcessLookupError:
                    pass
                proc.wait()
                return {'status': 'tle', 'ms': round(seconds * 1000)}
            time.sleep(.005)
        proc.returncode = os.waitstatus_to_exitcode(status)
        cpu = usage.ru_utime + usage.ru_stime
        result = {'status': 'ok', 'ms': round(cpu * 1000), 'kb': usage.ru_maxrss}
        if cpu > seconds or proc.returncode == -signal.SIGXCPU:
            result['status'] = 'tle'
        elif not compiling and (os.fstat(out.fileno()).st_size > LIMIT or proc.returncode == -signal.SIGXFSZ):
            result['status'] = 'ole'
        elif proc.returncode:
            result['status'] = 're'
            # 正数为程序的退出码，负数表示被信号终止。校验器拒绝输入与程序崩溃需分别提示。
            result['exitCode'] = proc.returncode
            err.seek(0)
            result['detail'] = err.read(1500).decode(errors='replace').strip()
        elif not compiling:
            out.seek(0)
            result['output'] = base64.b64encode(out.read(LIMIT)).decode('ascii')
        return result


def main():
    os.chdir('/tmp')
    spec = json.loads(sys.stdin.buffer.readline(1024 * 1024))
    lang = spec['lang']
    code = spec['code'].encode()
    if not 0 < len(code) <= 128 * 1024 or lang not in ('cpp', 'cpp23', 'py3'):
        return reply(status='re')
    if lang == 'py3':
        Path('main.py').write_bytes(code)
        program = ['/usr/bin/python3', '-IB', '/tmp/main.py']
        compiler = ['/usr/bin/python3', '-IB', '-m', 'py_compile', '/tmp/main.py']
    else:
        Path('main.cpp').write_bytes(code)
        program = ['/tmp/solution']
        compiler = ['/usr/bin/g++', '-O2', '-pipe', '-std=gnu++23' if lang == 'cpp23' else '-std=gnu++17',
                    '-DONLINE_JUDGE', '-I/usr/local/share/xmu-judge-build', '/tmp/main.cpp', '-o', program[0]]
    built = run(compiler, b'', 20, 1536, True)
    reply(**built)
    if built['status'] != 'ok':
        return
    while line := sys.stdin.buffer.readline(12 * MIB):
        msg = json.loads(line)
        data = base64.b64decode(msg['input'], validate=True)
        args = msg['args']
        if (len(data) > LIMIT or not isinstance(args, list) or len(args) > 100 or
                any(not isinstance(a, str) or '\0' in a or len(a) > 1024 for a in args)):
            return reply(status='re')
        reply(**run(program + args, data, max(.01, min(float(msg['seconds']), 60)),
                    max(1, min(int(msg['memory']), 2048))))


if __name__ == '__main__':
    try:
        main()
    except (BrokenPipeError, ConnectionResetError):
        os._exit(0)
    except (OSError, ValueError, TypeError, KeyError):
        reply(status='error')
