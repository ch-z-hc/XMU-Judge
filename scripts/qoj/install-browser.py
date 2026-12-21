"""为校内 Ubuntu 24.04 x86_64 解包用于下载图形浏览器的 Playwright 驱动。普通用户执行。"""
from hashlib import sha256
from http.client import IncompleteRead
from io import BytesIO
import json
import os
from pathlib import Path
import platform
import sys
import time
from urllib.request import urlopen
from zipfile import ZipFile


def download(url):
    for attempt in range(3):
        try:
            with urlopen(url, timeout=120) as response:
                return response.read()
        except (IncompleteRead, OSError):
            if attempt == 2:
                raise
            time.sleep(2 ** attempt)


def wheel(dest, name, version, digest):
    index = json.loads(download(f'https://pypi.org/pypi/{name}/{version}/json'))
    url = next(entry['url'] for entry in index['urls'] if entry['digests']['sha256'] == digest)
    blob = download(url)
    if sha256(blob).hexdigest() != digest:
        raise SystemExit(f'{name} 校验失败')
    with ZipFile(BytesIO(blob)) as z:
        z.extractall(dest)


def install(dest):
    if os.geteuid() == 0 or sys.version_info[:2] != (3, 12) or platform.machine() != 'x86_64':
        raise SystemExit('请以普通用户在 x86_64 上使用 Python 3.12。')
    dest.mkdir(mode=0o700)
    wheel(dest, 'playwright', '1.66.1', 'e7914239af3b60589b8f6c19ee6fb04a9d65ee094d1be30e7e839f5e71440aa7')
    (dest / 'playwright/driver/node').chmod(0o700)


if __name__ == '__main__':
    install(Path(sys.argv[1]))
