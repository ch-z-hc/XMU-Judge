"""由 systemd 为每个程序启动独立的临时用户和文件系统。仅从已连接的本机套接字读取。"""
import json
import math
import os
import resource
import signal
import subprocess
import sys
import tempfile
from pathlib import Path

MIB = 1024 * 1024


def reply(**data):
    print(json.dumps(data, ensure_ascii=False), flush=True)


def invoke(args, data, seconds, memory, compiling=False):
    def limits():
        for kind, limit in [(resource.RLIMIT_CPU, math.ceil(seconds) + 1),
                            (resource.RLIMIT_AS, memory * MIB),
                            (resource.RLIMIT_FSIZE, (32 if compiling else 8) * MIB)]:
            resource.setrlimit(kind, (limit, limit))
        if not compiling:
            resource.setrlimit(resource.RLIMIT_NPROC, (1, 1))

    with tempfile.TemporaryFile() as out:
        proc = subprocess.Popen(args, stdin=subprocess.PIPE, stdout=out, stderr=subprocess.DEVNULL,
                                preexec_fn=limits, start_new_session=True,
                                env={'PATH': '/usr/bin:/bin', 'LANG': 'C', 'HOME': '/tmp'})
        try:
            proc.communicate(data.encode(), timeout=seconds * 2 + 2)
        except subprocess.TimeoutExpired:
            os.killpg(proc.pid, signal.SIGKILL)
            proc.wait()
            return reply(error='timeout')
        usage = resource.getrusage(resource.RUSAGE_CHILDREN)
        elapsed = usage.ru_utime + usage.ru_stime
        spent = elapsed - invoke.previous
        invoke.previous = elapsed
        if proc.returncode:
            return reply(error='compile' if compiling else 'runtime')
        if not compiling and spent > seconds:
            return reply(error='timeout')
        out.seek(0)
        try:
            value = out.read(8 * MIB).decode()
        except UnicodeDecodeError:
            return reply(error='encoding')
        reply(output=value, ms=round(spent * 1000), kb=usage.ru_maxrss)


def main():
    os.chdir('/tmp')
    source = json.loads(sys.stdin.buffer.readline(160 * 1024))
    Path('main.cpp').write_text(source['code'])
    invoke.previous = 0
    invoke(['/usr/bin/g++', '-O2', '-pipe', '-std=gnu++17', '-DONLINE_JUDGE', 'main.cpp', '-o', 'solution'],
           '', 20, 1536, True)
    while line := sys.stdin.buffer.readline(18 * MIB):
        run = json.loads(line)
        invoke(['./solution'], run['input'], min(60.0, float(run['seconds'])), min(2048, int(run['memory'])))


if __name__ == '__main__':
    try:
        main()
    except (BrokenPipeError, ConnectionResetError):
        # 任务取消时对端会直接关闭套接字。退出时不要再次刷新已断开的输出流。
        os._exit(0)
