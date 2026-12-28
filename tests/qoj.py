"""离线检查来源解析、测试点筛选、打包和拒绝路径。无需登录或连接数据库。"""
import base64
import io
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from contextlib import ExitStack, redirect_stderr, redirect_stdout
from unittest.mock import AsyncMock, Mock, patch
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[1] / 'extension/resources/qoj'
sys.path.insert(0, str(ROOT))
sys.path.insert(0, str(ROOT.parents[2] / 'scripts/qoj'))

import generator
import qoj_document
import render
import sources
import verify
import worker

EXAMPLE = json.loads((ROOT / 'example.json').read_text())
CODES = {role: role for role in verify.ROLES}


class Arithmetic:
    """可控的程序替身，仅用于验证流程，不执行上传内容。"""
    peak = 1

    def __init__(self, stack, role, source):
        self.role = role

    def __call__(self, text, *limits):
        if self.role == 'generator':
            mode, seed = text.split()
            return f"{int(seed) * 3} {['small','edge','random','max','attack'].index(mode)}\n"
        try:
            x, y = map(int, text.split())
        except ValueError:
            return (1, 'INVALID') if self.role == 'validator' else 'INVALID'
        if self.role == 'validator':
            return 0, 'OK'
        if x == 3 and y == 0:
            return ''
        return str(x+y+int(self.role == 'wrong' and y == 4))


class SandboxTests(unittest.TestCase):
    @unittest.skipUnless(sys.platform == 'linux' and Path('/usr/bin/g++').is_file(), '需 Linux 和 g++')
    def test_per_run_usage(self):
        # 在独立临时目录中只运行固定的合成程序。同一连接内混合超时、内存峰值和正常输入。
        code = r"""
#include <stdio.h>
#include <signal.h>
#include <sys/resource.h>
#include <time.h>
#include <unistd.h>
int main() {
    int mode = getchar();
    struct rlimit limit;
    if (getrlimit(RLIMIT_NPROC, &limit) || limit.rlim_max != 1 || limit.rlim_cur != 1) return 1;
    if (getrlimit(RLIMIT_AS, &limit) || limit.rlim_max != 128 << 20 || limit.rlim_cur != 128 << 20) return 1;
    if (getrlimit(RLIMIT_CPU, &limit) || limit.rlim_max != 2 || limit.rlim_cur != 2) return 1;
    if (getrlimit(RLIMIT_FSIZE, &limit) || limit.rlim_max != 8 << 20 || limit.rlim_cur != 8 << 20) return 1;
    fputs("ignored diagnostic\n", stderr);
    if (mode == 'w' || mode == 'c') {
        while (clock() < CLOCKS_PER_SEC / 6) {}
        if (mode == 'w') sleep(10);
    }
    if (mode == 'm') {
        static volatile char data[32 << 20];
        for (int i = 0; i < sizeof(data); i += 4096) data[i] = 1;
    }
    if (mode == 'r') return 1;
    if (mode == 'v') return 0;
    if (mode == 'i') { puts("INVALID"); return 1; }
    if (mode == 'b') return 2;
    if (mode == 's') raise(SIGTERM);
    if (mode == 'e') return putchar(255) == EOF;
    if (mode == 'o') {
        char data[4096] = {};
        for (int i = 0; i <= 2048; i++) fwrite(data, 1, sizeof(data), stdout);
    }
    puts("ok");
}
"""
        runs = [{'input': mode, 'seconds': 1 if mode in ('memory', 'output_limit') else .05, 'memory': 128}
                for mode in ('wall', 'fast', 'cpu', 'fast', 'memory', 'fast', 'runtime', 'encoding', 'output_limit', 'fast')]
        runs.extend(dict(input=mode, seconds=1, memory=128, validator=True)
                    for mode in ('valid', 'invalid', 'reject', 'bad', 'signal'))
        wire = ''.join(json.dumps(msg) + '\n' for msg in [{'code': code}, *runs])
        runner = "import runpy, sys; runpy.run_path(sys.argv[1])['main']()"
        with tempfile.TemporaryDirectory() as folder:
            completed = subprocess.run([sys.executable, '-IB', '-c', runner, ROOT.parents[2] / 'scripts/qoj/sandbox.py'],
                                       cwd=folder, input=wire, text=True, capture_output=True, check=True, timeout=15)
        compiled, wall, first, cpu, second, large, third, runtime, encoding, limit, last, valid, invalid, reject, bad, signal = map(
            json.loads, completed.stdout.splitlines())
        self.assertEqual(wall, {'error': 'timeout'})
        self.assertEqual(cpu, {'error': 'timeout'})
        self.assertEqual(runtime, {'error': 'runtime'})
        self.assertEqual(encoding, {'error': 'encoding'})
        self.assertEqual(limit, {'error': 'output_limit'})
        self.assertEqual((valid['exitCode'], valid['output']), (0, ''))
        self.assertEqual((invalid['exitCode'], invalid['output']), (1, 'INVALID\n'))
        self.assertEqual((reject['exitCode'], reject['output']), (1, ''))
        self.assertEqual(bad, {'error': 'runtime'})
        self.assertEqual(signal, {'error': 'runtime'})
        self.assertGreater(large['kb'], 30 * 1024)
        for result in (first, second, third, last):
            self.assertEqual(result['output'], 'ok\n')
            self.assertLess(result['ms'], 50)
            self.assertGreater(result['kb'], 0)
            self.assertLess(result['kb'], min(compiled['kb'], large['kb'], 8 * 1024))


class DesktopTests(unittest.IsolatedAsyncioTestCase):
    """以套接字对模拟隔离桌面，不访问站点或系统服务。"""

    async def asyncSetUp(self):
        self.stack = ExitStack()
        self.addCleanup(self.stack.close)
        self.stack.enter_context(patch.dict(sys.modules, {'websockets': Mock()}))
        import desktop
        self.d = desktop
        self.stack.enter_context(patch.dict(desktop.sessions, {}, clear=True))
        self.stack.enter_context(patch.object(desktop.socket.socket, 'connect'))
        self.owner = 'a' * 64
        self.base = {'uid': 1, 'owner': self.owner, 'version': 'w' + 'b' * 31}
        self.ticket = (await self.call('start'))['ticket']
        self.session = desktop.sessions[1]
        self.addCleanup(self.session.close)
        # 未连接的模拟套接字不交给事件循环处理。
        self.session.loop.remove_reader(self.session.link)

    async def call(self, op, **args):
        return await self.d.control({**self.base, 'op': op, **args})

    async def test_reject_legacy_version(self):
        for op in ('start', 'alive', 'read'):
            reply = await self.call(op, version='a' * 32, source='problem/1')
            self.assertEqual(reply['status'], 'invalid')
        self.assertEqual((await self.call('ping'))['status'], 'open')

    async def test_window(self):
        for params in [{'owner': 'c' * 64}, {'uid': 2}, {'version': 'w' + 'c' * 31}]:
            for op in ('ping', 'finish', 'cancel'):
                self.assertEqual((await self.call(op, **params))['status'], 'expired')
        self.assertEqual((await self.call('ping'))['status'], 'open')
        self.assertEqual((await self.call('start'))['status'], 'busy')
        self.session.issued -= 30
        self.assertEqual((await self.call('ping'))['status'], 'expired')

    async def test_viewer(self):
        ws = Mock(subprotocol='binary', close=AsyncMock())
        headers = {'Sec-WebSocket-Protocol': ['binary, ' + self.ticket], 'X-Xmu-Window': ['f' * 64]}
        ws.request_headers.get_all.side_effect = headers.get
        self.session.desktop = AsyncMock()
        await self.d.view(ws)
        self.session.desktop.assert_not_awaited()
        headers['X-Xmu-Window'] = [self.session.proof]
        await self.d.view(ws)
        await self.d.view(ws)
        self.session.desktop.assert_awaited_once()
        self.assertEqual(ws.close.await_count, 2)

    async def test_errors_hide_credentials(self):
        d = self.d
        logger = d.logging.Logger('websockets.server')
        logger.addHandler(d.ServiceErrors(d.logging.ERROR))
        with redirect_stderr(io.StringIO()) as errors:
            try:
                raise OSError(self.ticket)
            except OSError:
                logger.exception('request %s', self.session.proof)
            with patch.object(d.asyncio, 'open_connection', return_value=(Mock(), Mock())), \
                    patch.object(d, 'public_connection', side_effect=OSError(self.ticket)):
                await d.tunnel(Mock(), 'unused')
            await d.pair(AsyncMock(side_effect=OSError(self.ticket))(), d.asyncio.sleep(5))
            await d.pair(d.asyncio.sleep(0), d.asyncio.sleep(5))
            ws = Mock(close=AsyncMock())
            with patch.object(d.asyncio, 'sleep', side_effect=TimeoutError(self.ticket)):
                await self.session.desktop(ws)
            ws.close.assert_awaited_once()
        self.assertEqual(errors.getvalue().splitlines(), [
            'QOJ WebSocket 服务异常', 'QOJ 桌面隧道连接失败', 'QOJ 桌面转发失败', 'QOJ 桌面启动超时'])

    async def test_verified(self):
        self.session.viewer = Mock()
        self.session.tag = 'a' * 64
        self.session.request = AsyncMock(return_value={
            'status': 'ready', 'page': '0' * 36, 'tag': 'c' * 64, 'hint': 'a***'})
        self.assertEqual((await self.call('finish'))['status'], 'different')
        self.assertIsNone(self.session.page)
        self.session.request.return_value['tag'] = self.session.tag
        self.assertEqual((await self.call('finish'))['status'], 'ready')
        self.session.viewer.cancel.assert_called_once()
        self.session.request.reset_mock()
        for source in ['login', 'problem/01', 'https://qoj.ac/problem/1', 'problem/1?x=2']:
            self.assertEqual((await self.call('read', source=source))['status'], 'expired')
        self.session.request.assert_not_awaited()
        self.session.request.return_value = {'status': 'ok', 'html': 'text', 'private': 'secret'}
        self.assertEqual(await self.call('read', source='problem/1'), {'status': 'ok', 'html': 'text', 'pdf': ''})
        self.session.request.return_value = {'status': 'changed'}
        self.assertEqual((await self.call('read', source='problem/1'))['status'], 'expired')
        self.assertNotIn(1, self.d.sessions)


class Tests(unittest.TestCase):
    def test_web_login_page_never_falls_back_to_public(self):
        with patch.object(sources, 'fetch', side_effect=AssertionError), \
                patch.object(sources, 'indexed_problem', side_effect=AssertionError):
            with self.assertRaises(generator.Hold):
                sources.load('problem/3', None, None, lambda *_: None, '<title>Login</title>')

    def test_browser_payload(self):
        head = '<div>#3. 示例\nTime Limit: 1 s\nMemory Limit: 256 MB</div>'
        body = '<div id="tab-statement"><p>输入两个整数，输出这两个整数的和。</p><pre>2 3</pre><pre>5</pre></div>'
        frame = '<iframe id="statements-pdf" src="/download.php?type=statement&id=3"></iframe>'

        def read(html, pdf=''):
            payload = json.dumps(dict(format='browser-v1', html=html, pdf=pdf))
            return sources.load('problem/3', payload, None, lambda *_: None)

        with patch.object(sources, 'fetch', side_effect=AssertionError), \
                patch.object(sources, 'indexed_problem', side_effect=AssertionError), \
                patch.object(qoj_document, 'download', side_effect=AssertionError):
            html, origin = read(head + body)
            self.assertEqual(html['samples'], EXAMPLE['samples'])
            self.assertEqual(origin, '浏览器补充题面')
            for bad in ['', head.replace('#3.', '#4.') + body, head + frame, head + frame.replace('id=3', 'id=4')]:
                with self.subTest(bad=bad), self.assertRaises(generator.Hold):
                    read(bad)
            with patch.object(qoj_document, 'render', return_value=([b'page'], [], [])) as render_pdf, \
                    patch.object(sources, 'transcribe', return_value=(html['statement'], html['samples'])):
                parsed, origin = read(head + frame, base64.b64encode(b'%PDF-example').decode())
                render_pdf.assert_called_once_with(b'%PDF-example')
                self.assertTrue(origin.startswith('浏览器补充题面'))
                self.assertEqual(parsed, html)

    def test_login_required(self):
        for status, location in [(401, ''), (302, '/login'), (303, 'https://qoj.ac/login?back=x')]:
            with self.subTest(status=status), self.assertRaises(sources.LoginRequired):
                sources.check_login(Mock(code=status, headers={'Location': location}))
        for code, dest in [(403, ''), (429, ''), (302, 'https://else.invalid/login')]:
            sources.check_login(Mock(code=code, headers={'Location': dest}))

    def test_public_direct(self):
        with tempfile.TemporaryDirectory() as d, patch.object(sources.urllib.request, 'build_opener') as opener:
            response = opener.return_value.open.return_value.__enter__.return_value
            response.headers.get_content_type.return_value = 'text/html'
            response.read.return_value = b'<title>Login - QOJ</title>'
            with self.assertRaises(sources.LoginRequired):
                sources.fetch('problem/1', Path(d))
            self.assertEqual(opener.call_args.args[0].proxies, {})

    def test_browser_permissions(self):
        path = ROOT / 'connector'
        manifest = json.loads((path / 'manifest.json').read_text())
        self.assertNotIn('permissions', manifest)
        self.assertEqual(manifest['host_permissions'], ['http://127.0.0.1/*'])
        self.assertNotIn('externally_connectable', manifest)
        self.assertEqual(manifest['content_scripts'], [{
            'matches': ['https://qoj.ac/', 'https://qoj.ac/?*'], 'js': ['reader.js']}])
        for file in ['reader.js', 'bridge.js']:
            data = (path / file).read_text()
            self.assertNotIn('document.cookie', data)
            self.assertNotIn('chrome.cookies', data)

    def test_pdf(self):
        path = '/download.php?type=statement&id=3'
        frame = '<iframe id="statements-pdf" src="' + path + '"></iframe>'
        self.assertEqual(qoj_document.Frame(frame, 3).path, path)
        self.assertIsNone(qoj_document.Frame(frame, 4).path)
        self.assertIsNone(qoj_document.Frame(frame.replace('/download', 'https://other.invalid/download'), 3).path)
        target = '/'+ 'a'*16 + '/' + 'b'*64 + '/' + 'c'*64
        get = Mock(side_effect=[(302, {'location':target}, b''), (200, {}, b'%PDF-test')])
        self.assertEqual(qoj_document.download(path, get), b'%PDF-test')
        for dest in ['https://other.invalid' + target, '/login', '/download.php?type=data&id=3']:
            get = Mock(return_value=(302, {'location':dest}, b''))
            with self.assertRaises(ValueError):
                qoj_document.download(path, get)
            get.assert_called_once_with(path)
        text, rows = qoj_document.parts('描述\n【样例输入】\n  1 2\n【样例输出】\n  3\n【数据范围】\n范围\n')
        self.assertEqual(rows, [{'input':'1 2','output':'3'}])
        self.assertIn('数据范围', text)
        self.assertNotIn('1 2', text)
        for bad in ['无样例', '【样例输入】\n1', '见下图\nSample Input\n1\nSample Output\n2']:
            with self.assertRaises(ValueError):
                qoj_document.parts(bad)

    def test_formula_coordinates(self):
        runs = [(20, 10, 10, 24, ' y'), (16, 15, 10, 17, 'p'),
                (20, 38, 10, 24, '3'), (17, 48, 20, 17, '12'),
                (20, 90, 12, 24, 'b'), (31, 102, 10, 17, 'i'),
                (20, 130, 10, 24, '5'), (20, 140, 10, 24, '6'),
                (16, 200, 10, 17, '7')]
        xml = ''.join(f'<text top="{y}" left="{x}" width="{w}" height="{h}">{s}</text>'
                      for y, x, w, h, s in runs)
        anchors = render.scripts('<pdf2xml><page>' + xml + '</page></pdf2xml>')
        self.assertEqual(anchors, ['3^{12}', 'b_{i}', 'y^{p}'])
        candidate = dict(statement=r'$y^p + b_i < 3^{12}$', samples=EXAMPLE['samples'])
        self.assertTrue(qoj_document.consistent(candidate, anchors, candidate['samples']))
        for wrong in [r'$y p+b_i < 312$', r'$y^p+b_i < 3^12$', r'$y^p+b_i < 3^{123}$',
                      r'$y^p+b_i < 3^{12}', r'y^p+b_i < 3^{12}']:
            with self.subTest(wrong=wrong):
                self.assertFalse(qoj_document.consistent(candidate | dict(statement=wrong), anchors, []))
        self.assertFalse(qoj_document.consistent(candidate, anchors, [{'input':'1','output':'3'}]))

    def test_pdf_transport_rejects_missing_or_invalid_pages(self):
        with patch.object(qoj_document.socket, 'socket') as factory:
            stream = factory.return_value.__enter__.return_value.makefile.return_value.__enter__.return_value
            for pages in ([], ['not-base64'], ['eA=='], ['eA=='] * 32):
                with self.subTest(pages=len(pages)), self.assertRaises(ValueError):
                    stream.read.return_value = json.dumps(dict(text='text', scripts=[], pages=pages)).encode()
                    qoj_document.render(b'%PDF-test')
        with self.assertRaises(ValueError):
            render.render(b'not a document')
        with patch.object(render.subprocess, 'run') as run, self.assertRaises(ValueError):
            run.return_value.stdout = b'Pages: 32\n'
            render.render(b'%PDF-test')
        run.assert_called_once()

    def test_pdf_repair_and_review(self):
        frame = ('Time Limit: 1 s Memory Limit: 256 MB<h2>#3. 示例</h2>'
                 '<iframe id="statements-pdf" src="/download.php?type=statement&id=3"></iframe>')
        good = dict(complete=True, statement='求 $y^{p}$ 的精确值，结果小于 $3^{12}$。', samples=EXAMPLE['samples'])
        bad = good | dict(statement='求 y p 的精确值，结果小于 312。')
        pages = [b'first', b'second']
        response = dict(accurate=False, corrected=good)
        events = []
        with patch.object(qoj_document, 'render', return_value=(pages, ['y^{p}', '3^{12}'], good['samples'])), \
                patch.object(generator, 'ask', side_effect=[(bad, {}), (response, {}),
                            (response | dict(accurate=True), {})]) as ask:
            problem, origin = sources.load('problem/3', None, None, lambda *args: events.append(args),
                                           frame, base64.b64encode(b'%PDF-test'))
            self.assertIn('PDF', origin)
            self.assertEqual(problem['statement'], good['statement'])
            self.assertEqual([e[1] for e in events], [4, 9, 10, 12, 13])
            self.assertEqual([call.kwargs['images'] for call in ask.call_args_list], [pages]*3)
            self.assertTrue(all(call.args[0].startswith(generator.statement_rules()) for call in ask.call_args_list))
        # 即使模型误判为正确，位置冲突、样例不符或复核未通过时也不能采用。
        for candidate, accurate in [(bad, True), (good | dict(samples=[]), True), (good, False)]:
            audit = dict(accurate=accurate, corrected=candidate)
            with patch.object(generator, 'ask', side_effect=[(candidate, {}), (audit, {}), (audit, {})]), \
                    self.assertRaises(generator.Hold):
                generator.transcribe({}, pages, ['y^{p}'], good['samples'], lambda *_: None)

    def test_exact_decimal_recheck(self):
        failed = dict(reason='validation', supported=False)
        ok = dict(reason='ok', supported=True)
        main = ok | dict(oversized=False, solution='private', generator='gen', wrong='wrong')
        check = ok | dict(reference='ref', brute='brute', validator='val')
        problem = EXAMPLE | dict(statement='输出精确的有限小数，末尾无多余的 0。')
        with patch.object(generator, 'ask', side_effect=[(main, {}), (failed, {}), (check, {})]) as ask:
            bundle = generator.programs(problem, lambda *_: None)
            self.assertEqual(set(bundle), set(verify.ROLES))
            self.assertNotIn('private', ask.call_args_list[-1].args[0])
            self.assertTrue(ask.call_args_list[-1].kwargs['thorough'])
        with patch.object(generator, 'ask', return_value=(dict(reason='judge', supported=False), {})) as ask, \
                self.assertRaises(generator.Hold):
            generator.programs(problem, lambda *_: None)
        ask.assert_called_once()

    def test_page(self):
        page = sources.Page('<title>QOJ</title>Time Limit: 1000 ms Memory Limit: 256 MB<h2>#12345. 加法</h2>'
                            '<div class="uoj-content"><div id="tab-statement"><p>测试两个整数的加法，输出一个整数。</p>'
                            '<script>ignored()</script><pre>2 3</pre><pre>5</pre></div><pre>无关信息</pre></div>')
        p = sources.validate(page.problem(12345), 12345)
        self.assertEqual(p['time'], 1)
        self.assertNotIn('ignored', p['statement'])
        self.assertNotIn('无关信息', p['statement'])
        self.assertEqual(p['samples'], EXAMPLE['samples'])
        with self.assertRaises(generator.Hold):
            page.problem(4)

    def test_contest(self):
        links = '<a href="/contest/8/problem/2">A</a><a href="/contest/8/problem/3">B</a>'
        self.assertEqual(sources.Page('Contest ended'+links+links).contest(8), [2, 3])
        with self.assertRaises(generator.Hold):
            sources.Page('In progress'+links).contest(8)

    def test_incomplete_statement(self):
        html = ('Time Limit: 1 s Memory Limit: 256 MB<h2>#2. 名称</h2>'
                '<div class="problem-statement"><p>{}</p><pre>3</pre><pre>6</pre></div>')
        for media in ['<img src="/graph.png">', '<svg></svg>', '<table></table>', '<iframe></iframe>']:
            with self.subTest(media=media), self.assertRaises(generator.Hold):
                sources.Page(html.format(media)).problem(2)

    def test_default_io_notices(self):
        text = ('## 输入格式\n\n从标准输入中读入数据。\n\n第一行包含整数 $n$。\n\n'
                '## 输出格式\n\n输出到标准输出中。\\\n\n请输出 $n$ 行，保留 3 位小数。')
        expected = '## 输入格式\n\n第一行包含整数 $n$。\n\n## 输出格式\n\n请输出 $n$ 行，保留 3 位小数。'
        with patch.object(generator, 'ask', side_effect=AssertionError):
            self.assertEqual(generator.icpc_statement(text, lambda *_: None), expected)
        self.assertEqual(generator.omit_default_io('Read from standard input.\n1 integer\nWrite to standard output.'), '1 integer')
        keep = ('从标准输入中读入数据，直到文件结束。\n从标准输入中读入一个整数 $n$。\n'
                '将结果输出到标准输出中，每行一个。\n```\n从标准输入中读入数据。\n\n输出到标准输出中。\n```')
        self.assertEqual(generator.omit_default_io(keep), keep)

    def test_exact_large_bounds(self):
        examples = [
            (r'$1 \leq n \leq 100000$，$a_i \geq 0$。最终答案小于 $2^{63}$。',
             r'$1 \leq n \leq 10^{5}$，$a_i \geq 0$。最终答案小于 $2^{63}$。'),
            (r'$-200000 \le a_i < 1250000$', r'$-2 \times 10^{5} \le a_i < 1.25 \times 10^{6}$'),
            ('$$\n0 ≤ n ≤ 1000000000000\n$$', '$$\n0 ≤ n ≤ 10^{12}\n$$'),
            (r'\(n\leqslant100000\)，\[m \le 150000\]', r'\(n\leqslant10^{5}\)，\[m \le 1.5 \times 10^{5}\]'),
            ('总和不超过100000个单位，n ≤ 200000。', r'总和不超过 $10^{5}$ 个单位，n ≤ $2 \times 10^{5}$。'),
            ('-100000 ≤ n ≤ 100000', '$-10^{5}$ ≤ n ≤ $10^{5}$'),
            ('The total is at most 100000.', 'The total is at most $10^{5}$.'),
            (r'$a \in [−100000, 100000]$', r'$a \in [-10^{5}, 10^{5}]$'),
        ]
        with patch.object(generator, 'ask', side_effect=AssertionError):
            for source, expected in examples:
                with self.subTest(source=source):
                    self.assertEqual(generator.icpc_statement(source, None), expected)
                    self.assertEqual(generator.icpc_statement(expected, None), expected)

    def test_bounds_leave_literals_and_expressions_alone(self):
        keep = (r'$n \leq 10000$，$a < 1234000$，$p = 998244353$，$m = 1000000007$。'
                r'$0.100000$，$n < 100000.5$，$10^{100000}$，$x/200000$，$100000^{2}$。'
                r'$b_{100000}$，$n < 100000 + 1$，$\text{100000}$，$x = 00100000$。'
                '输出 `100000`，保留 `n < 200000`。文件 100000.txt。小于 100000.1。'
                '\n```plain\n100000\n$n < 100000$\n```\n~~~\nx ≤ 200000\n~~~')
        self.assertEqual(generator.icpc_statement(keep, None), keep)

    def test_statement_instructions(self):
        rules = (ROOT / 'AGENTS.md').read_text(encoding='utf-8')
        result = EXAMPLE | {'source': 'https://qoj.ac/problem/12345'}
        with patch.object(generator, 'ask', return_value=(result, {result['source']: result['title']})) as ask:
            generator.indexed_problem(12345)
            self.assertTrue(ask.call_args.args[0].startswith(rules))
        with patch.object(Path, 'read_text', side_effect=OSError), self.assertRaises(generator.Hold):
            generator.indexed_problem(12345)

    def test_icpc_keeps_all_guarantees(self):
        full = (r'对于 $100\%$ 的数据，$1 \le n \le 10^{5}$，$\sum n \le 10^{6}$，'
                r'答案严格小于 $2^{60}$。')
        prefix = EXAMPLE['statement'] + '\n\n'
        grading = '## 数据规模与约定\n\n对于 30% 的数据，$n < 10$。\n' + full + r'$k=1,2$ 各自占用 $50\%$ 的数据。'
        final = '## 数据范围\n\n' + full.split('，', 1)[1]
        bad = dict(complete=True, edits=[dict(before=grading, after='## 数据范围\n\n$n < 10$。')])
        good = dict(complete=True, edits=[dict(before=grading, after=final)])
        repaired = dict(accurate=False, corrected=good)
        with patch.object(generator, 'ask', side_effect=[(bad, {}), (repaired, {}), (dict(accurate=True), {})]) as ask:
            text = generator.icpc_statement(prefix + grading, lambda *_: None)
            self.assertEqual(text, prefix + final)
            self.assertEqual(ask.call_count, 3)
            self.assertTrue(all(call.args[0].startswith(generator.statement_rules()) for call in ask.call_args_list))
        ordinary = r'以 $20\%$ 的概率抽中红球，输出 $n \bmod 7$。'
        with patch.object(generator, 'ask', side_effect=AssertionError):
            self.assertEqual(generator.icpc_statement(ordinary, lambda *_: None), ordinary)

    def test_icpc_fails_closed(self):
        source = EXAMPLE['statement'] + '\n## Scoring\nSubtask 1: 20 points.'
        bad = dict(complete=True, edits=[dict(before='does not exist', after='')])
        for answer in [dict(complete=False), bad, dict(complete=True, edits=[]),
                       dict(complete=True, edits=[dict(before='Subtask 1', after=''), dict(before='Subtask', after='')])]:
            with self.subTest(answer=answer), patch.object(generator, 'ask', side_effect=[
                    (answer, {}), (dict(accurate=True, corrected=dict(complete=False)), {})]), \
                    self.assertRaises(generator.Hold):
                generator.icpc_statement(source, lambda *_: None)
        with patch.object(generator, 'ask', return_value=(dict(complete=False), {})), self.assertRaises(generator.Hold):
            generator.icpc_statement('按路径长度分档计分，允许任意可行答案。', lambda *_: None)

    def test_grading_table(self):
        page = ('Time Limit: 1 s Memory Limit: 256 MB<h2>#2. 加法</h2>'
                '<div id="tab-statement"><p>给出两个整数，求它们的和。</p>'
                '<table><tr><th>子任务</th><th>分值</th><th>限制</th></tr>'
                '<tr><td>1</td><td>30</td><td>n ≤ 10<sup>2</sup></td></tr></table>'
                '<pre>2 3</pre><pre>5</pre></div>')
        problem, _ = sources.load('problem/2', None, None, lambda *_: None, page)
        self.assertIn('1 | 30 | n ≤ 10^{2}', problem['statement'])
        self.assertEqual(problem['samples'], EXAMPLE['samples'])
        for bad in [page.replace('<td>', '<td colspan="2">'), page.replace('</table>', ''),
                    page.replace('子任务', '颜色').replace('分值', '数量')]:
            with self.subTest(bad=bad), self.assertRaises(generator.Hold):
                sources.Page(bad).problem(2)

    @patch.object(verify, 'Program', Arithmetic)
    def test_icpc_cached_or_uploaded(self):
        part = '\n\n## Subtasks\n1. 30 points: small inputs.\n2. 70 points: no additional constraints.'
        problem = EXAMPLE | dict(statement='从标准输入中读入数据。\n\n' + EXAMPLE['statement'] + '\n输出到标准输出中。' + part)
        draft = dict(complete=True, edits=[dict(before=part, after='')])
        problem['statement'] = problem['statement'].replace('10^{9}', '1000000000')
        for cached in (True, False):
            with self.subTest(cached=cached), tempfile.TemporaryDirectory() as d, \
                    patch.dict(worker.os.environ, {'XMU_QOJ_STORE': d}), patch.object(worker, 'emit'), \
                    patch.object(generator, 'ask', side_effect=[(draft, {}), (dict(accurate=True), {})]), \
                    patch.object(worker, 'programs', return_value=CODES) as make:
                if cached:
                    (Path(d)/'1').mkdir()
                    worker.save(Path(d)/'1/index-12345.json', [problem, 'Codex 根据 QOJ 公开索引整理'])
                dest = Path(d)/'out.zip'
                worker.build(dict(userid=1, source='problem/12345', payload=None if cached else json.dumps(problem)), dest)
                self.assertEqual(make.call_args.args[0]['statement'], EXAMPLE['statement'])
                with ZipFile(dest) as z:
                    self.assertEqual(z.read('problem_statement/problem.txt').decode(), EXAMPLE['statement'] + '\n')
                    self.assertEqual(z.read('data/sample/0001.in'), b'2 3\n')
                    self.assertFalse(any('subtask' in name for name in z.namelist()))

    def test_fit_preserves_maximum_and_counterexample(self):
        cases = [dict(input=str(i), output='0', seed=seed, hit=(i == 2))
                 for i, seed in enumerate(['small 1', 'small 2', 'small 3', 'max 1'])]
        def limited(problem, rows):
            if len(rows) > 3:
                raise generator.Hold('超出限制')
            return b'zip'
        with patch.object(verify, 'build', limited):
            self.assertEqual(verify.fit(EXAMPLE, cases), b'zip')
        self.assertEqual([r['seed'] for r in cases], ['small 1', 'small 3', 'max 1'])
        with patch.object(verify, 'build', side_effect=generator.Hold), self.assertRaises(generator.Hold):
            verify.fit(EXAMPLE, cases)

    def test_source_checks(self):
        for bad in [{'id': 22}, {'time': 1000}, {'memory': 0}, {'samples': []},
                    {'statement': 'This is an interactive task.'}, {'title': '<script>'}]:
            with self.subTest(bad=bad), self.assertRaises(generator.Hold):
                sources.validate(EXAMPLE | bad, EXAMPLE['id'])
        with self.assertRaises(generator.Hold):
            sources.load('problem/1?a=2', None, None, None)
        with patch.object(generator, 'ask', return_value=(EXAMPLE | {'source': 'https://qoj.ac/problem/12345'}, {})):
            with self.assertRaises(generator.Hold):
                generator.indexed_problem(12345)
        with tempfile.TemporaryDirectory() as d, patch.object(sources, 'fetch', side_effect=AssertionError):
            value, _ = sources.load('problem/12345', json.dumps(EXAMPLE), Path(d), lambda *_: None)
            self.assertEqual(value['samples'], EXAMPLE['samples'])

    @patch.object(verify, 'Program', Arithmetic)
    def test_replay(self):
        with tempfile.TemporaryDirectory() as d:
            dest = Path(d) / 'package.zip'
            events = []
            result = verify.verify(EXAMPLE, CODES, lambda *args: events.append(args), dest)
            self.assertIs(result['validatorCompatible'], True)
            self.assertEqual(result['count'], 20)
            self.assertIn('random 5', result['seeds'])
            self.assertEqual(result['digest'], verify.verify(EXAMPLE, CODES, lambda *_: None, dest)['digest'])
            self.assertEqual(events[-1][0], '隔离验题')
            self.assertIn('小规模对拍', [e[0] for e in events])
            with ZipFile(io.BytesIO(dest.read_bytes())) as z:
                self.assertIsNone(z.testzip())
                self.assertEqual(z.read('problem_statement/problem.txt').decode(), EXAMPLE['statement'] + '\n')
                self.assertEqual(len(z.namelist()), 3 + (1+result['count'])*2)
                for name in z.namelist():
                    if name.endswith('.in'):
                        x, y = map(int, z.read(name).split())
                        self.assertEqual(x+y, int(z.read(name[:-3]+'.ans')))
                self.assertFalse(any(name.endswith(('.py','.cpp')) for name in z.namelist()))

    def test_validator_protocol(self):
        class Validator(Arithmetic):
            def __call__(self, text, *args):
                if self.role == 'validator':
                    if not text:
                        return empty
                    return malformed if '__XMU_INVALID__' in text else valid
                return super().__call__(text, *args)

        ok, invalid, old = (0, 'OK'), (1, 'INVALID'), (0, 'INVALID')
        for cached, valid, empty, malformed, compatible in [
                (False, (0, ''), (1, ''), invalid, True), (True, ok, invalid, invalid, True),
                (True, ok, old, old, False), (False, ok, old, old, None),
                (True, ok, invalid, old, None), (True, ok, old, invalid, None),
                (True, (0, ''), old, old, None), (False, ok, (1, 'OK'), invalid, None),
                (False, (1, 'OK'), invalid, invalid, None), (False, ok, invalid, ok, None)]:
            with self.subTest(cached=cached, valid=valid, empty=empty, malformed=malformed), \
                    tempfile.TemporaryDirectory() as d, patch.object(verify, 'Program', Validator):
                dest = Path(d) / 'package.zip'
                if compatible is None:
                    with self.assertRaises(verify.Reject):
                        verify.verify(EXAMPLE, CODES, lambda *_: None, dest, allow_legacy=cached)
                    self.assertFalse(dest.exists())
                else:
                    result = verify.verify(EXAMPLE, CODES, lambda *_: None, dest, allow_legacy=cached)
                    self.assertIs(result['validatorCompatible'], compatible)

    def test_private_bundle_and_legacy_cache(self):
        class Legacy(Arithmetic):
            def __call__(self, text, *args):
                result = super().__call__(text, *args)
                return (0, result[1]) if self.role == 'validator' else result

        programs = {key: 'private-source-' + key for key in verify.ROLES}
        job = dict(userid=3, source='problem/12345', payload=json.dumps(EXAMPLE))
        with tempfile.TemporaryDirectory() as d, patch.dict(worker.os.environ, {'XMU_QOJ_STORE': d}), \
                patch.object(generator, 'ask', side_effect=AssertionError), patch.object(sources, 'fetch', side_effect=AssertionError), \
                patch.object(worker, 'programs', return_value=programs) as make:
            dest = Path(d) / 'package.zip'

            def replay(runner):
                output = io.StringIO()
                with patch.object(verify, 'Program', runner), redirect_stdout(output):
                    worker.build(job, dest)
                events = output.getvalue().splitlines()
                result = json.loads(events.pop())['result']
                version = result.pop('version')
                self.assertRegex(version, r'^[a-f0-9]{64}$')
                self.assertNotIn(version, ''.join(events))
                self.assertNotIn('private-source-', output.getvalue())
                with ZipFile(dest) as package:
                    for name in package.namelist():
                        self.assertNotIn(version, name)
                        self.assertNotIn(version.encode(), package.read(name))
                        self.assertNotIn(b'private-source-', package.read(name))
                path = Path(d) / '3' / (version + '.json')
                saved = json.loads(path.read_text())
                self.assertEqual(saved['programs'], programs)
                self.assertEqual(saved['report'], result)
                return path, saved

            path, saved = replay(Arithmetic)
            self.assertTrue(saved['report'].pop('validatorCompatible'))
            worker.save(path, saved)
            for _ in range(2):  # 旧版无字段，以及首次兼容后明确标记为 false 的缓存。
                restored, saved = replay(Legacy)
                self.assertEqual(restored, path)
                self.assertIs(saved['report']['validatorCompatible'], False)
            make.assert_called_once()

    def test_no_import_on_disagreement(self):
        for role in ['reference', 'brute', 'wrong', 'validator']:
            class Broken(Arithmetic):
                def __call__(self, text, *args):
                    if self.role == role:
                        if role == 'wrong':
                            return str(sum(map(int, text.split())))
                        return (0, 'OK') if role == 'validator' else '-99'
                    return super().__call__(text, *args)
            with self.subTest(role=role), tempfile.TemporaryDirectory() as d, patch.object(verify, 'Program', Broken):
                dest = Path(d) / 'package.zip'
                with self.assertRaises(verify.Reject):
                    verify.verify(EXAMPLE, CODES, lambda *_: None, dest)
                self.assertFalse(dest.exists())

    def test_retry_limit(self):
        with tempfile.TemporaryDirectory() as d, patch.dict(worker.os.environ, {'XMU_QOJ_STORE': d}), \
                patch.object(worker, 'verify', side_effect=verify.Reject('对拍不符')), \
                patch.object(worker, 'programs', return_value=CODES) as make, patch.object(worker, 'emit'):
            with self.assertRaises(generator.Hold):
                worker.build(dict(userid=1, source='problem/12345', payload=json.dumps(EXAMPLE)), Path(d)/'out.zip')
            self.assertEqual(make.call_count, 3)


if __name__ == '__main__':
    unittest.main()
