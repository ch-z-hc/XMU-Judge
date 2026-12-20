"""离线检查来源解析、测试点筛选、打包和拒绝路径。无需登录或连接数据库。"""
import io
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[1] / 'extension/resources/qoj'
sys.path.insert(0, str(ROOT))

import generator
import sources
import verify
import worker

EXAMPLE = json.loads((ROOT / 'example.json').read_text())
CODES = {role: role for role in verify.ROLES}


class Arithmetic:
    """可控的程序替身，仅用于验证流程，不执行上传内容。"""
    peak = 1

    def __init__(self, stack, role, source):
        self.role = role

    def __call__(self, text, *limits):
        if self.role == 'generator':
            mode, seed = text.split()
            return f"{int(seed) * 3} {['small','edge','random','max','attack'].index(mode)}\n"
        try:
            x, y = map(int, text.split())
        except ValueError:
            return 'INVALID'
        if self.role == 'validator':
            return 'OK'
        if x == 3 and y == 0:
            return ''
        return str(x+y+int(self.role == 'wrong' and y == 4))


class Tests(unittest.TestCase):
    def test_page(self):
        page = sources.Page('<title>QOJ</title>Time Limit: 1000 ms Memory Limit: 256 MB<h2>#12345. 加法</h2>'
                            '<div class="uoj-content"><div id="tab-statement"><p>测试两个整数的加法，输出一个整数。</p>'
                            '<script>ignored()</script><pre>2 3</pre><pre>5</pre></div><pre>无关信息</pre></div>')
        p = sources.validate(page.problem(12345), 12345)
        self.assertEqual(p['time'], 1)
        self.assertNotIn('ignored', p['statement'])
        self.assertNotIn('无关信息', p['statement'])
        self.assertEqual(p['samples'], EXAMPLE['samples'])
        with self.assertRaises(generator.Hold):
            page.problem(4)

    def test_contest(self):
        links = '<a href="/contest/8/problem/2">A</a><a href="/contest/8/problem/3">B</a>'
        self.assertEqual(sources.Page('Contest ended'+links+links).contest(8), [2, 3])
        with self.assertRaises(generator.Hold):
            sources.Page('In progress'+links).contest(8)

    def test_incomplete_statement(self):
        html = ('Time Limit: 1 s Memory Limit: 256 MB<h2>#2. 名称</h2>'
                '<div class="problem-statement"><p>{}</p><pre>3</pre><pre>6</pre></div>')
        for media in ['<img src="/graph.png">', '<svg></svg>', '<table></table>', '<iframe></iframe>']:
            with self.subTest(media=media), self.assertRaises(generator.Hold):
                sources.Page(html.format(media)).problem(2)

    def test_fit_preserves_maximum_and_counterexample(self):
        cases = [dict(input=str(i), output='0', seed=seed, hit=(i == 2))
                 for i, seed in enumerate(['small 1', 'small 2', 'small 3', 'max 1'])]
        def limited(problem, origin, rows):
            if len(rows) > 3:
                raise generator.Hold('超出限制')
            return b'zip'
        with patch.object(verify, 'build', limited):
            self.assertEqual(verify.fit(EXAMPLE, '示例', cases), b'zip')
        self.assertEqual([r['seed'] for r in cases], ['small 1', 'small 3', 'max 1'])
        with patch.object(verify, 'build', side_effect=generator.Hold), self.assertRaises(generator.Hold):
            verify.fit(EXAMPLE, '示例', cases)

    def test_source_checks(self):
        for bad in [{'id': 22}, {'time': 1000}, {'memory': 0}, {'samples': []},
                    {'statement': 'This is an interactive task.'}, {'title': '<script>'}]:
            with self.subTest(bad=bad), self.assertRaises(generator.Hold):
                sources.validate(EXAMPLE | bad, EXAMPLE['id'])
        with self.assertRaises(generator.Hold):
            sources.load('problem/1?a=2', None, None, None)
        with patch.object(generator, 'ask', return_value=(EXAMPLE | {'source': 'https://qoj.ac/problem/12345'}, {})):
            with self.assertRaises(generator.Hold):
                generator.indexed_problem(12345)
        with tempfile.TemporaryDirectory() as d, patch.object(sources, 'fetch', side_effect=AssertionError):
            value, _ = sources.load('problem/12345', json.dumps(EXAMPLE), Path(d), lambda *_: None)
            self.assertEqual(value['samples'], EXAMPLE['samples'])

    @patch.object(verify, 'Program', Arithmetic)
    def test_replay(self):
        with tempfile.TemporaryDirectory() as d:
            dest = Path(d) / 'package.zip'
            events = []
            result = verify.verify(EXAMPLE, '示例', CODES, lambda *args: events.append(args), dest)
            self.assertGreater(result['count'], 5)
            self.assertEqual(result['digest'], verify.verify(EXAMPLE, '示例', CODES, lambda *_: None, dest)['digest'])
            self.assertEqual(events[-1][0], '隔离试判')
            self.assertIn('小规模对拍', [e[0] for e in events])
            with ZipFile(io.BytesIO(dest.read_bytes())) as z:
                self.assertIsNone(z.testzip())
                self.assertEqual(len(z.namelist()), 3 + (1+result['count'])*2)
                for name in z.namelist():
                    if name.endswith('.in'):
                        x, y = map(int, z.read(name).split())
                        self.assertEqual(x+y, int(z.read(name[:-3]+'.ans')))
                self.assertFalse(any(name.endswith(('.py','.cpp')) for name in z.namelist()))

    def test_no_import_on_disagreement(self):
        for role in ['reference', 'brute', 'wrong', 'validator']:
            class Broken(Arithmetic):
                def __call__(self, text, *args):
                    if self.role == role:
                        if role == 'wrong':
                            return str(sum(map(int, text.split())))
                        return 'OK' if role == 'validator' else '-99'
                    return super().__call__(text, *args)
            with self.subTest(role=role), tempfile.TemporaryDirectory() as d, patch.object(verify, 'Program', Broken):
                dest = Path(d) / 'package.zip'
                with self.assertRaises(verify.Reject):
                    verify.verify(EXAMPLE, '示例', CODES, lambda *_: None, dest)
                self.assertFalse(dest.exists())

    def test_retry_limit(self):
        with tempfile.TemporaryDirectory() as d, patch.dict(worker.os.environ, {'XMU_QOJ_STORE': d}), \
                patch.object(worker, 'verify', side_effect=verify.Reject('对拍不符')), \
                patch.object(worker, 'programs', return_value=CODES) as make, patch.object(worker, 'emit'):
            with self.assertRaises(generator.Hold):
                worker.build(dict(userid=1, source='problem/12345', payload=json.dumps(EXAMPLE)), Path(d)/'out.zip')
            self.assertEqual(make.call_count, 3)


if __name__ == '__main__':
    unittest.main()
