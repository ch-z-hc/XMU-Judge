"""只接受题面页中与当前编号一致的 QOJ 文档。下载地址不能由表单指定。"""
import base64
from html.parser import HTMLParser
import json
import os
import re
import socket
import textwrap
from urllib.parse import parse_qs, urlsplit

MAX_BYTES = 8 * 1024 * 1024


class Frame(HTMLParser):
    def __init__(self, markup, pid):
        super().__init__()
        self.pid = str(pid)
        self.path = None
        self.feed(markup)

    def handle_starttag(self, tag, attrs):
        spec = dict(attrs)
        if tag != 'iframe' or spec.get('id') != 'statements-pdf':
            return
        url = urlsplit(spec.get('src') or '')
        if (url.scheme in ('', 'https') and url.netloc in ('', 'qoj.ac') and url.path == '/download.php'
                and parse_qs(url.query, keep_blank_values=True) == {'type': ['statement'], 'id': [self.pid]}):
            self.path = '/download.php?type=statement&id=' + self.pid


def download(path, get):
    # 只接受下载入口返回的一次同站文件跳转，不复用任意 Location。
    if not re.fullmatch(r'/download\.php\?type=statement&id=[1-9][0-9]{0,7}', path):
        raise ValueError()
    status, headers, raw = get(path)
    if status in (301, 302, 303, 307, 308):
        link = urlsplit(headers.get('location', ''))
        if (link.scheme not in ('', 'https') or link.netloc not in ('', 'qoj.ac') or link.query or link.fragment
                or not re.fullmatch(r'/[A-Za-z0-9_-]{16}/[a-fA-F0-9]{64}/[a-fA-F0-9]{64}', link.path)):
            raise ValueError()
        status, headers, raw = get(link.path)
    if status != 200 or len(raw) > MAX_BYTES or not raw.startswith(b'%PDF-'):
        raise ValueError()
    return raw


def render(raw):
    if not raw.startswith(b'%PDF-') or len(raw) > MAX_BYTES:
        raise ValueError()
    with socket.socket(socket.AF_UNIX) as sock:
        sock.settimeout(44)
        sock.connect(os.getenv('XMU_QOJ_PDF_SOCKET', '/run/xmu-judge-qoj-pdf.sock'))
        sock.sendall(raw)
        sock.shutdown(socket.SHUT_WR)
        with sock.makefile('rb') as stream:
            blob = stream.read(24 * 1024 * 1024 + 1)
    if not blob or len(blob) > 24 * 1024 * 1024:
        raise ValueError()
    doc = json.loads(blob)
    if not isinstance(doc, dict) or not isinstance(doc.get('pages'), list) or not 1 <= len(doc['pages']) <= 31:
        raise ValueError()
    pages = [base64.b64decode(image, validate=True) for image in doc['pages']]
    for image in pages:
        if (not image.startswith(b'\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR')
                or not all(0 < int.from_bytes(image[i:i+4], 'big') <= 2000 for i in (16, 20))):
            raise ValueError()
    try:
        _, samples = parts(doc['text'])
    except ValueError:
        # 扫描件和并排样例没有可靠的逐行文本，交给两次独立读图核对。
        samples = []
    return pages, doc['scripts'], samples


def consistent(candidate, scripts, samples):
    # 多位上标必须整体加花括号，拒绝将指数 12 误排为上标 1 后接普通数字 2。
    statement = candidate['statement']
    spans = re.findall(r'\$\$([^$]+)\$\$|\$([^$\n]+)\$', statement)
    if statement.count('$') != sum(4 if a else 2 for a, b in spans):
        return False
    math = ' '.join(re.sub(r'\s+', '', a or b) for a, b in spans)
    for anchor in scripts:
        base, index = anchor[:-1].split('{')
        prefix = r'(?<!\d)' if base[0].isdigit() else ''
        suffix = r'(?:\{' + index + r'\}|' + index + ')' if len(index) == 1 else r'\{' + index + r'\}'
        if not re.search(prefix + re.escape(base) + suffix, math):
            return False
    if not candidate['samples']:
        return False

    def rows(cases):
        return [[line.split() for line in case[key].strip().splitlines()]
                for case in cases for key in ('input', 'output')]

    return not samples or rows(samples) == rows(candidate['samples'])


def parts(text):
    # 只支持可确定顺序的单栏文本和成对样例，无法定位分隔处时停止。
    text = re.sub(r'(?m)^[ \t]*第\s*\d+\s*页\s*(?:共\s*\d+\s*页)?[ \t]*$', '', text)
    text = text.replace('\f', '\n').strip()
    if re.search(r'如下图|如图所示|见下图|见图\s*\d|see (?:the )?figure|as (?:pictured|illustrated)', text, re.I):
        raise ValueError()
    head = re.compile(r'(?im)^[ \t]*(?:【([^】\n]{1,36})】|((?:sample (?:input|output)|样例(?:输入|输出))'
                      r'(?:[ \t]*#?\d+)?|explanation|notes?|constraints|样例说明|数据范围))[ \t]*[:：]?[ \t]*$')
    headings = list(head.finditer(text))
    statement, samples = [], []
    start, pending = 0, None
    for i, match in enumerate(headings):
        title = (match[1] or match[2]).strip()
        label = re.sub(r'[\s#0-9]', '', title.casefold())
        if label not in ('样例输入', '样例输出', 'sampleinput', 'sampleoutput'):
            continue
        end = headings[i+1].start() if i + 1 < len(headings) else len(text)
        block = textwrap.dedent(text[match.end():end].strip('\n')).strip('\n')
        if not block.strip():
            raise ValueError()
        if label in ('样例输入', 'sampleinput'):
            if pending is not None:
                raise ValueError()
            pending = block
        else:
            if pending is None:
                raise ValueError()
            samples.append({'input': pending, 'output': block})
            pending = None
        statement.append(text[start:match.start()])
        start = end
    if pending is not None or not samples:
        raise ValueError()
    statement.append(text[start:])
    content = re.sub(r'(?m)^[ \t]*【([^】\n]+)】[ \t]*$', r'## \1', '\n'.join(statement))
    content = re.sub(r'\n[ \t\n]+', '\n\n', content).strip()
    return content, samples
