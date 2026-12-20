"""断网临时用户解析 PDF。原件和渲染结果只在本次请求的内存与 tmpfs 中存在。"""
import base64
import json
from pathlib import Path
import re
import subprocess
import sys
import tempfile
from xml.etree import ElementTree

BIN = Path(__file__).resolve().parent / 'usr/bin'
MIB = 1024 * 1024


def scripts(xml):
    # 从相邻字形的大小、水平间隙和垂直偏移取简单上下标，作为独立于视觉识别的核对依据。
    found = set()
    for page in ElementTree.fromstring(xml).findall('page'):
        runs = page.findall('text')
        for a, b in zip(runs, runs[1:]):
            base = re.search(r'([A-Za-z]|\d+)$', ''.join(a.itertext()))
            index = ''.join(b.itertext()).strip()
            if not base or not re.fullmatch(r'[A-Za-z]|[0-9]{1,6}', index):
                continue
            height = int(a.get('height'))
            gap = int(b.get('left')) - int(a.get('left')) - int(a.get('width'))
            # 比例字体的字框可能局部重叠，尤其是字母右上方的指数。
            if not (height > 0 and -.25 * height <= gap <= .12 * height
                    and .5 * height <= int(b.get('height')) <= .83 * height):
                continue
            offset = (int(b.get('top')) - int(a.get('top'))) / height
            if -.55 <= offset <= -.08:
                found.add(base[1] + '^{' + index + '}')
            elif .32 <= offset <= .70:
                found.add(base[1] + '_{' + index + '}')
    return sorted(found)


def render(raw):
    if not raw.startswith(b'%PDF-') or len(raw) > 8 * MIB:
        raise ValueError()

    def run(tool, *args):
        return subprocess.run([BIN / tool, *args], input=raw, stdout=subprocess.PIPE,
                              stderr=subprocess.DEVNULL, check=True).stdout

    count = re.search(rb'(?m)^Pages:\s+(\d+)', run('pdfinfo', '-'))
    if not count or not 1 <= int(count[1]) <= 31:
        raise ValueError()
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        run('pdftoppm', '-scale-to', '2000', '-png', '-', root / 'page')
        files = sorted(root.glob('page-*.png'), key=lambda p: int(p.stem[5:]))
        if ([int(p.stem[5:]) for p in files] != list(range(1, int(count[1]) + 1))
                or sum(p.stat().st_size for p in files) > 16 * MIB):
            raise ValueError()
        images = [base64.b64encode(f.read_bytes()).decode('ascii') for f in files]
        # 文字层可能为空，或把上下标压到同一行。只用它交叉核对，不直接用作题面。
        text = run('pdftotext', '-layout', '-enc', 'UTF-8', '-', '-').decode()
        if len(text) > 150000:
            raise ValueError()
        try:
            anchors = scripts(run('pdftohtml', '-xml', '-i', '-stdout', '-zoom', '2', '-', root / 'layout'))
        except (ElementTree.ParseError, subprocess.CalledProcessError, TypeError, ValueError):
            anchors = []
        return dict(pages=images, text=text, scripts=anchors)


if __name__ == '__main__':
    try:
        json.dump(render(sys.stdin.buffer.read(8 * MIB + 1)), sys.stdout, ensure_ascii=False)
    except (OSError, ValueError, subprocess.CalledProcessError):
        sys.exit(1)
