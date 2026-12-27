"""评委操作期间一次性转发桌面。验证后仅保留按用户和版本索引的题面读取通道。"""
import asyncio
from contextlib import suppress
from hashlib import sha256
import ipaddress
import json
import logging
import os
from pathlib import Path
import re
import secrets
import socket
import sys
from time import monotonic

ROOT = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / 'dist/usr/lib/python3/dist-packages'))
import websockets

RUN = Path('/run/xmu-judge-qoj-desktop')
SEAT = '/run/xmu-judge-qoj-seat.sock'
ORIGINS = ['https://xmuxcpc.cn', 'http://127.0.0.1:3188', 'http://localhost:3188']
SITES = {b'Q': 'qoj.ac', b'C': 'challenges.cloudflare.com'}
sessions = {}


class ServiceErrors(logging.Handler):
    def emit(self, record):
        # 第三方日志可能附带握手请求头、凭证或异常正文，只记录固定故障类别。
        print('QOJ WebSocket 服务异常' if record.name.startswith('websockets') else 'QOJ 桌面服务异常',
              file=sys.stderr)


async def relay(reader, send):
    while data := await reader.read(65536):
        await send(data)


async def send(writer, data):
    writer.write(data)
    await writer.drain()


async def pair(a, b):
    tasks = [asyncio.create_task(a), asyncio.create_task(b)]
    try:
        await asyncio.wait(tasks, return_when=asyncio.FIRST_COMPLETED)
    finally:
        for task in tasks:
            task.cancel()
        results = await asyncio.gather(*tasks, return_exceptions=True)
        if any(isinstance(result, Exception) for result in results):
            print('QOJ 桌面转发失败', file=sys.stderr)


async def public_connection(host):
    # 校验并直接使用解析结果，不接受客户端地址或二次解析。
    for family, _, _, _, addr in await asyncio.get_running_loop().getaddrinfo(host, 443, type=socket.SOCK_STREAM):
        if not ipaddress.ip_address(addr[0]).is_global:
            continue
        try:
            return await asyncio.wait_for(asyncio.open_connection(addr[0], 443, family=family), 5)
        except OSError:
            continue
    raise ConnectionError()


async def tunnel(sock, host):
    # 浏览器直接校验证书并终止 TLS。此处不解析 HTTP 正文。
    inbound = outbound = None
    try:
        reader, inbound = await asyncio.open_connection(sock=sock)
        peer, outbound = await public_connection(host)
        await send(inbound, b'HTTP/1.1 200 Connection Established\r\n\r\n')
        await pair(relay(reader, lambda chunk: send(outbound, chunk)),
                   relay(peer, lambda chunk: send(inbound, chunk)))
    except OSError:
        print('QOJ 桌面隧道连接失败', file=sys.stderr)
    finally:
        if inbound:
            inbound.close()
        if outbound:
            outbound.close()


class Session:
    def __init__(self, data):
        self.uid = data['uid']
        self.owner = data['owner']
        self.version = data['version']
        self.tag = data.get('tag')
        self.proof = sha256(('xmu-qoj:' + self.owner).encode()).hexdigest()
        self.ticket = 'xmu-' + secrets.token_hex(32)
        self.deadline = monotonic() + 300
        self.issued = monotonic()
        self.heartbeat = self.issued + 25
        self.page = None
        self.rfb = self.channel = self.viewer = None
        self.accepted_rfb = False
        self.busy = False
        self.tasks = set()
        self.link = socket.socket(socket.AF_UNIX)
        self.link.setblocking(False)
        self.link.connect(SEAT)
        self.loop = asyncio.get_running_loop()
        self.loop.add_reader(self.link, self.accept)
        sessions[self.uid] = self

    def close(self):
        if sessions.get(self.uid) is not self:
            return
        del sessions[self.uid]
        self.loop.remove_reader(self.link)
        self.link.close()
        if self.rfb:
            self.rfb.close()
        if self.channel:
            self.channel.close()
        if self.viewer:
            self.viewer.cancel()
        for task in self.tasks:
            task.cancel()

    def accept(self):
        try:
            tag, fds, _, _ = socket.recv_fds(self.link, 1, 1)
            if not tag or not fds:
                self.close()
                return
            sock = socket.socket(fileno=fds[0])
            sock.setblocking(False)
            if tag == b'A' and self.channel is None:
                self.channel = sock
            elif tag == b'R' and not self.accepted_rfb:
                self.accepted_rfb = True
                self.rfb = sock
            elif tag in SITES and len(self.tasks) < 24:
                task = self.loop.create_task(tunnel(sock, SITES[tag]))
                self.tasks.add(task)
                task.add_done_callback(self.tasks.discard)
            else:
                sock.close()
        except BlockingIOError:
            pass
        except OSError:
            self.close()

    async def desktop(self, ws):
        self.viewer = asyncio.current_task()
        try:
            async with asyncio.timeout(12):
                while not self.rfb:
                    await asyncio.sleep(.05)
            reader, writer = await asyncio.open_connection(sock=self.rfb)
            self.rfb = None

            async def receive():
                async for data in ws:
                    if not isinstance(data, bytes) or self.page:
                        break
                    await send(writer, data)

            try:
                await pair(relay(reader, ws.send), receive())
            finally:
                writer.close()
        except TimeoutError:
            print('QOJ 桌面启动超时', file=sys.stderr)
            await ws.close()
        except asyncio.CancelledError:
            await ws.close()
        finally:
            self.viewer = None
            if not self.page:
                self.close()

    async def request(self, payload):
        if self.busy or not self.channel:
            return {'status': 'busy'}
        self.busy = True
        try:
            async with asyncio.timeout(55 if self.page else 12):
                await self.loop.sock_sendall(self.channel, json.dumps(payload).encode() + b'\n')
                buf = bytearray()
                while not buf.endswith(b'\n'):
                    block = await self.loop.sock_recv(self.channel, 65536)
                    if not block or len(buf) + len(block) > 15000000:
                        raise ConnectionError()
                    buf.extend(block)
                return json.loads(buf)
        except (OSError, ValueError):
            self.close()
            return {'status': 'expired'}
        finally:
            self.busy = False

    async def verify(self):
        if not self.viewer:
            return {'status': 'expired'}
        result = await self.request({'op': 'verify', 'version': self.version})
        if result.get('status') != 'ready':
            return {'status': result.get('status')}
        if (not re.fullmatch('[0-9a-f]{64}', result.get('tag', ''))
                or not re.fullmatch(r'[\w.-]\*{3}[\w.-]?', result.get('hint', ''))
                or not re.fullmatch('[a-f0-9-]{36}', result.get('page', ''))):
            return {'status': 'unknown'}
        if self.tag and self.tag != result['tag']:
            return {'status': 'different'}
        if not self.viewer or sessions.get(self.uid) is not self:
            return {'status': 'expired'}
        self.page = result['page']
        self.deadline = monotonic() + 8 * 3600
        self.viewer.cancel()
        return {k: result[k] for k in ('status', 'hint', 'tag')}

    async def read(self, source):
        result = await self.request({'op': 'read', 'page': self.page, 'source': source})
        status = result.get('status')
        if status in ('home', 'login', 'unknown', 'changed', 'expired'):
            self.close()
            return {'status': 'expired'}
        if status != 'ok':
            return {'status': status}
        return {'status': 'ok', 'html': result.get('html', ''), 'pdf': result.get('pdf', '')}


def expire():
    now = monotonic()
    for s in list(sessions.values()):
        if now > s.deadline or (not s.page and now > s.heartbeat) or (s.ticket and now > s.issued + 25):
            s.close()


async def control(data):
    expire()
    uid, version, op = data['uid'], data['version'], data['op']
    if type(uid) is not int or uid <= 0 or not re.fullmatch('w[0-9a-f]{31}', version):
        return {'status': 'invalid'}
    s = sessions.get(uid)
    if op == 'start':
        if s or len(sessions) >= 3:
            return {'status': 'busy'}
        if not re.fullmatch('[0-9a-f]{64}', data['owner']):
            return {'status': 'invalid'}
        s = Session(data)
        return {'status': 'started', 'ticket': s.ticket}
    if not s or s.version != version:
        return {'status': 'expired'}
    if s.page:
        if op == 'alive':
            return {'status': 'ready'}
        if op == 'revoke':
            s.close()
            return {'status': 'closed'}
        if op == 'read' and re.fullmatch(r'(problem|contest)/[1-9]\d{0,7}', data['source']):
            return await s.read(data['source'])
    elif secrets.compare_digest(s.owner, data.get('owner', '')):
        if op == 'cancel':
            s.close()
            return {'status': 'closed'}
        if op == 'ping':
            s.heartbeat = monotonic() + 25
            return {'status': 'open'}
        if op == 'finish':
            return await s.verify()
    return {'status': 'expired'}


async def handle(reader, writer):
    try:
        line = await asyncio.wait_for(reader.readline(), 3)
        reply = await control(json.loads(line))
        await send(writer, json.dumps(reply, ensure_ascii=False).encode() + b'\n')
    except (ValueError, KeyError, OSError, TypeError):
        pass
    finally:
        writer.close()


async def view(ws):
    expire()
    ticket = [p for p in ws.request_headers.get_all('Sec-WebSocket-Protocol')
              for p in map(str.strip, p.split(',')) if re.fullmatch('xmu-[0-9a-f]{64}', p)]
    proofs = ws.request_headers.get_all('X-Xmu-Window')
    if ws.subprotocol == 'binary' and len(ticket) == 1 and len(proofs) == 1 and re.fullmatch('[a-f0-9]{64}', proofs[0]):
        for s in sessions.values():
            if s.ticket and secrets.compare_digest(ticket[0], s.ticket) and secrets.compare_digest(proofs[0], s.proof):
                s.ticket = None
                await s.desktop(ws)
                return
    await ws.close(1008)


async def main():
    for name in ('control.sock', 'view.sock'):
        (RUN / name).unlink(missing_ok=True)
    server = await asyncio.start_unix_server(handle, path=RUN / 'control.sock', limit=4096)
    async with server, websockets.unix_serve(view, str(RUN / 'view.sock'), origins=ORIGINS,
            subprotocols=['binary'], compression=None, max_size=262144, max_queue=8, close_timeout=2):
        while True:
            expire()
            await asyncio.sleep(1)


if __name__ == '__main__':
    logging.basicConfig(level=logging.ERROR, handlers=[ServiceErrors(logging.ERROR)], force=True)
    try:
        asyncio.run(main())
    except Exception:
        sys.exit('QOJ 桌面服务异常退出')
