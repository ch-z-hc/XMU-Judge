"""仅用本测试的合成程序检查试判诊断，不连接服务或读取题库。"""
from pathlib import Path
import runpy
import tempfile


sandbox = runpy.run_path(str(Path(__file__).resolve().parents[1] / 'scripts/build/sandbox.py'))
run = sandbox['run']
compile_program = sandbox['compile_program']
python = ['/usr/bin/python3', '-IB', '-c']


def check_compiler(folder):
    source = folder / 'broken.cpp'
    source.write_text('#error TEST_MARKER\n' * 100)
    compiler = ['/usr/bin/g++', '-std=gnu++23', '-fsyntax-only', str(source)]
    error = compile_program(compiler, False)
    assert error['status'] == 're' and error['compiler'] == compiler and error['compilerVersion']
    assert 'TEST_MARKER' in error['detail'] and len(error['detail'].splitlines()) <= 80
    assert len(error['detail'].encode()) <= 8192
    internal = compile_program(compiler, True)
    assert internal['status'] == 're' and 'compiler' not in internal and 'detail' not in internal


def check_timeout():
    cpu = run(python + ['import time\nwhile time.process_time() < .08: pass'], b'', .02, 256)
    assert cpu['status'] == 'tle' and cpu['timeout'] == 'cpu' and cpu['ms'] >= 70 and cpu['kb'] > 0
    wall = run(python + ['import time\ntime.sleep(10)'], b'', .1, 256)
    assert wall['status'] == 'tle' and wall['timeout'] == 'wall' and wall['wallMs'] >= 1200 and wall['kb'] > 0


def check_comparator(folder):
    checker = folder / 'checker'
    checker.write_text("""#!/usr/bin/python3 -IB
from pathlib import Path
import os, sys
message = Path(sys.argv[3]) / 'judgemessage.txt'
mode = sys.argv[4]
print('TEST_MARKER')
if mode == 'feedback':
    message.write_text('unexpected EOF in TEST_MARKER')
elif mode == 'stderr':
    print('Wrong output format TEST_MARKER', file=sys.stderr)
elif mode == 'symlink':
    message.symlink_to(sys.argv[2])
elif mode == 'fifo':
    os.mkfifo(message)
else:
    print('TEST_MARKER', file=sys.stderr)
sys.exit(43)
""")
    checker.chmod(0o700)
    for mode, reason in [('feedback', 'missing_output'), ('stderr', 'invalid_format'),
                         ('symlink', None), ('fifo', None), ('unknown', None)]:
        reply = run([str(checker), mode], b'', 2, 256, checker_files=(b'input', b'wrong answer TEST_MARKER'))
        assert reply['exitCode'] == 43 and reply.get('checkerReason') == reason
        assert 'TEST_MARKER' not in str(reply) and 'output' not in reply and 'detail' not in reply


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as directory:
        check_compiler(Path(directory))
        check_comparator(Path(directory))
        check_timeout()
    print('试判编译、比较器诊断和超时统计检查通过。')
