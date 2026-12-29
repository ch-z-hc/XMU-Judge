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


if __name__ == '__main__':
    unittest.main()
