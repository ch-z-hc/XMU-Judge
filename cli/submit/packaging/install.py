"""Install a downloaded XMUOJ submit for one user, or remove this copy."""

import ctypes
import hashlib
import os
import re
import sys
import tempfile
from pathlib import Path


PATH_MARKER = '# XMUOJ submit'
POSIX_PATH_LINE = f'export PATH="$HOME/.local/bin:$PATH" {PATH_MARKER}'
FISH_PATH_LINE = f'fish_add_path "$HOME/.local/bin" {PATH_MARKER}'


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


def unix_rc_targets(home, shell_name, platform_name):
    targets = []

    def add(path, line):
        if all(existing != path for existing, _ in targets):
            targets.append((path, line))

    if platform_name == 'darwin' or shell_name == 'zsh' or (home / '.zshrc').exists():
        add(home / '.zshrc', POSIX_PATH_LINE)
    if shell_name == 'bash' or (home / '.bashrc').exists():
        add(home / '.bashrc', POSIX_PATH_LINE)
    if platform_name == 'darwin' and (shell_name == 'bash' or (home / '.bash_profile').exists()):
        add(home / '.bash_profile', POSIX_PATH_LINE)
    if shell_name == 'fish' or (home / '.config' / 'fish' / 'config.fish').exists():
        add(home / '.config' / 'fish' / 'config.fish', FISH_PATH_LINE)
    if not targets:
        add(home / '.profile', POSIX_PATH_LINE)
    return targets


def has_unix_path(text, home, fish):
    # 只识别常用的 PATH 设置。注释、其他变量或 .local/binaries 不能代替实际路径。
    directories = {'$HOME/.local/bin', '${HOME}/.local/bin', '~/.local/bin', str(home / '.local' / 'bin')}
    for raw in text.split('\n'):
        command = raw.partition('#')[0].partition(';')[0].strip()
        if fish and re.match(r'^(?:fish_add_path|set\s+(?:-\S+\s+)*PATH)\s+', command):
            entries = command.split()
        elif not fish and re.match(r'^(?:export\s+)?PATH=', command):
            entries = command.partition('=')[2].split(':')
        else:
            continue
        if any(entry.strip('"').rstrip('/') in directories for entry in entries):
            return True
    return False


def writable_rc(rc):
    # 原子替换仅要求目录可写，仍要尊重用户对文件设置的只读权限。
    def writable(path):
        return (path.stat().st_mode & 0o222) != 0 and os.access(path, os.W_OK)

    if rc.is_symlink() or (rc.exists() and (not rc.is_file() or not writable(rc))):
        return False
    parent = next(path for path in rc.parents if path.exists() or path.is_symlink())
    return parent.is_dir() and writable(parent)


def update_unix_rc(home, remove=False):
    shell_name = Path(os.environ.get('SHELL', '')).name
    if remove:
        candidates = [
            home / '.zshrc',
            home / '.bashrc',
            home / '.bash_profile',
            home / '.profile',
            home / '.config' / 'fish' / 'config.fish',
        ]
        cleaned = []
        for rc in candidates:
            if not rc.is_file() or not writable_rc(rc):
                continue
            try:
                text = rc.read_bytes().decode('utf-8')
            except (OSError, UnicodeDecodeError):
                continue
            # Shell 只按 LF 分行。splitlines 会把换页符等注释内容也当成行首。
            lines = re.split(r'(?<=\n)', text)
            managed = FISH_PATH_LINE if rc.name == 'config.fish' else POSIX_PATH_LINE
            kept = [line for line in lines if line.removesuffix('\n').removesuffix('\r') != managed]
            if len(kept) != len(lines):
                mode = rc.stat().st_mode & 0o777
                replace_file(rc, ''.join(kept).encode('utf-8'), mode)
                cleaned.append(rc)
        return cleaned

    updated = []
    for rc, line in unix_rc_targets(home, shell_name, sys.platform):
        if not writable_rc(rc):
            continue
        try:
            existing = rc.read_bytes().decode('utf-8') if rc.exists() else ''
        except (OSError, UnicodeDecodeError):
            continue
        if has_unix_path(existing, home, rc.name == 'config.fish'):
            continue
        rc.parent.mkdir(parents=True, exist_ok=True)
        prefix = '' if (not existing or existing.endswith('\n')) else '\n'
        content = (existing + prefix + line + '\n').encode('utf-8')
        mode = (rc.stat().st_mode & 0o777) if rc.exists() else 0o644
        replace_file(rc, content, mode)
        updated.append(rc)
    return updated


def display_home(path, home):
    try:
        rel = path.relative_to(home)
        return '~/' + rel.as_posix()
    except ValueError:
        return str(path)


def setup(source, directory, remove=False, windows=False, home=None):
    home = home or Path.home()
    target = directory / ('submit.exe' if windows else 'submit')
    marker = directory / '.xmu-submit'
    if directory.is_symlink() or target.is_symlink() or marker.is_symlink():
        raise InstallError('安装位置包含符号链接，未更改。')
    if not remove and source.resolve() == target.resolve():
        raise InstallError('请从解压目录运行安装或卸载程序。')
    added = False
    if target.exists() or marker.exists():
        if not (target.is_file() and marker.is_file()):
            raise InstallError('安装位置已有其他文件，未更改。')
        record = re.fullmatch(rb'xmu-submit ([0-9a-f]{64})\r?\n([01])(?:\r?\n)?', marker.read_bytes())
        if not record or record[1] != digest(target).encode('ascii'):
            raise InstallError('安装内容已变更，未覆盖或删除。')
        added = record[2] == b'1'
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
        if not windows:
            update_unix_rc(home, remove=True)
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
        print('请重新打开终端，在代码目录执行 submit --help。')
        return
    in_path = any(same_directory(x, directory) for x in search.split(os.pathsep))
    updated = update_unix_rc(home, remove=False)
    if updated:
        names = '、'.join(display_home(rc, home) for rc in updated)
        print(f'已将 ~/.local/bin 加入 {names}。')
    if not in_path:
        shell_name = Path(os.environ.get('SHELL', '')).name
        if shell_name == 'zsh' and home / '.zshrc' in updated:
            reload_hint = 'source ~/.zshrc'
        elif shell_name == 'bash' and home / '.bashrc' in updated:
            reload_hint = 'source ~/.bashrc'
        elif shell_name == 'fish' and home / '.config' / 'fish' / 'config.fish' in updated:
            reload_hint = 'source ~/.config/fish/config.fish'
        else:
            command = (FISH_PATH_LINE if shell_name == 'fish' else POSIX_PATH_LINE).removesuffix(' ' + PATH_MARKER)
            print(f'当前窗口请执行 {command}，也可直接运行 ~/.local/bin/submit。')
            return
        print(f'新开终端即可直接使用，当前窗口请执行 {reload_hint}。')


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
            home = Path.home()
            setup(Path(__file__).with_name('submit'), home / '.local' / 'bin', remove, home=home)
    except (InstallError, OSError, UnicodeError) as exc:
        print(str(exc) if isinstance(exc, InstallError) else '无法更新当前用户的安装，请检查文件权限并关闭正在运行的 submit。', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    if sys.argv[1:] not in ([], ['--uninstall']):
        sys.exit('用法  python3 install.py [--uninstall]')
    sys.exit(main(sys.argv[1:] == ['--uninstall']))
