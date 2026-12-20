"""为校内 Ubuntu 24.04 x86_64 创建独立的 QOJ 登录运行目录。普通用户执行。"""
from base64 import b64encode
from hashlib import sha256, sha512
from http.client import IncompleteRead
from io import BytesIO
import json
import os
from pathlib import Path
import platform
import shutil
import sys
import tarfile
import tempfile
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
    wheel(dest, 'greenlet', '3.5.6', '975736b002ed080d124cf81a79cb7e05cb26d6b3f5c7a7b651c0fcce70353aa1')
    package = download('https://registry.npmjs.org/@sparticuz/chromium/-/chromium-158.0.1.tgz')
    digest = 'Dke+49EVhHZTFiaNV65V7+U0WCQMvQp1cDSs14zy5lSPu5hQgkv0Z13L9JOCfTKMGImHEhN9R/BlOugLE+G5Vw=='
    if b64encode(sha512(package).digest()).decode() != digest:
        raise SystemExit('Chromium 校验失败')
    with tempfile.TemporaryDirectory() as tmp, tarfile.open(fileobj=BytesIO(package)) as tar:
        wheel(tmp, 'brotli', '1.2.1', '4b9dd0173ca5e01d1eb307d3c184fe8c09bdc168ede560889b1018d216d38c61')
        sys.path.insert(0, tmp)
        import brotli
        data = tar.extractfile('package/bin/chromium.br').read()
        (dest / 'chromium').write_bytes(brotli.decompress(data))
    shutil.copyfile(Path(__file__).with_name('browser.py'), dest / 'browser.py')
    shutil.copyfile(Path(__file__).resolve().parents[2] / 'extension/resources/qoj/qoj_document.py', dest / 'qoj_document.py')
    for file in dest.rglob('*'):
        file.chmod(0o755 if file.is_dir() or file.name in ('node', 'chromium') else 0o644)
    dest.chmod(0o755)


if __name__ == '__main__':
    install(Path(sys.argv[1]))
