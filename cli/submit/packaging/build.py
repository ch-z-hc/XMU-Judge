"""Build both XMUOJ submit archives on Windows x64 with PyInstaller."""

import argparse
import hashlib
import io
import os
import platform
import re
import subprocess
import sys
import tarfile
import tempfile
import zipfile
from pathlib import Path


HERE = Path(__file__).resolve().parent
PROJECT = HERE.parent
NAME = 'xmu-submit'
WINDOWS = NAME + '-windows-x64'
LINUX = NAME + '-linux'


def batch(action):
    return (f'@echo off\r\n"%~dp0submit.exe" --{action}-user\r\n'
            'set "xmu_rc=%errorlevel%"\r\npause\r\nexit /b %xmu_rc%\r\n').encode('ascii')


def checksums(files):
    return ''.join(f'{hashlib.sha256(data).hexdigest()}  {name}\n'
                   for name, data in sorted(files.items())).encode('ascii')


def windows_archive(folder, exe, readme):
    files = {'submit.exe': exe.read_bytes(), 'install.cmd': batch('install'),
             'uninstall.cmd': batch('uninstall'), 'README.md': readme}
    files['SHA256SUMS'] = checksums(files)
    with zipfile.ZipFile(folder / (WINDOWS + '.zip'), 'w', compression=zipfile.ZIP_DEFLATED) as package:
        for name, data in files.items():
            package.writestr(WINDOWS + '/' + name, data)


def linux_archive(folder, core, readme):
    files = {'submit': core, 'README.md': readme, 'install.py': (HERE / 'install.py').read_bytes()}
    files['SHA256SUMS'] = checksums(files)
    with tarfile.open(folder / (LINUX + '.tar.gz'), 'w:gz') as package:
        for name, data in files.items():
            info = tarfile.TarInfo(LINUX + '/' + name)
            info.mode = 0o755 if name == 'submit' else 0o644
            info.size = len(data)
            package.addfile(info, io.BytesIO(data))


def build(folder):
    if os.name != 'nt' or platform.machine().lower() not in ('x86_64', 'amd64') or sys.maxsize < 2**32:
        raise SystemExit('请在 Windows x64 的 64 位 Python 下构建。')
    folder.mkdir(parents=True, exist_ok=True)
    if any(folder.iterdir()):
        raise SystemExit('请指定一个空的发行目录。')
    src = PROJECT / 'src' / 'submit.py'
    readme = (PROJECT / 'README.md').read_bytes()
    core = src.read_bytes().replace(b'\r\n', b'\n')
    if not core.startswith(b'#!/usr/bin/env python3\n'):
        raise SystemExit('Linux 入口缺少 Python 3 声明。')
    version = re.search(rb'^VERSION = "(\d+\.\d+\.\d+)"', core, flags=re.M)[1].decode('ascii')
    with tempfile.TemporaryDirectory(prefix='xmu-build-', dir=folder.parent) as temp:
        temp = Path(temp)
        env = dict(os.environ, PYINSTALLER_CONFIG_DIR=str(temp / 'cache'))
        subprocess.run([sys.executable, '-m', 'PyInstaller', '--onefile', '--clean', '--noupx',
                        '--log-level', 'WARN', '--python-option', 'X utf8', '--paths', str(src.parent),
                        '--name', 'submit', '--distpath', str(temp / 'bin'), '--workpath', str(temp / 'work'),
                        '--specpath', str(temp / 'spec'), str(HERE / 'windows.py')], env=env, check=True)
        exe = temp / 'bin' / 'submit.exe'
        if subprocess.check_output([exe, '--version']).decode().strip() != 'XMUOJ submit ' + version:
            raise SystemExit('版本号不一致。')
        if core != src.read_bytes().replace(b'\r\n', b'\n'):
            raise SystemExit('构建期间入口文件发生变化。')
        windows_archive(folder, exe, readme)
        linux_archive(folder, core, readme)
    page = (HERE / 'index.html').read_text(encoding='utf-8').replace('{{version}}', version)
    (folder / 'index.html').write_bytes(page.encode('utf-8'))
    (folder / 'SHA256SUMS.txt').write_bytes(checksums({f.name: f.read_bytes() for f in folder.iterdir()}))


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('directory', type=Path)
    build(parser.parse_args().directory.resolve())
