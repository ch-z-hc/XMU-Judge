#!/usr/bin/env python3
"""XMUOJ 机房提交工具。只通过本站普通登录、提交与结果页面操作。"""

import argparse
import base64
import ctypes
import getpass
import http.cookiejar
import http.client
import json
import os
import re
import secrets
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import warnings
from html.parser import HTMLParser
from pathlib import Path

SITE = "https://xmuxcpc.cn"
VERSION = "1.1.3"
SESSION_KEY = b"xmuoj-submit-v1"
IDLE = 30 * 60
LIFETIME = 6 * 3600
MAX_SOURCE = 8 * 1024 * 1024
MAX_PAGE = 16 * 1024 * 1024
LANGUAGES = {"cpp": "cpp", "cc": "cpp", "cxx": "cpp", "c++": "cpp", "c": "c",
             "py": "py3", "python": "py3", "python3": "py3", "java": "java",
             "kt": "kt", "kotlin": "kt"}
RESULTS = {"correct": "Accepted", "wrong-answer": "Wrong Answer",
           "timelimit": "Time Limit Exceeded", "compiler-error": "Compile Error",
           "run-error": "Runtime Error", "memory-limit": "Memory Limit Exceeded",
           "output-limit": "Output Limit Exceeded", "no-output": "No Output",
           "too-late": "Too Late", "judge-error": "Judge Error"}
PENDING = {"", "pending", "submitted", "judging", "queued", "waiting"}
MODES = {"practice": "题库", "contest": "正式赛", "vp": "VP", "auto": "当前场次"}
ID = r"[1-9][0-9]{0,8}"
UNCERTAIN = "未能确认服务器是否收到提交。请先在网页查看提交记录，避免重复提交。"


class Error(Exception):
    """Safe user-facing error. Never include raw HTTP responses or cookie data."""


class Expired(Error):
    def __init__(self):
        super().__init__("登录已过期，请执行 submit login 后再试。")


def dpapi(data, decrypt=False):
    """Bind Windows DPAPI ciphertext to the current interactive logon as well as the user."""
    from ctypes import wintypes

    class Blob(ctypes.Structure):
        _fields_ = [("size", wintypes.DWORD), ("data", ctypes.c_void_p)]

    kernel = ctypes.WinDLL("kernel32", use_last_error=True)
    advapi = ctypes.WinDLL("advapi32", use_last_error=True)
    crypt = ctypes.WinDLL("crypt32", use_last_error=True)
    token = wintypes.HANDLE()
    if not advapi.OpenProcessToken(wintypes.HANDLE(-1), 8, ctypes.byref(token)):
        raise ctypes.WinError()
    try:
        stats, size = ctypes.create_string_buffer(128), wintypes.DWORD()
        if not advapi.GetTokenInformation(token, 10, stats, len(stats), ctypes.byref(size)):
            raise ctypes.WinError()
        # TOKEN_STATISTICS.AuthenticationId follows the 8-byte TokenId.
        key = ctypes.create_string_buffer(b"XMU-Submit-v1" + stats.raw[8:16])
    finally:
        kernel.CloseHandle(token)
    entropy = Blob(len(key), ctypes.addressof(key))
    src = ctypes.create_string_buffer(data)
    raw, out = Blob(len(data), ctypes.addressof(src)), Blob()
    transform = crypt.CryptUnprotectData if decrypt else crypt.CryptProtectData
    if not transform(ctypes.byref(raw), None, ctypes.byref(entropy), None, None, 1, ctypes.byref(out)):
        raise ctypes.WinError()
    try:
        return ctypes.string_at(out.data, out.size)
    finally:
        kernel.LocalFree(ctypes.c_void_p(out.data))


def keyring(action, data=b""):
    """Linux keyutils. No plaintext file fallback if the session keyring is unavailable."""
    lib = ctypes.CDLL("libkeyutils.so.1", use_errno=True)
    # Resolve the inherited ring before adding a key. Writing to -3 directly
    # can create a private ring that vanishes when the CLI process exits.
    ring = lib.keyctl_get_keyring_ID(-3, 0)  # KEY_SPEC_SESSION_KEYRING
    if ring < 0:
        raise OSError()
    kind, label = b"user", SESSION_KEY
    if ring == lib.keyctl_get_keyring_ID(-5, 0):  # Shared user-session ring.
        label += b"-" + str(os.getsid(0)).encode()
    if action == "save":
        key = lib.add_key(kind, label, data, ctypes.c_size_t(len(data)), ring)
        if key < 0:
            raise OSError()
        if lib.keyctl_set_timeout(key, IDLE) < 0:
            lib.keyctl_unlink(key, ring)
            raise OSError()
        return
    key = lib.keyctl_search(ring, kind, label, 0)
    if key < 0:
        if ctypes.get_errno() == 126:  # ENOKEY
            return None
        raise OSError()
    if action == "clear":
        if lib.keyctl_unlink(key, ring) < 0:
            raise OSError()
        return
    buf = ctypes.create_string_buffer(32768)
    n = lib.keyctl_read(key, buf, ctypes.c_size_t(len(buf)))
    if not 0 < n <= len(buf):
        raise OSError()
    return buf.raw[:n]


def keychain(action, data=b""):
    """macOS Keychain via /usr/bin/security. Secrets pass through stdin, never argv."""
    service = SESSION_KEY.decode("ascii")
    account = os.environ.get("USER") or str(os.getuid())
    if not re.fullmatch(r"[A-Za-z0-9._@-]+", account):
        account = str(os.getuid())
    if action == "save":
        encoded = base64.b64encode(data).decode("ascii")
        cmd = f'add-generic-password -U -s "{service}" -a "{account}" -w "{encoded}"\n'
        proc = subprocess.run(["/usr/bin/security", "-i"], input=cmd.encode("ascii"),
                              stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False)
        if proc.returncode != 0 or proc.stderr.strip():
            raise OSError()
        return
    if action == "clear":
        proc = subprocess.run(["/usr/bin/security", "delete-generic-password", "-s", service, "-a", account],
                              stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False)
        if proc.returncode not in (0, 44):  # 44 = errSecItemNotFound
            raise OSError()
        return
    proc = subprocess.run(["/usr/bin/security", "find-generic-password", "-s", service, "-a", account, "-w"],
                          stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False)
    if proc.returncode == 44:
        return None
    if proc.returncode != 0:
        raise OSError()
    raw = proc.stdout.strip()
    return base64.b64decode(raw, validate=True) if raw else None


class Store:
    def __init__(self):
        self.path = None
        if os.name == "nt" and os.getenv("LOCALAPPDATA"):
            self.path = Path(os.environ["LOCALAPPDATA"]) / "XMU-Submit" / "session.dat"

    def load(self):
        try:
            if self.path:
                raw = dpapi(self.path.read_bytes(), True)
            elif sys.platform == "darwin":
                raw = keychain("load")
            else:
                raw = keyring("load")
            return json.loads(raw) if raw else None
        except (ValueError, OSError):
            return None

    def save(self, state):
        raw = json.dumps(state, separators=(",", ":")).encode()
        try:
            if self.path:
                encrypted = dpapi(raw)
                self.path.parent.mkdir(parents=True, exist_ok=True)
                with tempfile.NamedTemporaryFile(dir=self.path.parent, delete=False) as f:
                    tmp = Path(f.name)
                    f.write(encrypted)
                try:
                    os.replace(tmp, self.path)
                finally:
                    tmp.unlink(missing_ok=True)
            elif sys.platform == "darwin":
                keychain("save", raw)
            else:
                keyring("save", raw)
            return True
        except OSError:
            return False

    def clear(self):
        try:
            if self.path:
                self.path.unlink(missing_ok=True)
            elif sys.platform == "darwin":
                keychain("clear")
            else:
                keyring("clear")
        except OSError:
            raise Error("无法清除本机会话，请在网站的登录管理中退出此设备。") from None


class Node:
    def __init__(self, tag, attrs=()):
        self.tag = tag
        self.attr = dict(attrs)
        self.parts = []

    def get(self, key):
        return self.attr.get(key) or ""

    def nodes(self, tag=None, name=None, css=None):
        for part in self.parts:
            if not isinstance(part, Node):
                continue
            if ((not tag or tag == part.tag) and (not name or name == part.get("name"))
                    and (not css or css in part.get("class").split())):
                yield part
            yield from part.nodes(tag, name, css)

    def text(self):
        return "".join(p if isinstance(p, str) else p.text() for p in self.parts).strip()


class Page(HTMLParser):
    VOID = "area base br col embed hr img input link meta param source track wbr".split()

    def __init__(self, body):
        super().__init__()
        self.stack = [Node("document")]
        self.feed(body)
        self.close()
        self.nodes = self.stack[0].nodes

    def handle_starttag(self, tag, attrs):
        item = Node(tag, attrs)
        self.stack[-1].parts.append(item)
        if tag not in self.VOID:
            self.stack.append(item)

    def handle_endtag(self, tag):
        for i in range(len(self.stack) - 1, 0, -1):
            if self.stack[i].tag == tag:
                del self.stack[i:]
                return

    def handle_data(self, data):
        if self.stack[-1].tag not in ("script", "style"):
            self.stack[-1].parts.append(data)


def one(items, message="页面格式不符合预期，未提交。"):
    options = list(items)
    if len(options) != 1:
        raise Error(message)
    return options[0]


def local(url):
    if not isinstance(url, str) or re.search(r"[\x00-\x20\\]", url):
        raise Error("网站返回了无效地址，已停止。")
    if url.startswith(SITE + "/"):
        url = url[len(SITE):]
    if not url.startswith("/") or url.startswith("//") or "#" in url:
        raise Error("网站返回了站外地址，已停止。")
    return url


def multipart(fields, field, filename, data):
    boundary = secrets.token_hex(24)
    parts = []
    for key, value in fields.items():
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode())
    parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"; filename="{filename}"\r\n'
                 'Content-Type: application/octet-stream\r\n\r\n'.encode())
    parts += [data, f'\r\n--{boundary}--\r\n'.encode()]
    return b"".join(parts), f"multipart/form-data; boundary={boundary}"


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Client:
    def __init__(self, cookies=()):
        self.jar = http.cookiejar.CookieJar()
        for cookie in cookies:
            values = dict(cookie)
            values["rest"] = values.pop("_rest", {})
            self.jar.set_cookie(http.cookiejar.Cookie(**values))
        self.http = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPCookieProcessor(self.jar))

    def cookies(self):
        return [vars(c).copy() for c in self.jar if not c.is_expired()]

    def request(self, path, payload=None, ref=None, xhr=False):
        headers = {"User-Agent": "XMUOJ-Submit/" + VERSION, "Cache-Control": "no-cache"}
        if xhr:
            headers["X-Requested-With"] = "XMLHttpRequest"
        body = None
        if payload:
            body, headers["Content-Type"] = payload
            headers.update({"Origin": SITE, "Referer": SITE + local(ref)})
        req = urllib.request.Request(SITE + local(path), body, headers)
        try:
            try:
                response = self.http.open(req, timeout=15)
            except urllib.error.HTTPError as exc:
                response = exc
            with response:
                dest = response.headers.get("Location")
                if 300 <= response.code < 400:
                    return response.code, local(dest), ""
                raw = response.read(MAX_PAGE + 1)
                if len(raw) > MAX_PAGE:
                    raise Error("页面过大，已停止。")
                return response.code, "", raw.decode("utf-8", "replace")
        except (OSError, http.client.HTTPException) as exc:
            raise Error("无法连接 XMUOJ，请检查网络或稍后再试。") from exc

    def get(self, path, xhr=False):
        status, dest, body = self.request(path, xhr=xhr)
        if dest == path:  # DOMjudge activates the requested contest with a cookie.
            status, dest, body = self.request(path, xhr=xhr)
        if dest.partition("?")[0] == "/login" or status == 401:
            raise Expired()
        if dest.endswith("/setup"):
            raise Error("请先在网页开始本场 VP，命令行不会启动计时。")
        if dest.startswith(("/practice/", "/contests")) or status == 409:
            raise Error("正式赛未开放、已结束或未报名。请核对场次和账号。")
        if status == 403:
            raise Error("没有访问权限，请核对账号、报名状态和个人资料。")
        if status == 404:
            raise Error("找不到题目或场次，请核对编号。")
        if status != 200:
            raise Error(f"网站未正常返回页面（HTTP {status}）。")
        return body

    def login(self, username):
        page = Page(self.get("/login"))
        form = one(f for f in page.nodes("form") if f.get("action") == "/login"
                   and f.get("method").lower() == "post" and any(f.nodes("input", "_password")))
        token = csrf(form, "_csrf_token")
        username = username or input("用户名：").strip()
        if not username or not username.isprintable():
            raise Error("请输入有效的用户名。")
        with warnings.catch_warnings():
            warnings.simplefilter("error", getpass.GetPassWarning)
            try:
                password = getpass.getpass("密码：")
            except getpass.GetPassWarning:
                raise Error("请在交互式终端输入密码。") from None
        if not password:
            raise Error("请输入密码。")
        data = urllib.parse.urlencode({"_username": username, "_password": password, "_csrf_token": token})
        payload = (data.encode(), "application/x-www-form-urlencoded")
        status, dest, _ = self.request("/login", payload, "/login")
        if status not in (302, 303) or dest.partition("?")[0] == "/login":
            raise Error("登录失败，请检查用户名和密码。")
        if not any(a.get("href") == "/logout" for a in Page(self.get("/contests")).nodes("a")):
            raise Error("未确认登录成功，请先在网页检查账号状态。")
        return username

    def logout(self):
        status, _, _ = self.request("/logout")
        if status not in (302, 303):
            raise Error("未确认服务器退出，请在网站的登录管理中核对。")


def csrf(form, field):
    token = one(form.nodes("input", field)).get("value")
    if not token:
        raise Error("未取得表单令牌，请重新登录。")
    return token


def target_name(mode, cid):
    return MODES[mode] + (f" #{cid}" if cid else "")


def contest_cards(client, mode, cid):
    vp = mode == "vp"
    url = f"/team/virtual/{cid}" if vp else f"/team/problems?cid={cid}"
    page = Page(client.get(url))
    if not vp:
        header = one(page.nodes("header", css="xmu-dj-header"), "未进入指定比赛，请核对场次。")
        if header.get("data-current-contest") != cid:
            raise Error("当前比赛与指定场次不符，未提交。")
        if not any(a.get("href").startswith("/team/submit?") for a in header.nodes("a")):
            raise Error("当前无法参加该场比赛，请检查报名、时间和资料。")
    cards = {}
    for card in page.nodes("div", css="card"):
        prefix = f"/team/virtual/{cid}/submit/" if vp else "/team/submit/"
        links = [a.get("href") for a in card.nodes("a") if a.get("href").startswith(prefix)]
        if not links:
            continue
        link = one(links)
        path, _, query = link.partition("?")
        pid = path[len(prefix):]
        if not re.fullmatch(ID, pid):
            raise Error("无法确认题目编号，未提交。")
        params = urllib.parse.parse_qs(query, keep_blank_values=True)
        if not vp and (params.get("cid") != [cid] or len(params.get("teamId", [])) != 1
                       or not re.fullmatch(ID, params["teamId"][0])):
            raise Error("比赛或队伍与指定场次不符，未提交。")
        h2 = one(card.nodes("h2"))
        letter = one(h2.nodes("span", css="problem-badge")).text().upper()
        if letter in cards:
            raise Error(f"出现重复题号 {letter}，请在网页确认。")
        cards[letter] = (pid, link)
    if not cards:
        raise Error("没有可提交的题目，请核对场次、参赛状态和比赛时间。")
    return cards


def resolve_current(client):
    status, redirect, body = client.request("/team/current-contest")
    if status == 401 or redirect.partition("?")[0] == "/login":
        raise Expired()
    if status == 200:
        obj = json_response(body)
        mode, cid, team = obj.get("mode"), obj.get("cid"), obj.get("teamId")
        if mode in ("contest", "vp") and all(type(n) is int and n > 0 for n in (cid, team)):
            return mode, str(cid), str(team)
        raise Error("无法确认当前场次或参赛身份，未提交。请在网页核对后再试。")
    code = json_response(body).get("error") if body.strip().startswith("{") else None
    if status == 404 or code == "no_contest":
        raise Error("当前没有正在进行的正式赛或虚拟参赛，请先在网页报名或开始 VP，或使用 --practice 提交题库。")
    if code == "switch_account":
        raise Error("当前正在进行的比赛属于你的另一个个人或队伍账号，请切换对应账号重新登录。")
    if status == 409 or code == "conflict":
        raise Error("检测到多个同时进行的场次，未提交。请在网页核对正式赛和 VP，待场次冲突解除后再试。")
    if status == 403 or code in ("forbidden", "unavailable"):
        raise Error("当前账号暂不能提交到该场次，请检查资料完善状态和比赛设置。")
    raise Error(f"无法查询当前场次（HTTP {status}），未提交。请稍后再试。")


def prepare(client, mode, cid, problem, lang, entry, filename, data):
    if mode == "practice":
        pid = problem
        page_url = f"/p/{pid}"
        action = f"/team/p/{pid}/submit"
        upload = "answer"
    else:
        cards = contest_cards(client, mode, cid)
        if problem not in cards:
            raise Error("没有这道可提交的题目。可选题号为 " + "、".join(cards))
        pid, page_url = cards[problem]
        action = page_url if mode == "vp" else "/team/submit"
        upload = "file" if mode == "vp" else "submit_problem[code]"
    page = Page(client.get(page_url, xhr=mode == "contest"))
    form = one((f for f in page.nodes("form") if f.get("action") == action
                and f.get("method").lower() == "post"),
               "未找到提交表单，请检查题目、比赛时间、报名和个人资料。")
    limit = form.get("data-limit")
    if limit.isdigit() and len(data) > int(limit) * 1024:
        raise Error(f"源文件超出限制（{limit} KiB）。")
    official = mode == "contest"

    def field(name):
        return f"submit_problem[{name}]" if official else name

    token = field("_token")
    fields = {token: csrf(form, token)}
    if mode != "practice":
        name = field("problem") if official else "problem_id"
        select = one(form.nodes("select", name))
        option = one(o for o in select.nodes("option") if o.get("value") == pid)
        label = option.text().split(" - " if official else ". ", 1)[0].strip().upper()
        if label != problem or "selected" not in option.attr or "disabled" in option.attr:
            raise Error("题目与提交表单不符，未提交。")
        fields[name] = pid
    language = field("language")
    selector = one(form.nodes(name=language))
    choices = [selector] if selector.tag == "input" else list(selector.nodes("option"))
    enabled = [o for o in choices if o.get("value") and "disabled" not in o.attr]
    option = one((o for o in enabled if o.get("value") == lang),
                 "此题未开放该语言，可用 --lang 指定 " + "、".join(o.get("value") for o in enabled))
    fields[language] = lang
    if not entry and (lang == "java" or option.get("data-require-entry") == "1" or option.get("data-entry") == "1"):
        entry = Path(filename).stem
    fields[field("entry_point")] = entry or ""
    upload = one((i.get("name") for i in form.nodes("input")
                  if i.get("type") == "file" and i.get("name") in (upload, upload + "[]")))
    return pid, page_url, action, multipart(fields, upload, filename, data)


def team_rows(client, cid):
    page = Page(client.get(f"/team?cid={cid}"))
    if not any(h.get("data-current-contest") == cid for h in page.nodes("header")):
        raise Error("无法确认当前比赛，请在网页核对。")
    rows = {}
    for tr in page.nodes("tr"):
        if re.fullmatch("s" + ID, tr.get("id")) and tr.get("data-problem"):
            cells = list(tr.nodes("td"))
            if len(cells) >= 4:
                rows[tr.get("id")[1:]] = (tr.get("data-problem"), cells[2].text(), cells[3].text())
    if not rows and not any("No submissions" in el.text() for el in page.nodes(css="alert")):
        raise Error("无法读取本场提交列表，请在网页确认。")
    return page, rows


def json_response(body):
    try:
        value = json.loads(body)
    except ValueError:
        value = None
    if not isinstance(value, dict):
        raise Error("未能读取网站返回的结果。")
    return value


def send(client, mode, cid, lang, prepared, current=None):
    pid, ref, action, payload = prepared
    before = team_rows(client, cid)[1] if mode == "contest" else {}
    if current is not None:
        if mode == "contest" and urllib.parse.parse_qs(urllib.parse.urlsplit(ref).query).get("teamId") != [current[2]]:
            raise Error("提交表单与当前参赛身份不符，未提交。")
        if resolve_current(client) != current:
            raise Error("当前场次或参赛身份已变化，未提交。请在网页核对后再试。")
    try:
        status, redirect, body = client.request(action, payload, ref, xhr=mode == "practice")
    except (Error, KeyboardInterrupt):
        raise Error(UNCERTAIN) from None
    if status in (401, 403) or redirect.partition("?")[0] == "/login":
        raise Error("登录或表单已过期，或当前没有提交权限。请检查账号和比赛状态。")
    if status in (400, 404, 409, 413, 422):
        raise Error(f"服务器拒绝了提交（HTTP {status}），请检查题目、语言、入口和文件大小。")
    try:
        if mode == "practice" and status == 200:
            url = local(json_response(body).get("url"))
            if re.fullmatch(f"/team/p/{pid}/submission/{ID}", url):
                return url.rsplit("/", 1)[1]
        if mode == "vp" and status == 303 and redirect == f"/team/virtual/{cid}/records":
            records = Page(client.get(redirect))
            matches = [sid for el in records.nodes(css="alert-success")
                       for sid in re.findall(r"已提交（#(" + ID + r")）", el.text())]
            if len(matches) == 1:
                return matches[0]
        if mode == "contest" and status in (302, 303) and redirect.rstrip("/") == "/team":
            page, rows = team_rows(client, cid)
            matches = [sid for sid, (p, l, _) in rows.items() if sid not in before and p == pid and l == lang]
            if len(matches) == 1 and any("Submission done!" in el.text() for el in page.nodes(css="alert-success")):
                return matches[0]
    except (Error, KeyboardInterrupt):
        raise Error(UNCERTAIN) from None
    if status == 200 and mode != "practice" and any(Page(body).nodes(css="alert-danger")):
        raise Error("提交表单未通过检查，请在网页核对语言、入口和参赛状态。")
    raise Error(UNCERTAIN)


def details(mode, cid, pid, sid):
    if mode == "practice":
        return f"/team/p/{pid}/submission/{sid}"
    if mode == "vp":
        return f"/team/virtual/{cid}/submission/{sid}"
    return f"/team?cid={cid}#s{sid}"


def verdict(client, mode, cid, pid, sid):
    url = details(mode, cid, pid, sid)
    if mode == "practice":
        obj = json_response(client.get(url + "?status_only=1", xhr=True))
        if "result" not in obj:
            raise Error("返回结果缺少判定。")
        result = obj["result"] or ""
    elif mode == "vp":
        page = Page(client.get(url))
        badge = one((s for s in page.nodes("span", css="badge") if "text-bg-" in s.get("class")),
                    "无法读取 VP 判定。")
        result = badge.text()
    else:
        _, rows = team_rows(client, cid)
        if sid not in rows or rows[sid][0] != pid:
            raise Error("无法在本场记录中确认此提交。")
        result = rows[sid][2]
    if not isinstance(result, str) or len(result) > 70 or not re.fullmatch(r"[A-Za-z0-9 ._/-]*", result):
        raise Error("未知判定格式，请在网页查看。")
    if result.lower() in PENDING:
        return None
    return RESULTS.get(result, result)


def show_result(client, submission, wait=0):
    sid = submission[3]
    print(f"#{sid}  {SITE}/submission/{sid}", flush=True)
    if wait is None:
        return
    start = time.monotonic()
    deadline = start + wait
    tty = sys.stderr.isatty()
    shown = False
    def clear_progress():
        nonlocal shown
        if shown:
            print("\r\x1b[2K", end="", file=sys.stderr, flush=True)
            shown = False
    while True:
        try:
            result = verdict(client, *submission)
        except Error as exc:
            clear_progress()
            print(f"已提交，暂时无法查询结果。{exc}", file=sys.stderr)
            return
        if result:
            clear_progress()
            print(result)
            return
        if time.monotonic() >= deadline:
            clear_progress()
            print("评测中，可用 submit status 查看。")
            return
        if tty:
            elapsed = int(time.monotonic() - start)
            print(f"\r评测中…（已等待 {elapsed} 秒）", end="", file=sys.stderr, flush=True)
            shown = True
        time.sleep(2)


def number(text):
    if not re.fullmatch(ID, text):
        raise argparse.ArgumentTypeError("请填写正整数编号")
    return text


def parse(argv):
    parser = argparse.ArgumentParser(prog="submit",
        description="XMUOJ 机房提交工具",
        usage="submit [选项] [题号或字母] 源文件",
        formatter_class=argparse.RawDescriptionHelpFormatter, allow_abbrev=False,
        epilog="""常用命令
  submit a.cpp                  自动识别当前正在进行的正式赛或 VP 并提交 A 题
  submit -p A sol.cpp           文件名不是题号字母时，用 -p 指定题目字母
  submit 13 a.cpp               提交题库第 13 题（也可用 submit 13.cpp）
  submit 13 a.cpp -l cpp23      使用 GNU C++23 提交
  submit login [用户名]         登录，首次提交时也可直接登录
  submit bind contest 18        绑定已报名且正在进行的正式赛
  submit bind vp 17             绑定已在网页开始的 VP
  submit --vp 17 a.cpp          单次提交到指定 VP，不改变绑定
  submit unbind                 解除场次绑定
  submit status                 查看当前账号、绑定和最近一次提交
  submit logout                 离开机房前退出登录
""")
    parser.add_argument("--version", action="version", version="XMUOJ submit " + VERSION)
    if argv and argv[0] in ("login", "logout", "bind", "unbind", "status"):
        cmd = argv[0]
        sub = argparse.ArgumentParser(prog="submit " + cmd, allow_abbrev=False)
        if cmd == "login":
            sub.add_argument("username", nargs="?", metavar="用户名")
        if cmd == "bind":
            sub.add_argument("mode", choices=["contest", "vp"])
            sub.add_argument("cid", type=number, metavar="场次编号")
        return cmd, sub.parse_args(argv[1:])
    targets = parser.add_mutually_exclusive_group()
    targets.add_argument("--contest", type=number, metavar="编号", help="指定正式赛")
    targets.add_argument("--vp", type=number, metavar="编号", help="指定已开始的 VP")
    targets.add_argument("--practice", action="store_true", help="指定题库，忽略绑定")
    parser.add_argument("-p", "--problem", dest="problem_opt", action="append",
                        metavar="题号或字母", help="指定题号或题目字母")
    parser.add_argument("-l", "--lang", metavar="语言", help="语言编号，如 cpp、cpp23、py3、c、java、kt")
    parser.add_argument("-e", "--entry", metavar="入口", help="程序入口，Java 默认文件名去掉扩展名")
    parser.add_argument("--dry-run", action="store_true", help="离线核对目标和文件，不登录或上传")
    parser.add_argument("--no-wait", action="store_true", help="获取提交编号后立即返回")
    parser.add_argument("problem", nargs="?", metavar="题号或字母")
    parser.add_argument("file", metavar="源文件")
    if not argv:
        parser.print_help()
        return None, None
    return "submit", parser.parse_intermixed_args(argv)


def source(args, binding):
    problems = args.problem_opt or []
    if args.problem is not None:
        problems = [*problems, args.problem]
    if len(problems) > 1:
        raise Error("题号只能指定一次，请使用 -p、--problem 或位置参数中的一种。")
    if problems and not problems[0].strip():
        raise Error("题号不能为空。要从文件名推断题号，请省略题号参数。")
    path = Path(args.file)
    if not path.is_file():
        raise Error(f"找不到源文件：{args.file}")
    if not re.fullmatch(r"[A-Za-z0-9_][a-zA-Z0-9+_.-]*", path.name):
        raise Error(f"文件名请只使用英文字母、数字、点、下划线或加减号：{path.name}")
    with path.open("rb") as f:
        data = f.read(MAX_SOURCE + 1)
    if not data.strip() or b"\0" in data or len(data) > MAX_SOURCE:
        raise Error("源文件为空、含二进制内容或超过 8 MiB。")
    ext = "cpp" if path.suffix == ".C" else path.suffix.lower()[1:]
    lang = (args.lang or LANGUAGES.get(ext, "")).lower()
    lang = LANGUAGES.get(lang, lang)
    if not re.fullmatch(r"[a-z][a-z0-9_+.-]*", lang):
        raise Error("无法识别语言，请用 --lang 指定语言。")
    if args.entry and not re.fullmatch(r"[A-Za-z0-9_][a-zA-Z0-9+_.-]*", args.entry):
        raise Error("程序入口格式无效。")
    problem = problems[0] if problems else path.stem
    mode, cid = binding or ("practice", None)
    if args.practice:
        mode, cid = "practice", None
    elif args.contest or args.vp:
        mode, cid = ("contest" if args.contest else "vp"), args.contest or args.vp
    elif binding is None and re.fullmatch(r"[a-zA-Z]", problem):
        mode, cid = "auto", None
    if mode == "practice":
        if not re.fullmatch(ID, problem):
            raise Error("题库请指定数字题号，如 submit 13 a.cpp 或 submit 13.cpp。提交当前正式赛或 VP 请用单字母文件名（如 submit a.cpp）或 -p A。")
    elif not re.fullmatch(r"[a-zA-Z]", problem):
        raise Error("比赛请指定单个字母，如 submit a.cpp 或 submit -p A sol.cpp。提交题库请加 --practice。")
    return mode, cid, problem.upper(), lang, args.entry, path.name, data


def run(cmd, args, store):
    state = store.load() or {}
    # 旧版绑定可能指向已结束的比赛。保留登录，仅沿用新版主动设置的绑定。
    state.pop("binding", None)
    now = time.time()
    valid = (state.get("site") == SITE and 0 <= now - state.get("seen", 0) < IDLE
             and 0 <= now - state.get("start", 0) < LIFETIME)
    if cmd == "logout":
        if state:
            try:
                if state.get("site") == SITE:
                    Client(state["cookies"]).logout()
            finally:
                store.clear()
            print("已退出登录。")
        else:
            print("当前未登录。")
        return 0
    if cmd == "submit":
        spec = source(args, state.get("manual_binding") if valid else None)
        mode, cid, problem, lang, entry, filename, data = spec
        print(f"{target_name(mode, cid)}  {problem}  {filename}  {lang}  {len(data)} B")
        if args.dry_run:
            print("仅离线检查，未上传。")
            return 0
    if cmd == "login" or not valid:
        had_state = bool(state)
        if had_state:
            store.clear()
        if cmd in ("status", "unbind"):
            if had_state:
                raise Expired()
            raise Error("当前未登录，请执行 submit login 后再试。")
        client = Client()
        username = client.login(args.username if cmd == "login" else None)
        state = dict(site=SITE, start=time.time(), username=username)
    else:
        client = Client(state["cookies"])

    def save():
        state.update(seen=time.time(), cookies=client.cookies())
        return store.save(state)

    if cmd == "login":
        if not save():
            client.logout()
            raise Error("本机无法安全保存会话，请直接执行提交命令并按提示登录。")
        print(f"已登录 {state['username']}。离开前请执行 submit logout。")
        return 0
    transient = not save()
    if transient:
        print("本机无法安全保存会话，仅本次有效。", file=sys.stderr)
    try:
        if cmd == "unbind":
            state.pop("manual_binding", None)
            if not save():
                raise Error("无法清除绑定，请执行 submit logout。")
            print("已解除绑定。")
        elif cmd == "bind":
            cards = contest_cards(client, args.mode, args.cid)
            state["manual_binding"] = [args.mode, args.cid]
            if not save():
                raise Error("本机无法安全保存绑定，请在提交时用 --contest 或 --vp 指定场次。")
            print(f"已绑定 {target_name(args.mode, args.cid)}，可提交题目 {' '.join(cards)}。")
        elif cmd == "status":
            if not any(a.get("href") == "/logout" for a in Page(client.get("/contests")).nodes("a")):
                raise Expired()
            print(state["username"], target_name(*(state.get("manual_binding") or ("auto", None))))
            if state.get("last"):
                show_result(client, state["last"])
        elif cmd == "submit":
            current = None
            if mode != "practice" and not (args.contest or args.vp):
                current = resolve_current(client)
                if mode != "auto" and (mode, cid) != current[:2]:
                    raise Error("当前场次与手动绑定不符，未提交。请核对场次，或执行 submit unbind 解除绑定。")
                mode, cid = current[:2]
                spec = (mode, cid, problem, lang, entry, filename, data)
                print(f"已识别 {target_name(mode, cid)}", flush=True)
            prepared = prepare(client, *spec)
            print(f"正在以 {state['username']} 提交…", flush=True)
            sid = send(client, mode, cid, lang, prepared, current)
            state["last"] = [mode, cid, prepared[0], sid]
            if not transient and not save():
                print("未能保存提交编号，请保留下面的链接。", file=sys.stderr)
            show_result(client, state["last"], None if args.no_wait else 45)
    except Expired:
        if not transient:
            store.clear()
        raise
    finally:
        if transient:
            try:
                client.logout()
            except Error:
                print("未确认服务器退出，请在网站的登录管理中核对。", file=sys.stderr)
    return 0


def main(argv=None, store=None):
    try:
        cmd, args = parse(sys.argv[1:] if argv is None else argv)
        if not cmd:
            return 0
        return run(cmd, args, store if store is not None else Store())
    except (KeyboardInterrupt, EOFError):
        print("\n已取消。", file=sys.stderr)
        return 130
    except Error as exc:
        print(exc, file=sys.stderr)
        return 1
    except OSError:
        print("无法读写本地文件，请检查路径和权限。", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
