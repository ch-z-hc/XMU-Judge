"""Installation tests use temporary files and an in-memory user PATH."""

import contextlib
import io
import os
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'packaging'))
import build
import install


class InstallTest(unittest.TestCase):
    def setUp(self):
        context = contextlib.ExitStack()
        self.addCleanup(context.close)
        context.enter_context(contextlib.redirect_stdout(io.StringIO()))
        root = Path(context.enter_context(tempfile.TemporaryDirectory()))
        self.home = root / 'home'
        self.home.mkdir()
        self.directory = root / '机房 01' / 'bin'
        self.source = root / 'submit.exe'
        self.source.write_bytes(b'v1')
        self.path = str(root / 'other')
        self.original = self.path
        context.enter_context(patch.dict(os.environ, {'PATH': self.original}))
        context.enter_context(patch.object(install, 'windows_path', self.registry))

    def registry(self, path=None):
        if path is not None:
            self.path = path
        return self.path

    def setup(self, remove=False, windows=True):
        install.setup(self.source, self.directory, remove, windows, home=self.home)

    def test_update_uninstall(self):
        self.setup()
        self.source.write_bytes(b'v2')
        self.setup()
        self.assertEqual((self.directory / 'submit.exe').read_bytes(), b'v2')
        self.assertEqual(self.path.split(os.pathsep), [self.original, str(self.directory)])
        self.setup(remove=True)
        self.setup(remove=True)
        self.assertEqual(self.path, self.original)
        self.assertFalse(self.directory.exists())

    def test_preserve_existing_path(self):
        self.path = str(self.directory)
        self.setup()
        self.setup(remove=True)
        self.assertEqual(self.path, str(self.directory))

    def test_existing_command(self):
        other = Path(self.original)
        other.mkdir()
        (other / 'submit.cmd').write_bytes(b'personal')
        with self.assertRaises(install.InstallError):
            self.setup()
        self.assertFalse(self.directory.exists())
        self.assertEqual((other / 'submit.cmd').read_bytes(), b'personal')
        self.assertEqual(self.path, self.original)

    def test_preserve_modified_binary(self):
        self.setup()
        cmd = self.directory / 'submit.exe'
        cmd.write_bytes(b'other')
        for remove in (True, False):
            with self.assertRaises(install.InstallError):
                self.setup(remove=remove)
        self.assertEqual(cmd.read_bytes(), b'other')

    def test_owner_record_requires_two_lines(self):
        self.setup(windows=False)
        marker = self.directory / '.xmu-submit'
        original = marker.read_bytes()
        for separator in (b'\v', b'\f', b'\r'):
            damaged = original.replace(b'\n', separator, 1)
            marker.write_bytes(damaged)
            for remove in (True, False):
                with self.subTest(separator=separator, remove=remove), self.assertRaises(install.InstallError):
                    self.setup(remove=remove, windows=False)
                self.assertEqual(marker.read_bytes(), damaged)
                self.assertEqual((self.directory / 'submit').read_bytes(), b'v1')
        marker.write_bytes(original.replace(b'\n', b'\r\n'))
        self.setup(remove=True, windows=False)
        self.assertFalse(marker.exists())

    def test_registry_write_failure(self):
        with patch.object(install, 'windows_path', side_effect=[self.path, PermissionError()]):
            with self.assertRaises(PermissionError):
                self.setup()
        self.assertEqual(list(self.directory.iterdir()), [])

    def test_preserve_other_files_in_local_bin(self):
        self.directory.mkdir(parents=True)
        other = self.directory / 'print'
        other.write_bytes(b'other')
        rc = self.home / '.bashrc'
        rc.write_text('# keep\n', encoding='utf-8')
        self.setup(windows=False)
        self.assertIn(install.PATH_MARKER, rc.read_text(encoding='utf-8'))
        self.setup(remove=True, windows=False)
        self.assertEqual(rc.read_text(encoding='utf-8'), '# keep\n')
        self.assertEqual(list(self.directory.iterdir()), [other])
        self.assertEqual(other.read_bytes(), b'other')

    @unittest.skipIf(os.name == 'nt', 'Unix shell configuration')
    def test_preserve_user_shell_settings(self):
        rc = self.home / '.bashrc'
        original = b'# personal settings\r\nexport EDITOR=vi # XMUOJ submit\r\n'
        rc.write_bytes(original)
        rc.chmod(0o600)
        self.setup(windows=False)
        self.assertTrue(rc.read_bytes().startswith(original + b'export PATH='))
        self.setup(remove=True, windows=False)
        self.setup(remove=True, windows=False)
        self.assertEqual(rc.read_bytes(), original)
        self.assertEqual(rc.stat().st_mode & 0o777, 0o600)

    @unittest.skipIf(os.name == 'nt', 'Unix shell configuration')
    def test_shell_comment_separators(self):
        rc = self.home / '.bashrc'
        for separator in ('\v', '\f', '\u2028'):
            with self.subTest(separator=separator):
                original = ('# keep' + separator + install.POSIX_PATH_LINE + '\n').encode()
                rc.write_bytes(original)
                self.setup(windows=False)
                self.assertEqual(rc.read_bytes(), original + (install.POSIX_PATH_LINE + '\n').encode())
                self.setup(remove=True, windows=False)
                self.assertEqual(rc.read_bytes(), original)

    @unittest.skipIf(os.name == 'nt', 'Unix shell configuration')
    def test_shell_path_entries(self):
        bash = self.home / '.bashrc'
        zsh = self.home / '.zshrc'
        fish = self.home / '.config' / 'fish' / 'config.fish'
        fish.parent.mkdir(parents=True)
        original = {
            bash: '# $HOME/.local/bin\nexport PATH="$HOME/.local/binaries:$PATH"\n',
            zsh: 'export PATH="$PATH:${HOME}/.local/bin"\n',
            fish: '# fish_add_path "$HOME/.local/bin"\n',
        }
        for path, text in original.items():
            path.write_text(text, encoding='utf-8')
        self.setup(windows=False)
        self.setup(windows=False)
        self.assertEqual(bash.read_text(), original[bash] + install.POSIX_PATH_LINE + '\n')
        self.assertEqual(zsh.read_text(), original[zsh])
        self.assertEqual(fish.read_text(), original[fish] + install.FISH_PATH_LINE + '\n')
        self.setup(remove=True, windows=False)
        for path, text in original.items():
            self.assertEqual(path.read_text(), text)

    @unittest.skipIf(os.name == 'nt', 'Unix shell configuration')
    def test_read_only_and_uninstalled(self):
        rc = self.home / '.bashrc'
        rc.write_text('# keep\n', encoding='utf-8')
        rc.chmod(0o444)
        with patch.dict(os.environ, {'SHELL': '/bin/bash'}), contextlib.redirect_stdout(io.StringIO()) as output:
            self.setup(windows=False)
        self.assertEqual(rc.read_bytes(), b'# keep\n')
        self.assertNotIn('source ~/.bashrc', output.getvalue())
        self.assertIn('export PATH=', output.getvalue())
        rc.chmod(0o600)
        rc.write_text(install.POSIX_PATH_LINE + '\n', encoding='utf-8')
        rc.chmod(0o444)
        self.setup(remove=True, windows=False)
        self.assertEqual(rc.read_text(), install.POSIX_PATH_LINE + '\n')
        rc.chmod(0o600)
        self.setup(remove=True, windows=False)
        self.assertEqual(rc.read_text(), install.POSIX_PATH_LINE + '\n')

    @unittest.skipIf(os.name == 'nt', 'Unix shell configuration')
    def test_read_only_fish_directory(self):
        folder = self.home / '.config' / 'fish'
        folder.mkdir(parents=True)
        self.addCleanup(folder.chmod, 0o700)
        folder.chmod(0o555)
        with patch.dict(os.environ, {'SHELL': '/usr/bin/fish'}), contextlib.redirect_stdout(io.StringIO()) as output:
            self.setup(windows=False)
        self.assertFalse((folder / 'config.fish').exists())
        self.assertIn('fish_add_path', output.getvalue())
        self.setup(remove=True, windows=False)

    def test_reject_incomplete_and_mixed_releases(self):
        folder = self.directory
        build.build_unix_only(folder)
        with self.assertRaises(SystemExit):
            build.verify_release(folder)
        _, core, readme, version = build.read_core()
        build.windows_archive(folder, self.source, readme, version)
        for name, data in build.installer_files(folder, core, version).items():
            (folder / name).write_bytes(data)
        build.verify_release(folder)
        with self.assertRaises(SystemExit):
            build.build_unix_only(folder)
        build.verify_release(folder)
        for name in ('install.ps1', 'install.sh', 'SHA256SUMS.txt'):
            path = folder / name
            before = path.read_bytes()
            path.write_bytes(b'stale')
            with self.assertRaises(SystemExit):
                build.verify_release(folder)
            path.write_bytes(before)
        build.windows_archive(folder, self.source, readme, '1.0.0')
        with self.assertRaisesRegex(SystemExit, 'Windows'):
            build.verify_release(folder)

    def test_reject_stale_unix_installer_with_fresh_checksums(self):
        folder = self.directory
        folder.mkdir(parents=True)
        _, core, readme, version = build.read_core()
        build.windows_archive(folder, self.source, readme, version)
        (self.home / 'install.py').write_bytes(b'# previous release\n')
        with patch.object(build, 'HERE', self.home):
            build.unix_archive(folder, core, readme)
        for name, data in build.installer_files(folder, core, version).items():
            (folder / name).write_bytes(data)
        with self.assertRaisesRegex(SystemExit, r'install\.py'):
            build.verify_release(folder)


if __name__ == '__main__':
    unittest.main()
