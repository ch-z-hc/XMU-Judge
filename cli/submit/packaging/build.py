"""Build XMUOJ submit archives and publish installer assets."""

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
UNIX = NAME + '-unix'


def batch(action):
    return (f'@echo off\r\n"%~dp0submit.exe" --{action}-user\r\n'
            'set "xmu_rc=%errorlevel%"\r\npause\r\nexit /b %xmu_rc%\r\n').encode('ascii')


def checksums(files):
    return ''.join(f'{hashlib.sha256(data).hexdigest()}  {name}\n'
                   for name, data in sorted(files.items())).encode('ascii')


def windows_archive(folder, exe, readme, version):
    files = {'submit.exe': exe.read_bytes(), 'install.cmd': batch('install'),
             'uninstall.cmd': batch('uninstall'), 'README.md': readme,
             'VERSION': (version + '\n').encode('ascii')}
    files['SHA256SUMS'] = checksums(files)
    with zipfile.ZipFile(folder / (WINDOWS + '.zip'), 'w', compression=zipfile.ZIP_DEFLATED) as package:
        for name, data in files.items():
            package.writestr(WINDOWS + '/' + name, data)


def unix_installer():
    return (HERE / 'install.py').read_bytes().replace(b'\r\n', b'\n')


def unix_archive(folder, core, readme):
    files = {
        'submit': core,
        'README.md': readme,
        'install.py': unix_installer(),
    }
    files['SHA256SUMS'] = checksums(files)
    with tarfile.open(folder / (UNIX + '.tar.gz'), 'w:gz') as package:
        for name, data in files.items():
            info = tarfile.TarInfo(UNIX + '/' + name)
            info.mode = 0o755 if name == 'submit' else 0o644
            info.size = len(data)
            package.addfile(info, io.BytesIO(data))


def render_unix_script(folder, core, version):
    tar_path = folder / (UNIX + '.tar.gz')
    script = (HERE / 'install.sh').read_text(encoding='utf-8').replace('\r\n', '\n')
    script = (script.replace('{{unix_tar_sha256}}', hashlib.sha256(tar_path.read_bytes()).hexdigest())
              .replace('{{unix_bin_sha256}}', hashlib.sha256(core).hexdigest())
              .replace('{{version}}', version))
    return script.encode('utf-8')


def render_windows_script(folder, version):
    archive = folder / (WINDOWS + '.zip')
    with zipfile.ZipFile(archive) as package:
        executable = package.read(WINDOWS + '/submit.exe')
    script = (HERE / 'install.ps1').read_text(encoding='ascii')
    script = (script.replace('{{zip_sha256}}', hashlib.sha256(archive.read_bytes()).hexdigest())
              .replace('{{exe_sha256}}', hashlib.sha256(executable).hexdigest())
              .replace('{{version}}', version))
    return script.encode('ascii')


def installer_files(folder, core, version, unix_only=False):
    archives = [UNIX + '.tar.gz']
    scripts = {'install.sh': render_unix_script(folder, core, version)}
    if not unix_only:
        archives.append(WINDOWS + '.zip')
        scripts['install.ps1'] = render_windows_script(folder, version)
    packages = {name: (folder / name).read_bytes() for name in archives}
    scripts['SHA256SUMS.txt'] = checksums({**packages, **scripts})
    return scripts


def read_core():
    src = PROJECT / 'src' / 'submit.py'
    readme = (PROJECT / 'README.md').read_bytes().replace(b'\r\n', b'\n')
    core = src.read_bytes().replace(b'\r\n', b'\n')
    if not core.startswith(b'#!/usr/bin/env python3\n'):
        raise SystemExit('Unix 入口缺少 Python 3 声明。')
    version = re.search(rb'^VERSION = "(\d+\.\d+\.\d+)"', core, flags=re.M)[1].decode('ascii')
    return src, core, readme, version


def empty_directory(folder):
    folder.mkdir(parents=True, exist_ok=True)
    if any(folder.iterdir()):
        raise SystemExit('请指定一个空的发行目录。')


def verify_release(folder):
    _, core, _, version = read_core()
    expected = {'install.ps1', 'install.sh', WINDOWS + '.zip', UNIX + '.tar.gz', 'SHA256SUMS.txt'}
    if {path.name for path in folder.iterdir()} != expected:
        raise SystemExit('发布目录应仅包含两个平台的安装包、安装脚本和 SHA256SUMS.txt。')
    with zipfile.ZipFile(folder / (WINDOWS + '.zip')) as package:
        label = WINDOWS + '/VERSION'
        if label not in package.namelist() or package.read(label) != (version + '\n').encode('ascii'):
            raise SystemExit('Windows 包与当前版本不一致。')
    with tarfile.open(folder / (UNIX + '.tar.gz'), 'r:gz') as package:
        for name, content in (('submit', core), ('install.py', unix_installer())):
            members = [member for member in package.getmembers() if member.name == UNIX + '/' + name]
            if len(members) != 1 or not members[0].isfile() or package.extractfile(members[0]).read() != content:
                raise SystemExit(f'Unix 包中的 {name} 与当前源码不一致。')
    for name, data in installer_files(folder, core, version).items():
        if (folder / name).read_bytes() != data:
            raise SystemExit(f'{name} 与当前版本或安装包不一致。')


def build_unix_only(folder):
    empty_directory(folder)
    _, core, readme, version = read_core()
    unix_archive(folder, core, readme)
    for name, data in installer_files(folder, core, version, unix_only=True).items():
        (folder / name).write_bytes(data)


def build(folder):
    if os.name != 'nt' or platform.machine().lower() not in ('x86_64', 'amd64') or sys.maxsize < 2**32:
        raise SystemExit('请在 Windows x64 的 64 位 Python 下构建完整发行包（或加 --unix-only 仅构建 Linux/macOS 包）。')
    empty_directory(folder)
    src, core, readme, version = read_core()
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
        windows_archive(folder, exe, readme, version)
        unix_archive(folder, core, readme)
    for name, data in installer_files(folder, core, version).items():
        (folder / name).write_bytes(data)
    verify_release(folder)


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('directory', type=Path)
    actions = parser.add_mutually_exclusive_group()
    actions.add_argument('--unix-only', action='store_true', help='在空目录构建 Linux/macOS 测试包')
    actions.add_argument('--verify', action='store_true', help='发布前校验双平台安装包、安装脚本和清单')
    opts = parser.parse_args()
    target = opts.directory.resolve()
    if opts.verify:
        verify_release(target)
    elif opts.unix_only:
        build_unix_only(target)
    else:
        build(target)
