"""每次验证一个独立网络命名空间。只把指定站点的 TLS 连接交给外层转发。"""
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import threading
import time


ROOT = Path(__file__).resolve().parent
KEY = secrets.token_hex(32)
lock = threading.Condition()
command = None
result = None


class Gateway(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_CONNECT(self):
        tag = {'qoj.ac:443': b'Q', 'challenges.cloudflare.com:443': b'C'}.get(self.path)
        if not tag:
            self.send_error(403)
            return
        socket.send_fds(link, [tag], [self.connection.fileno()])
        # 关闭本进程的副本，不在共享的 TCP 连接上调用 shutdown。
        os.close(self.connection.detach())

    def do_POST(self):
        global command, result
        if (self.headers.get('Host') != '127.0.0.1:3128'
                or not self.headers.get('Origin', '').startswith('chrome-extension://')
                or not secrets.compare_digest(self.headers.get('X-Reader', ''), KEY)
                or self.path not in ('/poll', '/reply')):
            self.send_error(403)
            return
        size = int(self.headers.get('Content-Length', '0'))
        if not 0 < size <= 14500000:
            self.send_error(413)
            return
        data = json.loads(self.rfile.read(size))
        out = {}
        with lock:
            if self.path == '/poll':
                if lock.wait_for(lambda: command is not None, timeout=12):
                    out, command = command, None
            elif data.get('id') == pending and pending and result is None:
                result = data['result']
                lock.notify_all()
        self.send_response(200)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Cache-Control', 'no-store')
        self.end_headers()
        self.wfile.write(json.dumps(out).encode())


def commands(channel):
    global command, pending, result
    with channel.makefile('rb') as stream:
        for line in stream:
            data = json.loads(line)
            with lock:
                result = None
                pending = secrets.token_hex(16)
                command = {**data, 'id': pending}
                lock.notify_all()
                lock.wait_for(lambda: result is not None, timeout=9 if data['op'] == 'verify' else 48)
                pending = command = None
                response = result or {'status': 'home'}
            channel.sendall(json.dumps(response, ensure_ascii=False).encode() + b'\n')


def launch():
    global pending
    pending = None
    os.chdir('/tmp')
    shutil.copytree(ROOT / 'connector', 'connector')
    Path('connector/key.js').write_text('const readerKey = ' + json.dumps(KEY) + ';\n')
    proxy = ThreadingHTTPServer(('127.0.0.1', 3128), Gateway)
    threading.Thread(target=proxy.serve_forever, daemon=True).start()
    local, remote = socket.socketpair()
    socket.send_fds(link, [b'A'], [remote.fileno()])
    remote.close()
    threading.Thread(target=commands, args=(local,), daemon=True).start()
    # 回环网络和显示服务仅在本实例的命名空间内可见。禁用双向剪贴板和桌面调整。
    display = subprocess.Popen([ROOT / 'dist/usr/bin/Xtigervnc', ':20', '-interface', '127.0.0.1',
        '-rfbport', '5901', '-SecurityTypes', 'None', '-geometry', '1080x760', '-depth', '24',
        '-nolisten', 'tcp', '-AcceptCutText=0', '-SendCutText=0', '-AcceptSetDesktopSize=0',
        '-SendPrimary=0', '-SetPrimary=0', '-noclipboard', '-noreset'], stdin=subprocess.DEVNULL)
    for _ in range(120):
        if display.poll() is not None:
            raise RuntimeError('display')
        if Path('/tmp/.X11-unix/X20').exists():
            try:
                rfb = socket.create_connection(('127.0.0.1', 5901))
                break
            except OSError:
                pass
        time.sleep(.05)
    else:
        raise RuntimeError('display')
    socket.send_fds(link, [b'R'], [rfb.fileno()])
    rfb.close()
    Path('profile/Default').mkdir(parents=True)
    Path('profile/Default/Preferences').write_text(json.dumps({
        'credentials_enable_service': False, 'profile': {'password_manager_enabled': False},
        'translate': {'enabled': False}}))
    browser = subprocess.Popen([ROOT / 'chrome/chrome', '--user-data-dir=/tmp/profile',
        '--no-first-run', '--no-default-browser-check', '--disable-background-networking',
        '--disable-sync', '--disable-quic', '--disable-gpu', '--disable-dev-shm-usage',
        '--window-size=1080,760', '--window-position=0,0', '--proxy-server=http://127.0.0.1:3128',
        '--load-extension=/tmp/connector', '--disable-extensions-except=/tmp/connector',
        'https://qoj.ac/login'], stdin=subprocess.DEVNULL)
    link.settimeout(1)
    while display.poll() is None and browser.poll() is None:
        try:
            if not link.recv(1):
                break
        except TimeoutError:
            pass


if __name__ == '__main__':
    link = socket.socket(fileno=0)
    try:
        launch()
    except ConnectionError:
        pass
