"""Choose a language by ID, independently of the order of options on each page."""

import tempfile
import unittest
from pathlib import Path
from unittest.mock import Mock, patch

from test_submit import FORM, LIVE_FORM, VP_FORM, submit


class LanguageTest(unittest.TestCase):
    def test_default_and_explicit_cpp(self):
        with tempfile.TemporaryDirectory() as root:
            path = Path(root, 'a.cpp')
            path.write_bytes(b'// example')
            for option, expected in (([], 'cpp'), (['--lang', 'cpp'], 'cpp'), (['--lang', 'cpp23'], 'cpp23')):
                for prefix in (['13'], ['--contest', '18', 'A'], ['--vp', '17', 'A']):
                    with self.subTest(prefix=prefix, option=option):
                        _, args = submit.parse([*prefix, str(path), *option, '--dry-run'])
                        self.assertEqual(submit.source(args, None)[3], expected)

    def test_respect_each_form(self):
        original = '<option value="cpp">C++</option>'
        recent = '<option value="cpp23">GNU C++23</option>'
        client = Mock()
        for mode, form, target in [('practice', FORM, '/p/13'), ('contest', LIVE_FORM, '/team/submit/13'),
                                    ('vp', VP_FORM, '/team/virtual/17/submit/13')]:
            field = 'submit_problem[language]' if mode == 'contest' else 'language'
            for options in [original + recent, recent + original, original, original + recent.replace('value', 'disabled value')]:
                client.get.return_value = form.replace(original, options)
                for language in ('cpp', 'cpp23'):
                    with self.subTest(mode=mode, options=options, lang=language), \
                         patch.object(submit, 'contest_cards', return_value={'A': ('13', target)}), \
                         patch.object(submit, 'multipart', side_effect=lambda fields, *args: fields):
                        args = client, mode, '17', '13' if mode == 'practice' else 'A', language, None, 'a.cpp', b'// test'
                        if language == 'cpp23' and recent not in options:
                            with self.assertRaises(submit.Error):
                                submit.prepare(*args)
                        else:
                            self.assertEqual(submit.prepare(*args)[3][field], language)


if __name__ == '__main__':
    unittest.main()
