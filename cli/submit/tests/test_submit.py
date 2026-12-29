"""Exercise the CLI over loopback. No requests or credentials leave this test process."""

import contextlib
import copy
import io
import json
import os
from pathlib import Path
import secrets
import subprocess
import sys
import tempfile
import threading
import time
import unittest
from email import message_from_bytes
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from unittest.mock import patch
from urllib.parse import parse_qs

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "src"))
import submit


class MemoryStore:
    def __init__(self):
        self.state = None

    def load(self):
        return copy.deepcopy(self.state)

    def save(self, state):
        self.state = copy.deepcopy(state)
        return True

    def clear(self):
        self.state = None


def card(vp):
    link = "/team/virtual/17/submit/13" if vp else "/team/submit/13?cid=18&amp;teamId=42"
    return f"""<div class="card"><h2><span class="badge problem-badge"><span>A</span></span>
        示例题</h2><a href="{link}">Submit</a></div>"""


HEADER = """<header class="xmu-navigation xmu-dj-header" data-current-contest="18">
    <a href="/team/submit?cid=18&amp;teamId=42">Submit</a></header>"""
FORM = """<form id="submit_code" method="post" action="/team/p/13/submit" data-limit="16">
    <input type="hidden" name="_token" value="practice-csrf">
    <select name="language"><option value="cpp">C++</option>
    <option value="java" data-require-entry="1">Java</option></select>
    <input type="text" name="entry_point" disabled><textarea name="code"></textarea>
    <input type="file" name="answer" disabled></form>"""
VP_FORM = """<form method="post" action="/team/virtual/17/submit/13">
    <input type="hidden" name="_token" value="vp-csrf">
    <select name="problem_id"><option value="13" selected>A. 示例题</option></select>
    <select name="language"><option value="cpp">C++</option></select>
    <input type="file" name="file" disabled></form>"""
LIVE_FORM = """<form method="post" action="/team/submit">
    <input type="hidden" name="submit_problem[_token]" value="live-csrf">
    <select name="submit_problem[problem]"><option value="13" selected>A - 示例题</option></select>
    <select name="submit_problem[language]"><option value="cpp">C++</option></select>
    <input type="file" name="submit_problem[code][]" multiple></form>"""
ROW = """<tr data-problem="13" id="s25"><td>time</td><td>A</td><td><a>cpp</a></td>
        <td><a><span>correct</span></a></td></tr>"""
CODE = "// 中文\r\nint main(){return 0;}\r\n".encode()


class Website(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def reply(self, html="", status=200, dest=None, cookie=None):
        self.send_response(status)
        if dest:
            self.send_header("Location", dest)
        if cookie:
            self.send_header("Set-Cookie", f"id={cookie}; HttpOnly; Path=/")
        self.end_headers()
        self.wfile.write(html.encode())

    def do_GET(self):
        s = self.server
        s.calls.append(("GET", self.path))
        if self.path in s.responses:
            return self.reply(*s.responses[self.path])
        if self.path == "/login":
            return self.reply("""<form method="post" action="/login"><input name="_csrf_token" value="abc">
                <input name="_username"><input name="_password" type="password"></form>""", cookie="anonymous")
        if self.headers.get("cookie") != "id=authorized" or not s.active:
            return self.reply("", 302, "/login")
        if self.path == "/logout":
            s.active = False
            return self.reply("", 302, "/public", "anonymous")
        if self.path == "/contests":
            return self.reply('<a href="/logout">退出</a>')
        if self.path == "/team/current-contest":
            if s.current_replies:
                return self.reply(*s.current_replies.pop(0))
            return self.reply(json.dumps({"mode": "contest", "cid": 18, "teamId": 42}))
        if self.path == "/p/13":
            return self.reply(FORM)
        if self.path == "/team/p/13/submission/23?status_only=1":
            return self.reply(json.dumps({"result": s.results.pop(0) if s.results else "correct"}))
        if self.path == "/team/virtual/17":
            return self.reply(card(True))
        if self.path == "/team/virtual/17/submit/13":
            return self.reply(VP_FORM)
        if self.path == "/team/virtual/17/records":
            return self.reply('<div class="alert alert-success">已提交（#24），正在评测。</div>')
        if self.path == "/team/virtual/17/submission/24":
            return self.reply('<span class="badge text-bg-danger">Wrong Answer</span>')
        if self.path == "/team/problems?cid=18":
            return self.reply(HEADER + card(False))
        if self.path == "/team/submit/13?cid=18&teamId=42":
            return self.reply(LIVE_FORM)
        if self.path == "/team?cid=18":
            if not s.uploads:
                return self.reply(HEADER + '<div class="alert alert-warning">No submissions</div>')
            return self.reply(HEADER + '<div class="alert alert-success">Submission done!</div><table>'
                              + ROW + (ROW.replace("s25", "s26") if s.ambiguous else "") + "</table>")
        return self.reply("", 404)

    def do_POST(self):
        s = self.server
        s.calls.append(("POST", self.path))
        body = self.rfile.read(int(self.headers["content-length"]))
        if self.path == "/login":
            expected = {"_username": ["student"], "_password": ["test-only"], "_csrf_token": ["abc"]}
            if parse_qs(body.decode()) == expected and self.headers.get("cookie") == "id=anonymous":
                s.active = True
                return self.reply("", 302, "/contests", "authorized")
            return self.reply("", 302, "/login")
        if self.headers.get("cookie") != "id=authorized" or not s.active:
            return self.reply("", 403)
        parts = message_from_bytes(b"Content-Type: " + self.headers["Content-Type"].encode() + b"\r\n\r\n" + body)
        fields = {p.get_param("name", header="Content-Disposition"): p.get_payload(decode=True)
                  for p in parts.get_payload()}
        s.uploads.append(fields)
        if self.path in s.responses:
            answer = s.responses[self.path]
            if answer is None:
                self.close_connection = True
                return
            return self.reply(*answer)
        if self.path == "/team/p/13/submit" and self.headers.get("X-Requested-With") == "XMLHttpRequest":
            return self.reply('{"url":"/team/p/13/submission/23"}')
        if self.path == "/team/virtual/17/submit/13":
            return self.reply("", 303, "/team/virtual/17/records")
        if self.path == "/team/submit":
            return self.reply("", 302, "/team")
        return self.reply("", 400)


class CliTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.server = ThreadingHTTPServer(("127.0.0.1", 0), Website)
        cls.thread = threading.Thread(target=cls.server.serve_forever, daemon=True)
        cls.thread.start()
        cls.temp = tempfile.TemporaryDirectory()
        cls.root = Path(cls.temp.name) / "本机 练习"
        cls.root.mkdir()
        for filename in ("a.cpp", "A.cpp", "b.cpp", "main.cpp", "13.cpp", "A.java", "aa.cpp", "bad.exe"):
            (cls.root / filename).write_bytes(CODE)

    @classmethod
    def tearDownClass(cls):
        cls.server.shutdown()
        cls.server.server_close()
        cls.thread.join()
        cls.temp.cleanup()

    def setUp(self):
        self.server.active = self.server.ambiguous = False
        self.server.calls = []
        self.server.results = []
        self.server.current_replies = []
        self.server.uploads = []
        self.server.responses = {}
        self.store = MemoryStore()
        self.ctx = contextlib.ExitStack()
        self.addCleanup(self.ctx.close)
        self.ctx.enter_context(patch.object(submit, "SITE", f"http://127.0.0.1:{self.server.server_port}"))
        self.ctx.enter_context(patch("urllib.request.getproxies", return_value={}))
        self.ctx.enter_context(patch("builtins.input", return_value="student"))
        self.prompt = self.ctx.enter_context(patch("getpass.getpass", return_value="test-only"))

    def cli(self, *args, code=0):
        out = io.StringIO()
        args = [str(self.root / a) if "." in a else a for a in args]
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(out):
            rc = submit.main(args, self.store)
        log = out.getvalue()
        self.assertEqual(rc, code, log)
        for private in ("test-only", "authorized", "csrf", "int main"):
            self.assertNotIn(private, log)
        return log

    def test_implicit_login_upload_poll_status_logout(self):
        self.server.results = [None, "correct"]
        with patch("time.sleep"):
            log = self.cli("13", "a.cpp")
        self.assertIn("Accepted", log)
        self.assertIn(f"#23  {submit.SITE}/submission/23", log.splitlines())
        self.assertEqual(self.server.calls.count(("GET", "/team/p/13/submission/23?status_only=1")), 2)
        self.assertEqual(self.server.uploads, [{"answer": CODE, "language": b"cpp", "_token": b"practice-csrf",
                                                 "entry_point": b""}])
        self.assertNotIn("test-only", json.dumps(self.store.state))
        self.assertIn(f"#23  {submit.SITE}/submission/23", self.cli("status").splitlines())
        self.prompt.assert_called_once()
        self.cli("logout")
        self.assertFalse(self.server.active)
        self.assertIsNone(self.store.state)

    def test_practice_response_with_detail_url(self):
        reply = {"url": "/team/p/13/submission/23", "detailUrl": "/submission/23"}
        self.server.responses["/team/p/13/submit"] = (json.dumps(reply),)
        self.assertIn(f"#23  {submit.SITE}/submission/23", self.cli("--no-wait", "13.cpp").splitlines())
        self.assertEqual(len(self.server.uploads), 1)
        self.assertNotIn(("GET", "/team/p/13/submission/23?status_only=1"), self.server.calls)

    def test_login_failure(self):
        self.prompt.return_value = "incorrect"
        self.cli("login", "student", code=1)
        self.assertIsNone(self.store.state)

    def test_idle_expiry(self):
        self.cli("login")
        self.store.state["seen"] = time.time() - submit.IDLE - 1
        self.cli("status", code=1)
        self.assertIsNone(self.store.state)

    def test_server_expiry(self):
        self.cli("login")
        self.server.active = False
        self.cli("13.cpp", code=1)
        self.assertIsNone(self.store.state)
        self.assertFalse(self.server.uploads)

    def test_offline_checks_and_inference(self):
        self.assertIn("题库  13", self.cli("--dry-run", "13.cpp"))
        self.assertIn("当前场次  A", self.cli("--dry-run", "a.cpp"))
        self.assertIn("当前场次  A", self.cli("--dry-run", "A.cpp"))
        self.assertIn("VP #17  A", self.cli("--vp", "17", "--dry-run", "a.cpp"))
        for args in [("aa.cpp",), ("--practice", "a.cpp"), ("--vp", "17", "aa.cpp"), ("--contest", "18", "13.cpp"),
                     ("01", "a.cpp"), ("13", "bad.exe"), ("13", "absent.cpp")]:
            self.cli(*args, code=1)
        self.assertFalse(self.server.calls)
        self.prompt.assert_not_called()

    def test_binding_vp_overrides_and_unbind(self):
        self.cli("bind", "vp", "17")
        self.assertIn("手动绑定不符", self.cli("a.cpp", code=1))
        self.assertFalse(self.server.uploads)
        self.server.responses["/team/current-contest"] = (json.dumps({"mode": "vp", "cid": 17, "teamId": 42}),)
        log = self.cli("a.cpp")
        self.assertIn("Wrong Answer", log)
        self.assertIn(f"#24  {submit.SITE}/submission/24", log.splitlines())
        self.assertIn(("GET", "/team/virtual/17/submission/24"), self.server.calls)
        self.assertEqual(self.server.calls.count(("GET", "/team/current-contest")), 3)
        self.assertEqual(self.server.uploads[0]["file"], CODE)
        self.assertEqual(self.server.uploads[0]["problem_id"], b"13")
        self.cli("13.cpp", code=1)
        self.cli("--practice", "--no-wait", "13.cpp")
        self.assertEqual(self.store.state["manual_binding"], ["vp", "17"])
        self.cli("unbind")
        self.assertNotIn("manual_binding", self.store.state)
        self.assertIn("题库  13", self.cli("--dry-run", "13.cpp"))
        self.assertIn("当前场次  A", self.cli("--dry-run", "a.cpp"))

    def test_live_contest(self):
        log = self.cli("--contest", "18", "A", "a.cpp")
        self.assertIn("Accepted", log)
        self.assertIn(f"#25  {submit.SITE}/submission/25", log.splitlines())
        self.assertIn(("GET", "/team?cid=18"), self.server.calls)
        self.assertEqual(self.server.uploads, [{"submit_problem[code][]": CODE,
                                                "submit_problem[_token]": b"live-csrf",
                                                "submit_problem[language]": b"cpp",
                                                "submit_problem[entry_point]": b"",
                                                "submit_problem[problem]": b"13"}])

    def test_short_flags_and_auto_current_contest(self):
        self.assertIn("Accepted", self.cli("--practice", "-p", "13", "a.cpp", "-l", "cpp"))
        self.server.uploads.clear()
        self.assertIn("Accepted", self.cli("-p", "A", "a.cpp"))
        self.assertIn(("GET", "/team/current-contest"), self.server.calls)
        self.server.responses["/team/current-contest"] = (json.dumps({"mode": "vp", "cid": 17, "teamId": 42}),)
        self.assertIn("Wrong Answer", self.cli("-p", "A", "a.cpp"))
        for status, payload, needle in [
            (404, {"error": "no_contest"}, "没有正在进行"),
            (403, {"error": "switch_account"}, "另一个"),
            (409, {"error": "conflict"}, "多个同时进行"),
        ]:
            self.server.responses["/team/current-contest"] = (json.dumps(payload), status)
            self.server.uploads.clear()
            message = self.cli("-p", "A", "a.cpp", code=1)
            self.assertIn(needle, message)
            self.assertFalse(self.server.uploads)
            if status == 409:
                self.assertNotIn("--contest", message)
                self.assertNotIn("--vp", message)

    def test_reject_ambiguous_or_empty_problem_before_login(self):
        for args in [("-p", "A", "B"), ("B", "--problem=A"), ("-p", "B", "-p", "A"),
                     ("-pB", "--problem", "13"), ("--problem=B", "--problem=B"),
                     ("-p", ""), ("--problem=",), ("--problem", " "), ("",)]:
            with self.subTest(args=args):
                self.assertIn("题号", self.cli(*args, "a.cpp", code=1))
        self.assertFalse(self.server.calls)
        self.prompt.assert_not_called()

    def test_legacy_binding_does_not_override_current_contest_or_vp(self):
        self.cli("login")
        self.store.state["binding"] = ["contest", "9"]
        self.server.responses["/team/problems?cid=18"] = (HEADER + card(False).replace(">A<", ">B<"),)
        self.server.responses["/team/submit/13?cid=18&teamId=42"] = (LIVE_FORM.replace("A - ", "B - "),)
        self.assertIn("Accepted", self.cli("-p", "B", "main.cpp"))
        self.assertNotIn("binding", self.store.state)
        self.assertNotIn(("GET", "/team/problems?cid=9"), self.server.calls)
        self.assertEqual(self.server.uploads[-1]["submit_problem[problem]"], b"13")
        self.store.state["binding"] = ["contest", "18"]
        self.server.responses["/team/current-contest"] = (json.dumps({"mode": "vp", "cid": 17, "teamId": 42}),)
        self.server.responses["/team/virtual/17"] = (card(True).replace(">A<", ">B<"),)
        with patch(__name__ + ".VP_FORM", VP_FORM.replace("A. ", "B. ")):
            self.assertIn("Wrong Answer", self.cli("b.cpp"))
        self.assertNotIn("binding", self.store.state)
        self.assertEqual(self.server.calls.count(("GET", "/team/current-contest")), 4)
        self.prompt.assert_called_once()
        self.assertEqual(self.server.uploads[-1]["problem_id"], b"13")
        log = self.cli("--dry-run", "--practice", "-p", "13", "main.cpp", "-l", "cpp23")
        self.assertIn("题库  13  main.cpp  cpp23", log)

    def test_legacy_binding_no_contest_and_explicit_targets(self):
        self.cli("login")
        self.store.state["binding"] = ["contest", "18"]
        self.server.responses["/team/current-contest"] = (json.dumps({"error": "no_contest"}), 404)
        self.assertIn("没有正在进行", self.cli("b.cpp", code=1))
        self.assertFalse(self.server.uploads)
        self.assertNotIn(("GET", "/team/problems?cid=18"), self.server.calls)
        for args in [("13.cpp",), ("--practice", "-p", "13", "main.cpp"),
                     ("--vp", "17", "a.cpp"), ("--contest", "18", "a.cpp")]:
            with self.subTest(args=args):
                self.store.state["binding"] = ["vp", "9"]
                self.server.uploads.clear()
                self.cli(*args)
                self.assertEqual(len(self.server.uploads), 1)
                self.assertNotIn("binding", self.store.state)
        self.assertEqual(self.server.calls.count(("GET", "/team/current-contest")), 1)
        self.prompt.assert_called_once()

    def test_current_contest_or_identity_changed_before_upload(self):
        live = {"mode": "contest", "cid": 18, "teamId": 42}
        vp = {"mode": "vp", "cid": 17, "teamId": 42}
        for start, end, status in [(live, dict(live, cid=19), 200), (live, vp, 200), (vp, live, 200),
                                   (live, dict(live, teamId=43), 200), (vp, {"error": "conflict"}, 409),
                                   (live, {"error": "no_contest"}, 404), (live, {"error": "switch_account"}, 403)]:
            with self.subTest(start=start, end=end):
                self.server.current_replies = [(json.dumps(start),), (json.dumps(end), status)]
                self.cli("a.cpp", code=1)
                self.assertFalse(self.server.current_replies)
                self.assertFalse(self.server.uploads)
        self.server.current_replies = [(json.dumps(dict(live, teamId=43)),)]
        self.assertIn("参赛身份不符", self.cli("a.cpp", code=1))
        self.assertFalse(self.server.uploads)

    def test_bare_filename_auto_contest_vp_and_practice(self):
        # Bare numeric filename still targets practice without querying current-contest.
        self.assertIn("Accepted", self.cli("13.cpp"))
        self.assertNotIn(("GET", "/team/current-contest"), self.server.calls)
        self.assertEqual(self.server.uploads[-1]["answer"], CODE)

        # Bare letter filename auto-resolves to the running live official contest.
        self.server.uploads.clear()
        log_live = self.cli("a.cpp")
        self.assertIn("已识别 正式赛 #18", log_live)
        self.assertIn("Accepted", log_live)
        self.assertIn(("GET", "/team/current-contest"), self.server.calls)
        self.assertEqual(self.server.uploads[-1]["submit_problem[code][]"], CODE)
        self.assertEqual(self.server.uploads[-1]["submit_problem[problem]"], b"13")

        # Bare uppercase letter filename auto-resolves to the running virtual participation (VP).
        self.server.uploads.clear()
        self.server.responses["/team/current-contest"] = (json.dumps({"mode": "vp", "cid": 17, "teamId": 42}),)
        log_vp = self.cli("A.cpp")
        self.assertIn("已识别 VP #17", log_vp)
        self.assertIn("Wrong Answer", log_vp)
        self.assertEqual(self.server.uploads[-1]["file"], CODE)
        self.assertEqual(self.server.uploads[-1]["problem_id"], b"13")

        # Bare letter filename reports a clear message when no official contest or VP is running.
        self.server.responses["/team/current-contest"] = (json.dumps({"error": "no_contest"}), 404)
        self.assertIn("没有正在进行", self.cli("a.cpp", code=1))

    def test_dont_infer_ambiguous_contest_id(self):
        self.server.ambiguous = True
        self.assertIn("避免重复提交", self.cli("--contest", "18", "A", "a.cpp", code=1))
        self.assertNotIn("last", self.store.state)
        self.assertEqual(len(self.server.uploads), 1)

    def test_vp_not_started_or_archived(self):
        self.server.responses = {"/team/virtual/17": ("", 302, "/team/virtual/17/setup"),
                                 "/team/problems?cid=17": ("", 302, "/practice/17")}
        self.cli("bind", "vp", "17", code=1)
        self.cli("bind", "contest", "17", code=1)
        self.assertFalse(self.server.uploads)
        self.assertNotIn(("GET", "/team/virtual/17/setup"), self.server.calls)

    def test_form_mismatch_never_uploads(self):
        for wrong in [VP_FORM.replace("selected", ""), VP_FORM.replace("A. ", "B. "),
                      VP_FORM.replace("13/submit", "14/submit").replace("/submit/13", "/submit/14"),
                      VP_FORM.replace("vp-csrf", "")]:
            self.server.responses["/team/virtual/17/submit/13"] = (wrong,)
            self.cli("--vp", "17", "a.cpp", code=1)
        self.server.responses["/team/virtual/17"] = (card(True) * 2,)
        self.cli("--vp", "17", "a.cpp", code=1)
        self.server.responses["/team/problems?cid=18"] = (HEADER.replace('"18"', '"19"') + card(False),)
        self.cli("--contest", "18", "a.cpp", code=1)
        self.assertFalse(self.server.uploads)

    def test_language_and_java_entry(self):
        self.cli("--lang", "py3", "13.cpp", code=1)
        self.assertFalse(self.server.uploads)
        self.cli("13", "A.java", "--no-wait")
        self.assertEqual(self.server.uploads[0]["entry_point"], b"A")
        self.cli("--practice", "--problem=13", "A.java", "-e", "Main", "--no-wait")
        self.assertEqual(self.server.uploads[-1]["entry_point"], b"Main")
        self.assertNotIn(("GET", "/team/p/13/submission/23?status_only=1"), self.server.calls)

    def test_unsafe_redirects_never_followed(self):
        for location in ("//example.invalid", "https://xmuxcpc.cn.invalid", "/\\example.invalid", "/\r\nx"):
            with self.assertRaises(submit.Error):
                submit.local(location)

    def test_no_retry_after_unconfirmed_upload(self):
        for i, reply in enumerate([None, ("", 307, "/retry"), ("", 302, "https://example.invalid"),
                                  ("", 503), ('{"url":"/team/p/14/submission/23"}',),
                                  ('{"url":"/team/p/14/submission/23","detailUrl":"/submission/23"}',)], start=1):
            self.server.responses["/team/p/13/submit"] = reply
            self.assertIn("避免重复提交", self.cli("13.cpp", code=1))
            self.assertEqual(len(self.server.uploads), i)
        self.assertNotIn(("POST", "/retry"), self.server.calls)

    def test_no_persistent_storage(self):
        self.store.save = lambda state: False
        self.cli("13.cpp")
        self.assertIsNone(self.store.state)
        self.assertFalse(self.server.active)


class StorageTest(unittest.TestCase):
    def test_separate_commands(self):
        # Simulate login, submission and logout run as separate OS processes.
        label = "test-" + secrets.token_hex(12)
        setup = ("import sys;sys.path.insert(0, sys.argv[1]);import submit;"
                 f"submit.SESSION_KEY=b'{label}';s=submit.Store();")
        with tempfile.TemporaryDirectory() as root:
            def invoke(code):
                cmd = [sys.executable, "-B", "-c", setup + code, str(Path(submit.__file__).parent)]
                return subprocess.check_output(cmd, env=dict(os.environ, LOCALAPPDATA=root)).strip()
            if invoke("print(s.save({'fixture': 1234}))") != b"True":
                self.skipTest("No writable session store")
            try:
                self.assertEqual(invoke("print(s.load()=={'fixture':1234})"), b"True")
            finally:
                invoke("s.clear()")
            self.assertEqual(invoke("print(s.load())"), b"None")

    @unittest.skipUnless(os.name == "nt", "Windows DPAPI")
    def test_dpapi(self):
        with tempfile.TemporaryDirectory() as folder, patch.dict(os.environ, {"LOCALAPPDATA": folder}):
            store = submit.Store()
            data = {"cookies": ["fixture-session"], "seen": 123}
            self.assertTrue(store.save(data))
            self.assertNotIn(b"fixture-session", store.path.read_bytes())
            self.assertEqual(store.load(), data)
            store.clear()
            self.assertFalse(store.path.exists())

    @unittest.skipUnless(sys.platform == "linux", "Linux session keyring")
    def test_session_keyring(self):
        with patch.object(submit, "SESSION_KEY", ("submit-qa-" + secrets.token_hex(16)).encode()):
            store = submit.Store()
            data = {"cookies": ["fixture-session"], "seen": 123}
            if not store.save(data):
                self.skipTest("No writable session keyring")
            try:
                self.assertEqual(store.load(), data)
            finally:
                store.clear()
            self.assertIsNone(store.load())

    def test_macos_keychain_storage(self):
        vault = {}

        def fake_run(args, input=None, stdout=None, stderr=None, check=False):
            self.assertEqual(args[0], "/usr/bin/security")
            if args[1] == "-i":
                text = input.decode("ascii")
                self.assertNotIn("fixture-session", " ".join(args))
                parts = text.strip().split()
                s = parts[parts.index("-s") + 1].strip('"')
                a = parts[parts.index("-a") + 1].strip('"')
                w = parts[parts.index("-w") + 1].strip('"')
                vault[(s, a)] = w.encode("ascii")
                return subprocess.CompletedProcess(args, 0, b"", b"")
            s = args[args.index("-s") + 1]
            a = args[args.index("-a") + 1]
            if args[1] == "find-generic-password":
                if (s, a) not in vault:
                    return subprocess.CompletedProcess(args, 44, b"", b"not found")
                return subprocess.CompletedProcess(args, 0, vault[(s, a)] + b"\n", b"")
            if args[1] == "delete-generic-password":
                if (s, a) not in vault:
                    return subprocess.CompletedProcess(args, 44, b"", b"not found")
                del vault[(s, a)]
                return subprocess.CompletedProcess(args, 0, b"", b"")
            raise AssertionError(f"unexpected security args: {args}")

        with patch.object(sys, "platform", "darwin"), patch.object(os, "name", "posix"), \
                patch.dict(os.environ, {"USER": "fixture"}), \
                patch.object(submit.subprocess, "run", side_effect=fake_run):
            store = submit.Store()
            data = {"cookies": ["fixture-session"], "seen": 123}
            self.assertIsNone(store.load())
            self.assertTrue(store.save(data))
            self.assertEqual(store.load(), data)
            store.clear()
            self.assertIsNone(store.load())
            # Clearing an already-empty keychain succeeds silently.
            store.clear()


class UnixInstallerTest(unittest.TestCase):
    @unittest.skipIf(os.name == "nt", "Unix shell installer")
    def test_unix_one_line_install_and_uninstall(self):
        packaging = Path(submit.__file__).resolve().parents[1] / "packaging"
        sys.path.insert(0, str(packaging))
        import build

        with tempfile.TemporaryDirectory() as tmp:
            tmp_path = Path(tmp)
            dist = tmp_path / "dist"
            home = tmp_path / r"机房 01\用户"
            home.mkdir()
            (home / ".zshrc").write_bytes(b"# user zshrc\r\n")
            (home / ".zshrc").chmod(0o600)
            bash_config = b"# XMUOJ submit notes\nexport EDITOR=vi # XMUOJ submit\n# $HOME/.local/bin\n"
            (home / ".bashrc").write_bytes(bash_config)
            fish = home / ".config" / "fish" / "config.fish"
            fish.parent.mkdir(parents=True)
            fish.touch()
            (home / ".profile").symlink_to(home / ".zshrc")
            build.build_unix_only(dist)

            tar_bytes = (dist / "xmu-submit-unix.tar.gz").read_bytes()

            class ArchiveHandler(BaseHTTPRequestHandler):
                def log_message(self, *args):
                    pass

                def do_GET(self):
                    if self.path == "/xmu-submit-unix.tar.gz":
                        self.send_response(200)
                        self.send_header("Content-Length", str(len(tar_bytes)))
                        self.end_headers()
                        self.wfile.write(tar_bytes)
                    else:
                        self.send_response(404)
                        self.end_headers()

            httpd = ThreadingHTTPServer(("127.0.0.1", 0), ArchiveHandler)
            thread = threading.Thread(target=httpd.serve_forever, daemon=True)
            thread.start()
            try:
                env = dict(os.environ)
                env["HOME"] = str(home)
                env["SHELL"] = "/bin/zsh"
                env["PATH"] = "/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
                env["XMU_SUBMIT_URL"] = f"http://127.0.0.1:{httpd.server_port}/xmu-submit-unix.tar.gz"
                script = str(dist / "install.sh")

                proc = subprocess.run(["/bin/sh", script], env=env, capture_output=True, text=True)
                self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
                self.assertIn("XMUOJ submit " + submit.VERSION, proc.stdout)
                installed = home / ".local" / "bin" / "submit"
                self.assertTrue(installed.is_file())
                zshrc = (home / ".zshrc").read_text(encoding="utf-8")
                bashrc = (home / ".bashrc").read_text(encoding="utf-8")
                self.assertIn("# XMUOJ submit", zshrc)
                self.assertIn('export PATH="$HOME/.local/bin:$PATH" # XMUOJ submit', bashrc)
                self.assertIn("fish_add_path", fish.read_text(encoding="utf-8"))
                resolved = subprocess.check_output(
                    ["/bin/sh", "-c", '. "$HOME/.bashrc" && command -v submit'], env=env, text=True)
                self.assertEqual(resolved.strip(), str(installed))

                # Re-running is idempotent and does not duplicate rc lines.
                proc2 = subprocess.run(["/bin/sh", script], env=env, capture_output=True, text=True)
                self.assertEqual(proc2.returncode, 0, proc2.stdout + proc2.stderr)
                self.assertEqual((home / ".zshrc").read_text(encoding="utf-8").count("# XMUOJ submit"), 1)

                # Running the installed binary directly reports the expected version.
                ver = subprocess.check_output([str(installed), "--version"], text=True).strip()
                self.assertEqual(ver, "XMUOJ submit " + submit.VERSION)

                marker = installed.with_name(".xmu-submit")
                original = marker.read_bytes()
                for bad in (original + b"personal\n", original.splitlines()[0] + b"\ninvalid\n"):
                    marker.write_bytes(bad)
                    refused = subprocess.run(["/bin/sh", script, "--uninstall"], env=env, capture_output=True)
                    self.assertNotEqual(refused.returncode, 0)
                    self.assertTrue(installed.is_file())
                    self.assertEqual(marker.read_bytes(), bad)
                marker.write_bytes(original)

                # Uninstall cleans binary, marker, and rc lines while preserving user config.
                with (home / ".bashrc").open("ab") as config:
                    config.write(b"export LANG=C")
                protected = home / ".bash_profile"
                protected.write_text(bashrc, encoding="utf-8")
                protected.chmod(0o444)
                proc3 = subprocess.run(["/bin/sh", script, "--uninstall"], env=env, capture_output=True, text=True)
                self.assertEqual(proc3.returncode, 0, proc3.stdout + proc3.stderr)
                self.assertFalse(installed.exists())
                self.assertFalse((home / ".local" / "bin" / ".xmu-submit").exists())
                self.assertEqual((home / ".zshrc").read_bytes(), b"# user zshrc\r\n")
                self.assertEqual((home / ".zshrc").stat().st_mode & 0o777, 0o600)
                self.assertEqual((home / ".bashrc").read_bytes(), bash_config + b"export LANG=C")
                self.assertEqual(protected.read_text(encoding="utf-8"), bashrc)
                self.assertEqual(protected.stat().st_mode & 0o777, 0o444)
                self.assertEqual(fish.read_bytes(), b"")
                self.assertTrue((home / ".profile").is_symlink())
                (home / ".bashrc").write_text(bashrc, encoding="utf-8")
                retry = subprocess.run(["/bin/sh", script, "--uninstall"], env=env, capture_output=True)
                self.assertEqual(retry.returncode, 0)
                self.assertEqual((home / ".bashrc").read_text(encoding="utf-8"), bashrc)
            finally:
                httpd.shutdown()
                httpd.server_close()
                thread.join()


if __name__ == "__main__":
    unittest.main()
