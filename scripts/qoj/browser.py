"""由 systemd 为每次操作创建独立环境。只和 QOJ 通信，不输出异常正文。"""
from base64 import b64encode
from html.parser import HTMLParser
import json
import os
from pathlib import Path
import re
import sys
from urllib.parse import unquote, urlsplit

BASE = 'https://qoj.ac'
LOGIN = BASE + '/login'


class Stop(Exception):
    def __init__(self, status, retry=0):
        self.result = {'status': status, 'retry': retry}


class Navigation(HTMLParser):
    """只核对导航中的登录身份，不把导航、脚本或登录信息当成题面。"""

    def __init__(self, markup, name):
        super().__init__()
        self.name = name
        self.logout = self.profile = self.login = False
        self.feed(markup)

    def handle_starttag(self, tag, attrs):
        props = dict(attrs)
        if tag == 'input' and props.get('type') == 'password':
            self.login = True
        if tag != 'a':
            return
        try:
            dest = urlsplit(props.get('href') or '')
        except ValueError:
            return
        if dest.netloc and dest.netloc != 'qoj.ac':
            return
        path = unquote(dest.path).rstrip('/')
        if path == '/login':
            self.login = True
        if path == '/logout':
            self.logout = True
        if path.casefold() == ('/user/profile/' + self.name).casefold():
            self.profile = True

    @property
    def signed(self):
        return not self.login and self.logout and self.profile


def check(status, markup, headers):
    delay = headers.get('retry-after', '')
    retry = int(delay) if re.fullmatch('[0-9]{1,7}', delay) else 900
    if (headers.get('cf-mitigated') == 'challenge'
            or re.search(r'<title>\s*(Just a moment|Attention Required|请稍候)', markup, re.I)
            or status == 403 and '/cdn-cgi/challenge-platform/' in markup):
        raise Stop('challenge', retry)
    if status in (429, 503):
        raise Stop('limited', retry)
    if status in (403, 404):
        raise Stop('denied')
    if status != 200:
        raise Stop('unavailable')


def allow(route):
    request = route.request
    uri = urlsplit(request.url)
    # 登录页只加载同源脚本和样式，凭据只允许提交至本站登录表单。
    allowed = uri.scheme == 'https' and uri.netloc == 'qoj.ac' and (
        (request.method == 'GET' and request.resource_type in ('script', 'stylesheet'))
        or (request.method in ('GET', 'POST') and uri.path in ('/login', '/login/') and not uri.query)
        or (request.method == 'GET' and uri.path == '/'))
    if not allowed or request.redirected_from:
        return route.abort()
    # 禁止浏览器自动跟随 307 / 308 转发登录请求体。成功跳转后另行检查首页身份。
    response = route.fetch(max_redirects=0, timeout=10000)
    if response.headers.get('cf-mitigated') == 'challenge':
        # 验证页脚本可能在读取登录表单前改写地址。只保留状态与退避时间，不执行脚本。
        headers = {k: v for k, v in response.headers.items() if k in ('cf-mitigated', 'retry-after')}
        return route.fulfill(status=response.status, headers=headers, content_type='text/html', body='')
    if response.status in (301, 302, 303, 307, 308):
        if request.method == 'POST' and response.status in (302, 303):
            return route.fulfill(status=200, body='')
        return route.abort()
    return route.fulfill(response=response)


def read(context, path, name):
    # 登录后的题面只读 HTML。不执行题面脚本，不跟随跳转。
    response = context.request.get(BASE + path, max_redirects=0, timeout=10000)
    try:
        if response.status in (301, 302, 303, 307, 308):
            dest = urlsplit(response.headers.get('location', ''))
            if dest.netloc in ('', 'qoj.ac') and dest.path == '/login':
                return None
            raise Stop('denied')
        if response.status == 401:
            return None
        raw = response.body()
        if len(raw) > 2_000_000:
            raise Stop('unsupported')
        markup = raw.decode()
        check(response.status, markup, response.headers)
        if not response.headers.get('content-type', '').startswith('text/html'):
            raise Stop('unsupported')
        nav = Navigation(markup, name)
        if nav.login:
            return None
        if not nav.signed:
            raise Stop('unsupported')
        return markup
    finally:
        response.dispose()


def login_form(page):
    response = page.goto(LOGIN, wait_until='domcontentloaded', timeout=12000)
    if not response:
        raise Stop('unsupported')
    check(response.status, response.text(), response.headers)
    if page.url != LOGIN:
        raise Stop('unsupported')
    if page.locator('input[name*="captcha"], .g-recaptcha, .cf-turnstile, iframe[src*="challenges.cloudflare.com"]').count():
        raise Stop('challenge')
    password = page.locator('form input[type="password"]:visible')
    if password.count() != 1:
        raise Stop('unsupported')
    form = password.locator('xpath=ancestor::form[1]')
    username = form.locator('input[name="username"], #input-username, input[autocomplete="username"], input[type="text"]:visible')
    button = form.locator('button[type="submit"], input[type="submit"], button:not([type])')
    if username.count() != 1 or button.count() != 1 or page.url != LOGIN:
        raise Stop('unsupported')
    return username, password, button


def login(context, data):
    from playwright.sync_api import TimeoutError as BrowserTimeout
    page = context.new_page()
    page.set_default_timeout(8000)
    username, password, button = login_form(page)
    # 保留 QOJ 自己的表单逻辑、令牌和密码处理方式。
    username.fill(data['name'])
    password.fill(data['password'])
    try:
        with page.expect_response(lambda r: r.request.method == 'POST' and r.url.rstrip('/') == LOGIN) as submitted:
            button.click()
        result = submitted.value
        if result.status in (403, 429, 503) or result.headers.get('cf-mitigated') == 'challenge':
            check(result.status, result.text(), result.headers)
        if result.status in (400, 401, 422):
            raise Stop('invalid')
        if result.status not in (200, 302, 303):
            raise Stop('unsupported')
    except BrowserTimeout:
        check(200, page.content(), {})
        raise Stop('unsupported')
    if read(context, '/', data['name']) is None:
        raise Stop('invalid')
    page.close()


def run(context, data):
    source = data['source']
    if source is not None and not re.fullmatch(r'(problem|contest)/[1-9][0-9]{0,7}', source):
        raise Stop('denied')
    markup = None
    if data['cookies']:
        context.add_cookies(data['cookies'])
        markup = read(context, '/' + (source or ''), data['name'])
    if markup is None:
        context.clear_cookies()
        login(context, data)
        if source:
            markup = read(context, '/' + source, data['name'])
            if markup is None:
                raise Stop('expired')
    cookies = [c for c in context.cookies(BASE + '/') if c['domain'].lstrip('.') == 'qoj.ac']
    if not cookies or len(json.dumps(cookies)) > 30000:
        raise Stop('unsupported')
    pdf = ''
    if source and source.startswith('problem/'):
        import qoj_document
        path = qoj_document.Frame(markup, source.split('/')[1]).path
        if path:
            def get(link):
                reply = context.request.get(BASE + link, max_redirects=0, timeout=10000)
                try:
                    if reply.status == 401:
                        raise Stop('expired')
                    if reply.status in (403, 429, 503):
                        check(reply.status, '', reply.headers)
                    return reply.status, reply.headers, reply.body()
                finally:
                    reply.dispose()
            try:
                pdf = b64encode(qoj_document.download(path, get)).decode('ascii')
            except ValueError:
                raise Stop('denied')
    return {'status': 'ready', 'cookies': cookies, 'page': markup if source else '', 'pdf': pdf}


def serve():
    from playwright.sync_api import sync_playwright
    data = json.loads(sys.stdin.buffer.readline(65536))
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=str(Path(__file__).with_name('chromium')),
                                     args=['--no-zygote', '--disable-gpu', '--disable-background-networking', '--disable-quic'])
        try:
            context = browser.new_context(service_workers='block', accept_downloads=False)
            context.route('**/*', allow)
            context.route_web_socket('**/*', lambda ws: ws.close())
            return run(context, data)
        finally:
            browser.close()


if __name__ == '__main__':
    sys.path.insert(0, str(Path(__file__).resolve().parent))
    try:
        reply = serve()
    except Stop as e:
        reply = e.result
    except Exception:
        reply = {'status': 'unavailable'}
    try:
        print(json.dumps(reply, ensure_ascii=False), flush=True)
    except (BrokenPipeError, ConnectionResetError):
        os._exit(0)
