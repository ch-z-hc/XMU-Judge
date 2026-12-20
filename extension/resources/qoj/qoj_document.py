"""只接受题面页中与当前编号一致的 QOJ 文档。下载地址不能由表单指定。"""
from html.parser import HTMLParser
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


def extract(raw):
    if not raw.startswith(b'%PDF-') or len(raw) > MAX_BYTES:
        raise ValueError()
    with socket.socket(socket.AF_UNIX) as sock:
        sock.settimeout(18)
        sock.connect(os.getenv('XMU_QOJ_PDF_SOCKET', '/run/xmu-judge-qoj-pdf.sock'))
        sock.sendall(raw)
        sock.shutdown(socket.SHUT_WR)
        with sock.makefile('rb') as stream:
            text = stream.read(150001).decode()
    if not text.strip() or len(text) > 35000 or '\ufffd' in text or text.count('\f') >= 32 or not text.endswith('\f'):
        raise ValueError()
    return parts(text)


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
