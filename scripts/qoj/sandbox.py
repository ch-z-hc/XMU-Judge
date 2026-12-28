"""由 systemd 为每个程序启动独立的临时用户和文件系统。仅从已连接的本机套接字读取。"""
import json
import math
import os
import resource
import signal
import subprocess
import sys
import tempfile
import time
from pathlib import Path

MIB = 1024 * 1024


def reply(**data):
    print(json.dumps(data, ensure_ascii=False), flush=True)


def invoke(args, data, seconds, memory, compiling=False, validator=False):
    def limits():
        for kind, limit in [(resource.RLIMIT_CPU, math.ceil(seconds) + 1),
                            (resource.RLIMIT_AS, memory * MIB),
                            (resource.RLIMIT_FSIZE, (32 if compiling else 8) * MIB)]:
            resource.setrlimit(kind, (limit, limit))

    # Python 直接 fork 会把解释器内存计入峰值。由 GNU time 启动小进程，程序的 stderr 不进入统计。
    if not compiling:
        args = ['/usr/bin/time', '-q', '-f', '%M', '/bin/sh', '-c',
                'exec /usr/bin/prlimit --nproc=1:1 -- "$@" 2>/dev/null', 'run', *args]
    with tempfile.TemporaryFile() as src, tempfile.TemporaryFile() as out, tempfile.TemporaryFile() as peak:
        src.write(data.encode())
        del data
        src.seek(0)
        proc = subprocess.Popen(args, stdin=src, stdout=out, stderr=subprocess.DEVNULL if compiling else peak,
                                preexec_fn=limits, start_new_session=True,
                                env={'PATH': '/usr/bin:/bin', 'LANG': 'C', 'HOME': '/tmp'})
        deadline = time.monotonic() + seconds * 2 + 2
        wall_timeout = False
        while True:
            pid, status, usage = os.wait4(proc.pid, os.WNOHANG)
            if pid:
                break
            if time.monotonic() >= deadline:
                try:
                    os.killpg(proc.pid, signal.SIGKILL)
                except ProcessLookupError:
                    pass
                _, status, usage = os.wait4(proc.pid, 0)
                wall_timeout = True
                break
            time.sleep(.005)
        proc.returncode = os.waitstatus_to_exitcode(status)
        spent = usage.ru_utime + usage.ru_stime
        if wall_timeout or (not compiling and spent > seconds):
            return reply(error='timeout')
        if not compiling and proc.returncode == 128 + signal.SIGXFSZ and os.fstat(out.fileno()).st_size >= 8 * MIB:
            return reply(error='output_limit')
        if proc.returncode and not (validator and not compiling and proc.returncode == 1):
            return reply(error='compile' if compiling else 'runtime')
        out.seek(0)
        try:
            value = out.read(8 * MIB).decode()
        except UnicodeDecodeError:
            return reply(error='encoding')
        kb = usage.ru_maxrss
        if not compiling:
            peak.seek(0)
            kb = int(peak.read(32))
        reply(output=value, ms=round(spent * 1000), kb=kb, **({'exitCode': proc.returncode} if validator else {}))


def main():
    source = json.loads(sys.stdin.buffer.readline(160 * 1024))
    Path('main.cpp').write_text(source['code'])
    invoke(['/usr/bin/g++', '-O2', '-pipe', '-std=gnu++17', '-DONLINE_JUDGE', 'main.cpp', '-o', 'solution'],
           '', 20, 1536, True)
    while line := sys.stdin.buffer.readline(18 * MIB):
        run = json.loads(line)
        del line
        invoke(['./solution'], run.pop('input'), min(60.0, float(run['seconds'])), min(2048, int(run['memory'])),
               validator=run.get('validator') is True)


if __name__ == '__main__':
    try:
        os.chdir('/tmp')
        main()
    except (BrokenPipeError, ConnectionResetError):
        # 任务取消时对端会直接关闭套接字。退出时不要再次刷新已断开的输出流。
        os._exit(0)
