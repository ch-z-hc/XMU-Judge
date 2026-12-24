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
import install


class InstallTest(unittest.TestCase):
    def setUp(self):
        context = contextlib.ExitStack()
        self.addCleanup(context.close)
        context.enter_context(contextlib.redirect_stdout(io.StringIO()))
        root = Path(context.enter_context(tempfile.TemporaryDirectory()))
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
        install.setup(self.source, self.directory, remove, windows)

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
        self.setup(windows=False)
        self.setup(remove=True, windows=False)
        self.assertEqual(list(self.directory.iterdir()), [other])
        self.assertEqual(other.read_bytes(), b'other')


if __name__ == '__main__':
    unittest.main()
