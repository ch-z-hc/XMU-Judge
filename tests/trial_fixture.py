"""仅供专用 Linux 预览站使用的数据库与本机 AI 模拟服务。"""
from contextlib import contextmanager
import json
import os
from pathlib import Path
import signal
import socketserver
import subprocess
from tempfile import TemporaryDirectory
from threading import Thread
from time import monotonic, sleep


ROOT = 'http://127.0.0.1:54982'
PROJECT = Path(__file__).resolve().parents[1]


def preview_database(root):
    base = Path(os.environ['XMU_BASE'])
    sock = base / 'mysql.sock'
    if (root != ROOT or os.environ.get('DJ_URL') != root or base.resolve() != base
            or not base.is_dir() or base.stat().st_uid != os.getuid() or (base / 'lan').exists()
            or str(sock) != os.environ.get('MYSQL_UNIX_PORT') or not sock.is_socket() or sock.is_symlink()):
        raise ValueError('请加载专用预览站的 scripts/env.sh。')
    subprocess.run(['bash', '-c', 'source scripts/env.sh && managed web && managed db'],
                   cwd=PROJECT, env={**os.environ, 'XMU_PORT': '54982'}, check=True)

    def sql(query):
        # SQL 通过标准输入传入，不在进程参数或失败日志中打印测试程序。
        result = subprocess.run(['mariadb', '--no-defaults', '--protocol=socket', '--socket=' + str(sock),
                                 '--batch', '--skip-column-names', 'domjudge'],
                                input=query, capture_output=True, text=True, timeout=30)
        if result.returncode:
            raise RuntimeError('隔离库读写失败。')
        return result.stdout.strip()

    if sql('SELECT @@socket') != str(sock):
        raise RuntimeError('预览库套接字不匹配。')
    return sql


def wait_for_build(page, url, request_id):
    # 两次验题的结果可能相同，不能把上次的状态当成本次完成。
    end = monotonic() + 90
    while monotonic() < end:
        status = page.request.get(url + '?status=1', max_redirects=0).json()
        if status['lastRequest'] == request_id and status['state'] in ('ready', 'failed'):
            return status
        page.wait_for_timeout(250)
    raise TimeoutError('等待隔离验题超时。')


@contextmanager
def mock_worker(root, reply=None):
    sql = preview_database(root)
    base = Path(os.environ['XMU_BASE'])
    build = Path(os.environ.get('XMU_BUILD_SOCKET', ''))
    php = base / 'runtime/usr/bin/php'
    socket = subprocess.check_output([php, '-r', 'echo ini_get("pdo_mysql.default_socket");'], text=True)
    if socket != str(base / 'mysql.sock') or not build.is_socket() or build.resolve() == Path('/run/xmu-judge-build-run.sock'):
        raise RuntimeError('请使用专用预览站的 PHP 配置与独立的 XMU_BUILD_SOCKET。')

    def online():
        return sql("SELECT IS_USED_LOCK('xmu_assist_worker') IS NOT NULL") == '1'

    if online() or sql("SELECT 1 FROM xmu_problem_assist WHERE state IN ('queued','running') LIMIT 1"):
        raise RuntimeError('请在没有其他 AI 检查进程或待处理任务的预览站运行。')

    calls = []

    class Model(socketserver.StreamRequestHandler):
        def handle(self):
            request = json.loads(self.rfile.readline(256 * 1024))
            calls.append(request['title'])
            existing = request.get('checkerMode') == 'existing'
            draft = request['draft']
            manual = next((i for i, c in enumerate(draft.get('manual', []), 1) if not c['sample']), 0)
            seed = next((i for i, line in enumerate(draft.get('seeds', '').splitlines(), 1) if line.strip()), 0)
            result = {'summary': '', 'questions': [], 'changes': [], 'extraTests': [], 'checkerTests': [],
                      'comparison': {'mode': 'existing' if existing else 'standard',
                                     'reason': '沿用现有规则。' if existing else '答案唯一。'},
                      'boundary': {'source': 'manual' if manual else 'generator' if seed else 'none',
                                   'index': manual or seed, 'reason': '已有正式点覆盖边界。'}}
            if reply:
                result.update(reply(request))
            if result['extraTests']:
                result['boundary'] = {'source': 'added', 'index': 0, 'reason': '已补充边界数据。'}
            self.wfile.write((json.dumps(result) + '\n').encode())

    with TemporaryDirectory(dir=base) as folder:
        address = str(Path(folder) / 'model.sock')
        with socketserver.ThreadingUnixStreamServer(address, Model) as model:
            thread = Thread(target=model.serve_forever, daemon=True)
            thread.start()
            try:
                with subprocess.Popen([php, 'bin/console', 'xmu:assist:work'], cwd=base / 'domserver/webapp',
                                      env={**os.environ, 'XMU_ASSIST_SOCKET': address}, start_new_session=True) as worker:
                    try:
                        end = monotonic() + 10
                        while not online():
                            if worker.poll() is not None or monotonic() >= end:
                                raise RuntimeError('隔离 AI 检查进程启动失败。')
                            sleep(.1)
                        yield calls
                    finally:
                        if worker.poll() is None:
                            os.killpg(worker.pid, signal.SIGTERM)
            finally:
                model.shutdown()
                thread.join()
