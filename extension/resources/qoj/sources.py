"""读取公开题面。网页、文件及公开索引都必须通过相同的结构检查。"""
import base64
import json
import math
from html.parser import HTMLParser
import re
import time
import urllib.error
import urllib.request

from generator import GRADING, Hold, indexed_problem, transcribe
import qoj_document


class LoginRequired(Hold):
    pass


def check_login(error):
    redirect = error.code in (301, 302, 303, 307, 308) and re.fullmatch(
        r'(?:https://qoj\.ac)?/login/?(?:\?.*)?', error.headers.get('Location', ''))
    if error.code == 401 or redirect:
        raise LoginRequired('QOJ 要求登录，请完成网页验证。')


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Page(HTMLParser):
    def __init__(self, markup):
        super().__init__()
        self.markup = markup
        self.lines, self.body, self.pre, self.links = [], [], [], []
        self.ignore = self.depth = 0
        self.in_pre = self.media = False
        self.table = None
        # QOJ 的 uoj-content 还含提交表单与讨论区。只取题面标签页。
        self.selectors = {'tab-statement'} if 'tab-statement' in markup else {
            'problem-statement', 'problem-content', 'statement-content', 'uoj-article'}
        self.feed(markup)
        self.close()

    def handle_starttag(self, tag, attrs):
        props = dict(attrs)
        if self.depth and tag == 'svg':
            self.media = True
        if tag in ('style', 'script', 'svg', 'noscript', 'template'):
            self.ignore += 1
        if self.ignore:
            return
        if tag == 'a' and props.get('href'):
            self.links.append(props['href'])
        if tag in ('div', 'article', 'section'):
            ident = (props.get('id') or '') + ' ' + (props.get('class') or '')
            if self.depth or set(ident.split()) & self.selectors:
                self.depth += 1
        if self.depth and tag in ('img', 'iframe', 'object', 'embed', 'canvas'):
            self.media = True
        # 只接收可逐行读取的分档表，保留列边界。复杂表格仍按无法完整解析处理。
        if self.depth and tag == 'table':
            if self.table is not None or self.in_pre:
                self.media = True
            self.table = len(self.body)
        if self.table is not None:
            if tag == 'pre' or any(props.get(k, '1') != '1' for k in ('rowspan', 'colspan')):
                self.media = True
            if tag in ('th', 'td'):
                self.handle_data(' | ')
            if tag in ('sub', 'sup'):
                self.handle_data('_{' if tag == 'sub' else '^{')
        if tag == 'pre' and self.depth:
            self.in_pre = True
            self.pre.append([])
        if tag in ('br', 'p', 'pre', 'div', 'tr', 'li', 'h1', 'h2', 'h3', 'h4', 'h5'):
            self.handle_data('\n')
            if tag in ('h1', 'h2', 'h3', 'h4', 'h5'):
                self.handle_data('## ')

    def handle_endtag(self, tag):
        if tag in ('style', 'script', 'svg', 'noscript', 'template'):
            self.ignore = max(0, self.ignore - 1)
        if self.ignore:
            return
        if self.table is not None:
            if tag in ('sub', 'sup'):
                self.handle_data('}')
            if tag == 'tr':
                self.handle_data(' |\n')
            if tag == 'table':
                rows = ''.join(self.body[self.table:])
                if ' | ' not in rows or not GRADING.search(rows):
                    self.media = True
                self.table = None
        if tag == 'pre':
            self.in_pre = False
        if self.depth and tag in ('div', 'article', 'section'):
            self.depth -= 1
        if tag in ('p', 'pre', 'div', 'li', 'h1', 'h2', 'h3', 'h4', 'h5'):
            self.handle_data('\n')

    def handle_data(self, data):
        if not self.ignore:
            self.lines.append(data)
            if self.depth:
                if self.in_pre:
                    self.pre[-1].append(data)
                else:
                    self.body.append(data)

    def metadata(self, pid):
        text = ''.join(self.lines)
        title = re.search(rf'#\s*{pid}\s*[.．]\s*([^\r\n]+)', text)
        limit = re.search(r'(?:time limit|时间限制)\s*[:：]?\s*([\d.]+)\s*(ms|s|秒)', text, re.I)
        memory = re.search(r'(?:memory limit|空间限制|内存限制)\s*[:：]?\s*(\d+)\s*(?:MB|MiB)', text, re.I)
        if not (title and limit and memory):
            raise Hold('无法核对 QOJ 题号或时空限制，请补充 JSON 题面。')
        return {'id': pid, 'title': title.group(1).strip(),
                'time': float(limit.group(1)) / (1000 if limit.group(2).lower() == 'ms' else 1),
                'memory': int(memory.group(1))}

    def problem(self, pid):
        metadata = self.metadata(pid)
        if self.media or self.table is not None or not (self.body and self.pre and len(self.pre) % 2 == 0):
            raise Hold('无法完整解析页面的题号、题面、限制或样例，请补充 JSON 题面。')
        blocks = [''.join(data).strip('\n') for data in self.pre]
        heading = re.compile(r'## (?:样例(?: *[0-9]+)?(?:输入|输出)?|samples?|examples?|sample (?:input|output)|(?:input|output) [0-9]+)(?: *[0-9]+)?', re.I)
        body = '\n'.join(line for line in ''.join(self.body).splitlines() if not heading.fullmatch(line.strip()))
        body = re.sub(r'\n[ \t\n]+', '\n\n', body).strip()
        return {**metadata, 'statement': body,
                'samples': [{'input': a, 'output': b} for a, b in zip(blocks[::2], blocks[1::2])]}

    def contest(self, cid):
        text = ' '.join(''.join(self.lines).split())
        if not re.search(r'(?:contest (?:has )?ended|contest (?:is )?over|status\s*[:：]?\s*(?:ended|finished)|比赛已结束)', text, re.I):
            raise Hold('未核实比赛已结束，请改用已公开的题号清单。')
        keys = {}
        for href in self.links:
            m = re.fullmatch(rf'(?:https://qoj\.ac)?/contest/{cid}/problem/([1-9]\d{{0,7}})/?', href)
            if m:
                keys[int(m[1])] = True
        if not 1 <= len(keys) <= 30:
            raise Hold('无法核实完整题单或题目超过 30 道，请分批输入题号。')
        return list(keys)


def throttle(cache):
    # 验证页和限流响应按来源退避，避免整批反复请求。
    timer = cache / 'next-request'
    wait = float(timer.read_text()) - time.time() if timer.exists() else 0
    if wait > 3:
        return False
    if wait > 0:
        time.sleep(wait)
    timer.write_text(str(time.time() + 2))
    return True


def document(path, cache):
    if not throttle(cache):
        raise Hold('QOJ 暂时限制访问，稍后再试。')
    client = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    req = urllib.request.Request('https://qoj.ac' + path, headers={'User-Agent': 'XMU-Judge/1.0'})
    try:
        with client.open(req, timeout=15) as r:
            return r.status, r.headers, r.read(qoj_document.MAX_BYTES + 1)
    except urllib.error.HTTPError as e:
        check_login(e)
        if e.code in (403, 429, 503):
            (cache / 'next-request').write_text(str(time.time() + 900))
            raise Hold('QOJ 未允许读取题面 PDF，请稍后重试或使用已验证的账号。')
        return e.code, e.headers, b''


def fetch(source, cache):
    if not throttle(cache):
        return None
    timer = cache / 'next-request'
    url = 'https://qoj.ac/' + source
    client = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    try:
        with client.open(urllib.request.Request(url, headers={'User-Agent': 'XMU-Judge/1.0'}), timeout=15) as r:
            raw = r.read(2_000_001)
            if len(raw) > 2_000_000 or r.headers.get_content_type() != 'text/html':
                raise Hold('在线题面过大或格式不支持，请补充文件。')
            markup = raw.decode()
            if re.search(r'<title>\s*(?:Login|Sign in|登录)', markup, re.I):
                raise LoginRequired('QOJ 要求登录，请完成网页验证。')
            if re.search(r'<title>\s*Just a moment', markup, re.I):
                timer.write_text(str(time.time() + 900))
                return None
            return Page(markup)
    except urllib.error.HTTPError as e:
        check_login(e)
        if e.code in (403, 429, 503):
            retry = e.headers.get('Retry-After', '')
            timer.write_text(str(time.time() + max(900, int(retry) if re.fullmatch(r'\d{1,7}', retry) else 0)))
            return None
        raise Hold(f'QOJ 返回 HTTP {e.code}，请核对题号、公开状态和访问权限。')
    except (OSError, UnicodeError):
        return None


def validate(data, pid):
    if not isinstance(data, dict) or data.get('id') != pid:
        raise Hold('补充文件中的 id 与 QOJ 题号不一致。')
    name, text, cases = (data.get(k) for k in ('title', 'statement', 'samples'))
    if (not isinstance(name, str) or not name.strip() or len(name) > 120 or re.search(r'[\x00-\x1f<>]', name)
            or not isinstance(text, str) or not 15 <= len(text.strip()) <= 30000):
        raise Hold('请核实标题与完整题面，题面上限为 30,000 字符。')
    if re.search(r'交互题|提交答案题|输出任意|任意一组解|绝对误差|相对误差|特殊判题|按答案质量计分|'
                 r'\b(?:interactive|special judge|absolute error|relative error|output any|print any)\b', text, re.I):
        raise Hold('可能需要特殊判题或分档计分，已暂停普通题导入。')
    secs, mem = data.get('time'), data.get('memory')
    if (type(secs) not in (int, float) or not .01 <= secs <= 60 or not math.isfinite(secs)
            or type(mem) is not int or not 1 <= mem <= 2048):
        raise Hold('请核对时间限制（秒）和内存限制（MB）。')
    if not isinstance(cases, list) or not 1 <= len(cases) <= 30:
        raise Hold('题面需要至少一组公开样例。')
    samples = []
    for case in cases:
        if not isinstance(case, dict) or not all(isinstance(case.get(k), str) and case[k].strip()
                                               for k in ('input', 'output')):
            raise Hold('请核实每个样例的输入和输出。')
        samples.append({k: case[k].replace('\r\n', '\n').rstrip('\n') + '\n' for k in ('input', 'output')})
    if sum(len(s['input'])+len(s['output']) for s in samples) > 30000:
        raise Hold('样例过长，请人工复核。')
    return dict(id=pid, title=name.strip(), statement=text.strip(), samples=samples, time=float(secs), memory=mem)


def load(source, payload, cache, report, account_page=None, account_pdf=None):
    if not re.fullmatch(r'(?:contest|problem)/[1-9]\d{0,7}', source):
        raise Hold('来源格式不正确。')
    pid = int(source.split('/')[1])
    report('读取题面' if source.startswith('problem') else '核对比赛', 4,
           '正在读取补充文件' if payload else ('核对登录后读取的页面' if account_page is not None else '检查 QOJ 公开页面'))
    try:
        if payload:
            payload = payload.lstrip('\ufeff \t\r\n')
            data = Page(payload).problem(pid) if payload.startswith('<') else json.loads(payload)
            if not isinstance(data, dict) or data.get('format') != 'browser-v1':
                return validate(data, pid), '补充题面'
            account_page, account_pdf = data.get('html'), data.get('pdf')
            if not source.startswith('problem/') or not isinstance(account_page, str) or not account_page:
                raise Hold('浏览器未传回对应题号的题面。')
            report('核对浏览器题面', 6, '核对题号、时空限制与题面格式')
        page = Page(account_page) if account_page is not None else fetch(source, cache)
        if source.startswith('contest'):
            if page is None:
                raise Hold('暂时无法读取比赛页，请分批填写已公开题号。')
            return page.contest(pid), '比赛'
        if page is None:
            report('核对公开索引', 9, '直连暂不可用，Codex 正在核对公开题页、限制和样例')
            data = indexed_problem(pid)
            origin = 'Codex 根据 QOJ 公开索引整理'
        else:
            origin = '浏览器补充题面' if payload else ('QOJ 登录后读取' if account_page is not None else 'QOJ 公开题页')
            path = qoj_document.Frame(page.markup, pid).path
            if path:
                data = page.metadata(pid)
                report('读取 PDF 题面', 9, '核对题号，在隔离环境中渲染原页并提取文字位置')
                try:
                    raw = (base64.b64decode(account_pdf or '', validate=True) if account_page is not None
                           else qoj_document.download(path, lambda link: document(link, cache)))
                    pages, scripts, samples = qoj_document.render(raw)
                except (ValueError, OSError):
                    raise Hold('无法完整渲染 PDF 题面，请检查文件大小、页数和渲染服务。')
                data['statement'], data['samples'] = transcribe(data, pages, scripts, samples, report)
                origin += '（PDF 原页识别与复核）'
            else:
                data = page.problem(pid)
        return validate(data, pid), origin
    except (ValueError, TypeError, RecursionError):
        raise Hold('题面解析失败，请核对 UTF-8 文件内容和字段格式。')
