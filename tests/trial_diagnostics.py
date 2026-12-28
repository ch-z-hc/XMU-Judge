"""仅用本测试的合成程序检查验题诊断，不连接服务或读取题库。"""
from pathlib import Path
import base64
import json
import runpy
import subprocess
import sys
import tempfile


sandbox = runpy.run_path(str(Path(__file__).resolve().parents[1] / 'scripts/build/sandbox.py'))
run = sandbox['run']
compile_program = sandbox['compile_program']
python = ['/usr/bin/python3', '-IB', '-c']


def check_schema():
    schema = runpy.run_path(str(Path(__file__).resolve().parents[1] / 'scripts/build/assist.py'))['response_schema']
    for fields in (['validator'], ['solution', 'trial.ac', 'trial.wa', 'seeds'], [], ['generator']):
        response = schema({'editable': fields})
        assert set(response['required']) == set(response['properties'])
        path = response['properties']['changes']['items']['properties']['path']
        assert path == ({'type': 'string', 'enum': fields} if fields else {'type': 'string'})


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


def check_output():
    mib = 1024 * 1024
    size = 9 * mib
    producer = python + [f"import sys; sys.stdout.buffer.write(b'x' * {size})"]
    assert run(producer, b'', 3, 256)['status'] == 'ole'
    assert run(producer, b'', 3, 256, output_limit=size - 1)['status'] == 'ole'
    result = run(producer, b'', 3, 256, output_limit=size)
    assert result['status'] == 'ok' and result['payload'] == b'x' * size and 'output' not in result
    for limit in [0, -1, True, '10', 64 * mib + 1]:
        try:
            run(producer, b'', 3, 256, output_limit=limit)
        except ValueError:
            continue
        raise AssertionError('非法上限被接受')
    script = Path(__file__).resolve().parents[1] / 'scripts/build/sandbox.py'
    runner = """import runpy,sys,json
s = runpy.run_path(sys.argv[1])
for line in sys.stdin.buffer:
    s['reply'](**s['execute']([sys.executable, '-IB', '-c', 'import sys;sys.stdout.buffer.write(b"x"*int(sys.argv[1]))'],
                               False, json.loads(line)))
"""
    data = b''.join(json.dumps(dict(input='', args=[str(n)], seconds=3, memory=256, outputLimit=limit)).encode() + b'\n'
                    for n, limit in [(size, size), (0, size), (3, 3)])
    response = subprocess.check_output([sys.executable, '-IB', '-c', runner, script], input=data)
    for n in (size, 0):
        header, rest = response.split(b'\n', 1)
        assert json.loads(header)['outputSize'] == n and rest[:n] == b'x' * n
        response = rest[n:]
    assert base64.b64decode(json.loads(response)['output']) == b'xxx'


def check_comparator(folder):
    checker = folder / 'checker'
    checker.write_text("""#!/usr/bin/python3 -IB
from pathlib import Path
import os, sys
message = Path(sys.argv[3]) / 'judgemessage.txt'
mode = sys.argv[4]
print('TEST_MARKER')
if mode == 'feedback':
    message.write_text(sys.argv[5] + ' TEST_MARKER')
elif mode in ('long-feedback', 'long-stdout'):
    data = b'Wrong answer ' + Path(sys.argv[2]).read_bytes() + sys.stdin.buffer.read()
    if mode == 'long-feedback':
        message.write_bytes(data)
    else:
        sys.stdout.buffer.write(data)
elif mode == 'stderr':
    print(sys.argv[5] + ' TEST_MARKER', file=sys.stderr)
elif mode == 'symlink':
    message.symlink_to(sys.argv[2])
elif mode == 'fifo':
    os.mkfifo(message)
else:
    print('TEST_MARKER', file=sys.stderr)
sys.exit(43)
""")
    checker.chmod(0o700)
    cases = [
        ('feedback', 'unexpected EOF in', 'missing_output'),
        ('stderr', 'Extra output', 'extra_output'),
        ('stderr', 'Wrong output format', 'invalid_format'),
        ('feedback', 'Out of range', 'out_of_range'),
        ('feedback', 'Absolute error', 'precision'),
        ('stderr', 'Wrong answer', 'wrong_value'),
        ('feedback', '输出不足', 'missing_output'),
        ('stderr', '多余输出', 'extra_output'),
        ('feedback', '格式错误', 'invalid_format'),
        ('stderr', '超出范围', 'out_of_range'),
        ('feedback', '精度不足', 'precision'),
        ('stderr', '答案错误', 'wrong_value'),
        ('feedback', 'wrong answer 图不连通', 'not_connected'),
        ('stderr', '图不连通', 'not_connected'),
        ('feedback', '图不连通' + 'x' * 1011 + '尾', 'not_connected'),
        ('stderr', 'x' * 1024 + '答案错误', None),
        ('feedback', '未知判语', None),
        ('symlink', '', None), ('fifo', '', None), ('unknown', '', None),
    ]
    for mode, message, reason in cases:
        reply = run([str(checker), mode, message], b'', 2, 256, checker_files=(b'input', b'wrong answer TEST_MARKER'))
        assert reply['exitCode'] == 43 and reply.get('checkerReason') == reason, (mode, message)
        assert 'TEST_MARKER' not in str(reply) and 'output' not in reply and 'detail' not in reply
        assert not message or message not in str(reply)
    answer = b'a' * (5 * 1024 * 1024)
    output = b'b' * (4 * 1024 * 1024)
    reply = run([str(checker), 'long-feedback'], output, 3, 256, checker_files=(b'input', answer))
    assert reply['status'] == 'ok' and reply['exitCode'] == 43 and reply['checkerReason'] == 'wrong_value'
    assert 'output' not in reply and 'detail' not in reply
    reply = run([str(checker), 'long-stdout'], output, 3, 256, checker_files=(b'input', answer))
    assert reply['status'] == 'ole' and 'checkerReason' not in reply


if __name__ == '__main__':
    check_schema()
    with tempfile.TemporaryDirectory() as directory:
        check_compiler(Path(directory))
        check_comparator(Path(directory))
        check_timeout()
        check_output()
    print('验题编译、比较器诊断和超时统计检查通过。')
