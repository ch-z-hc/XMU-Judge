"""在独立的本机预览实例上检查选手网页登录、浏览器重启、续期和退出。"""
import argparse
from getpass import getpass
from secrets import token_urlsafe
from tempfile import TemporaryDirectory
from time import time
from urllib.parse import urlsplit

from playwright.sync_api import sync_playwright


def session(context):
    return next(cookie for cookie in context.cookies() if cookie['name'] == 'PHPSESSID')


def check(pw, root, username, password, profile):
    def open_browser():
        context = pw.chromium.launch_persistent_context(profile, locale='zh-CN')
        context.set_default_timeout(8000)
        return context

    def login(context, keep):
        page = context.new_page()
        page.goto(root + '/contests')
        assert page.url == root + '/login'
        before = session(context)
        assert before['expires'] == -1
        option = page.locator('#keep-login')
        assert option.is_checked()
        page.fill('#username', username)
        if not keep:
            option.press('Space')
            assert not option.is_checked()
            page.fill('#inputPassword', token_urlsafe(18))
            with page.expect_navigation() as retry:
                page.click('#login')
            assert retry.value.status == 401 and not option.is_checked()
        page.fill('#inputPassword', password)
        page.click('#login')
        page.wait_for_url(root + '/contests')
        cookie = session(context)
        assert cookie['value'] != before['value']
        assert cookie['httpOnly'] and cookie['sameSite'] == 'Lax'
        assert cookie['secure'] == root.startswith('https://')
        return cookie

    with open_browser() as context:
        cookie = login(context, True)
        assert abs(cookie['expires'] - time() - 90 * 86400) < 60
        # 模拟浏览器中的有效期即将耗尽，重启后访问网页应重新获得完整期限。
        context.add_cookies([cookie | {'expires': time() + 300}])

    with open_browser() as context:
        page = context.new_page()
        page.goto(root + '/contests')
        assert page.url == root + '/contests'
        assert abs(session(context)['expires'] - time() - 90 * 86400) < 60
        response = page.request.get(root + '/api/contests')
        assert response.ok and 'PHPSESSID=' not in response.headers.get('set-cookie', '')
        logout = page.locator('#menuDefault a[href^="/logout"]').get_attribute('href')
        page.goto(root + logout)
        # 即使浏览器仍带有退出前的 Cookie，服务器也必须拒绝旧会话。
        context.add_cookies([cookie])
        page.goto(root + '/contests')
        assert page.url == root + '/login'
        assert login(context, False)['expires'] == -1

    with open_browser() as context:
        page = context.new_page()
        page.goto(root + '/contests')
        assert page.url == root + '/login'


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True)
    parser.add_argument('--username', required=True, help='隔离实例的普通选手账号')
    args = parser.parse_args()
    url = urlsplit(args.isolated_url)
    if url.hostname != '127.0.0.1' or not url.port or url.port in (80, 3188, 8080):
        parser.error('请指定独立的本机测试端口。')
    with sync_playwright() as pw, TemporaryDirectory() as profile:
        check(pw, args.isolated_url.rstrip('/'), args.username, getpass('测试账号密码：'), profile)
    print('浏览器重启、保持登录、续期、退出和临时登录检查通过。')
