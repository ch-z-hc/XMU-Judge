"""Install a downloaded XMUOJ submit for one user, or remove this copy."""

import ctypes
import hashlib
import os
import sys
import tempfile
from pathlib import Path


class InstallError(Exception):
    pass


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def replace_file(path, content, mode):
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as stream:
        tmp = Path(stream.name)
        try:
            stream.write(content)
            stream.close()
            tmp.chmod(mode)
            os.replace(tmp, path)
        finally:
            tmp.unlink(missing_ok=True)


def same_directory(entry, directory):
    return entry and Path(os.path.expandvars(entry.strip('"'))).resolve() == directory.resolve()


def check_commands(directory, windows, path):
    names = ['submit']
    if windows:
        names += ['submit' + ext for ext in ('.exe', '.com', '.bat', '.cmd', '.ps1')]
    for entry in path.split(os.pathsep):
        if not entry or same_directory(entry, directory):
            continue
        for name in names:
            file = Path(os.path.expandvars(entry.strip('"'))) / name
            if file.is_file() and (windows or os.access(file, os.X_OK)):
                raise InstallError('已有其他 submit 命令，未更改安装或 PATH。可直接运行压缩包内的程序。')


def windows_path(new_value=None):
    import winreg

    access = winreg.KEY_READ | (winreg.KEY_SET_VALUE if new_value is not None else 0)
    with winreg.OpenKey(winreg.HKEY_CURRENT_USER, 'Environment', 0, access) as key:
        try:
            value, kind = winreg.QueryValueEx(key, 'Path')
        except FileNotFoundError:
            value, kind = '', winreg.REG_EXPAND_SZ
        if kind not in (winreg.REG_SZ, winreg.REG_EXPAND_SZ):
            raise InstallError('当前用户 PATH 类型异常，未更改。')
        if new_value is None:
            return value
        if new_value:
            winreg.SetValueEx(key, 'Path', 0, kind, new_value)
        else:
            winreg.DeleteValue(key, 'Path')
    ctypes.windll.user32.SendMessageTimeoutW(0xFFFF, 0x1A, 0, ctypes.c_wchar_p('Environment'), 2, 1000, None)


def setup(source, directory, remove=False, windows=False):
    target = directory / ('submit.exe' if windows else 'submit')
    marker = directory / '.xmu-submit'
    if directory.is_symlink() or target.is_symlink() or marker.is_symlink():
        raise InstallError('安装位置包含符号链接，未更改。')
    if source.resolve() == target.resolve():
        raise InstallError('请从解压目录运行安装或卸载程序。')
    added = False
    if target.exists() or marker.exists():
        if not (target.is_file() and marker.is_file()):
            raise InstallError('安装位置已有其他文件，未更改。')
        lines = marker.read_text(encoding='ascii').splitlines()
        if len(lines) != 2 or lines[0] != 'xmu-submit ' + digest(target) or lines[1] not in ('0', '1'):
            raise InstallError('安装内容已变更，未覆盖或删除。')
        added = lines[1] == '1'
    elif remove:
        print('当前用户尚未安装 XMUOJ submit。')
        return

    if windows and directory.exists() and not remove and any(p not in (marker, target) for p in directory.iterdir()):
        raise InstallError('安装目录中已有其他文件，未更改。')
    user_path = windows_path() if windows else ''
    if remove:
        if added and str(directory) in user_path.split(os.pathsep):
            entries = user_path.split(os.pathsep)
            entries.remove(str(directory))
            windows_path(os.pathsep.join(entries))
        target.unlink()
        marker.unlink()
        if windows and not any(directory.iterdir()):
            directory.rmdir()
        print('已卸载 XMUOJ submit。')
        return

    search = os.environ.get('PATH', '')
    check_commands(directory, windows, search)
    if windows:
        if ';' in str(directory) or '%' in str(directory):
            raise InstallError('安装目录包含 PATH 不支持的字符。')
        check_commands(directory, True, user_path)
    missing = windows and not any(same_directory(x, directory) for x in user_path.split(os.pathsep))
    payload = source.read_bytes()
    owner = f'xmu-submit {hashlib.sha256(payload).hexdigest()}\n{int(added or missing)}\n'
    directory.mkdir(mode=0o700, parents=True, exist_ok=True)
    previous = target.read_bytes() if target.exists() else None
    previous_owner = marker.read_bytes() if marker.exists() else None
    replace_file(target, payload, 0o755)
    try:
        replace_file(marker, owner.encode('ascii'), 0o600)
        if missing:
            windows_path(user_path + (os.pathsep if user_path else '') + str(directory))
    except OSError:
        if previous is None:
            target.unlink()
            marker.unlink(missing_ok=True)
        else:
            replace_file(target, previous, 0o755)
            replace_file(marker, previous_owner, 0o600)
        raise
    print('已安装 XMUOJ submit。')
    if windows:
        print('请重新打开终端，在代码目录执行 submit 13 a.cpp。')
    elif not any(same_directory(x, directory) for x in search.split(os.pathsep)):
        print('请在当前终端执行 export PATH="$HOME/.local/bin:$PATH"')


def main(remove=False):
    try:
        if os.name == 'nt':
            if not getattr(sys, 'frozen', False) or not os.getenv('LOCALAPPDATA'):
                raise InstallError('请从 Windows 压缩包运行 install.cmd 或 uninstall.cmd。')
            setup(Path(sys.executable), Path(os.environ['LOCALAPPDATA']) / 'XMU-Submit' / 'bin',
                  remove, windows=True)
        else:
            if sys.version_info < (3, 9):
                raise InstallError('请使用 Python 3.9 或更高版本。')
            setup(Path(__file__).with_name('submit'), Path.home() / '.local' / 'bin', remove)
    except (InstallError, OSError, UnicodeError) as exc:
        print(str(exc) if isinstance(exc, InstallError) else '无法更新当前用户的安装，请检查文件权限并关闭正在运行的 submit。', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    if sys.argv[1:] not in ([], ['--uninstall']):
        sys.exit('用法  python3 install.py [--uninstall]')
    sys.exit(main(sys.argv[1:] == ['--uninstall']))
