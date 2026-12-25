"""在独立实例上检查网页登录、跨浏览器续期、登录管理和远程退出。"""
import argparse
from getpass import getpass
from secrets import token_urlsafe
from tempfile import TemporaryDirectory
from time import time
from urllib.parse import urlsplit

from playwright.sync_api import sync_playwright


def session(context):
    return next(cookie for cookie in context.cookies() if cookie['name'] == 'PHPSESSID')


def browser_id(context):
    return next(cookie for cookie in context.cookies() if cookie['name'] == 'xmu_did')


def check(pw, root, username, password, profile):
    manage = root + '/account/sessions'

    def open_browser():
        context = pw.chromium.launch_persistent_context(profile, locale='zh-CN')
        context.set_default_timeout(8000)
        return context

    def login(context, keep, retry=False):
        page = context.new_page()
        page.set_default_timeout(8000)
        page.goto(manage)
        assert page.url == root + '/login'
        before = session(context)
        assert before['expires'] == -1
        option = page.locator('#keep-login')
        assert not option.is_checked()
        assert page.locator('label[for=keep-login]').inner_text() == '保持登录'
        page.fill('#username', username)
        if keep:
            option.press('Space')
            assert option.is_checked()
        if retry:
            page.fill('#inputPassword', token_urlsafe(18))
            with page.expect_navigation() as result:
                page.click('#login')
            assert result.value.status == 401 and option.is_checked() == keep
        page.fill('#inputPassword', password)
        page.click('#login')
        page.wait_for_url(manage)
        cookie = session(context)
        did = browser_id(context)
        assert cookie['value'] != before['value']
        assert cookie['httpOnly'] and cookie['sameSite'] == 'Lax'
        assert cookie['secure'] == root.startswith('https://')
        assert did['httpOnly'] and did['sameSite'] == 'Lax'
        assert did['secure'] == root.startswith('https://')
        assert len(did['value']) == 32
        if keep:
            assert abs(cookie['expires'] - time() - 90 * 86400) < 60
        else:
            assert cookie['expires'] == -1
        return page

    def signed_out(page, cookie):
        # 即使浏览器仍带有退出前的 Cookie，服务器也必须拒绝旧会话。
        page.context.add_cookies([cookie])
        page.goto(manage)
        assert page.url == root + '/login'

    with open_browser() as context:
        login(context, True)
        first_cookie = session(context)
        first_did = browser_id(context)['value']
        # 仅清除 PHPSESSID 保留 xmu_did 重新登录时，应替换同一浏览器的旧会话。
        context.clear_cookies(name='PHPSESSID')
        page = login(context, True)
        assert browser_id(context)['value'] == first_did
        cookie = session(context)
        assert cookie['value'] != first_cookie['value']
        context.add_cookies([cookie | {'expires': time() + 300}])

    with open_browser() as context, pw.chromium.launch() as browser:
        page = context.new_page()
        page.goto(root + '/contests')
        assert page.url == root + '/contests'
        assert abs(session(context)['expires'] - time() - 90 * 86400) < 60
        response = page.request.get(root + '/api/contests')
        assert response.ok and 'PHPSESSID=' not in response.headers.get('set-cookie', '')
        phone = login(browser.new_context(user_agent='iPhone Mobile/1 Safari/1'), False)
        other = login(browser.new_context(user_agent='Android Firefox/1'), True)
        assert phone.reload().ok and phone.url == manage
        page.locator('#menuDefault .xmu-account summary').press('Enter')
        page.locator('#menuDefault a[href="/account/sessions"]').press('Enter')
        page.wait_for_url(manage)
        rows = page.locator('.xmu-sessions tbody tr')
        assert '当前设备' in rows.first.inner_text()
        assert rows.filter(has_text='当前设备').count() == 1
        assert rows.count() >= 3
        assert '临时登录' in rows.filter(has_text='iPhone / Safari').first.inner_text()
        assert '保持登录' in rows.filter(has_text='Android / Firefox').first.inner_text()
        for w in [1280, 768, 360, 320]:
            page.set_viewport_size({'width': w, 'height': 760})
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
        for c in [context, phone.context, other.context]:
            assert session(c)['value'] not in page.content()
            assert browser_id(c)['value'] not in page.content()
        signed_out(browser.new_context().new_page(), first_cookie)
        target = rows.filter(has_text='iPhone / Safari').first.locator('button')
        rejected = page.request.post(manage, form={'device': target.get_attribute('value')})
        assert rejected.status == 403
        assert phone.reload().ok and phone.url == manage
        phone_cookie = session(phone.context)
        page.once('dialog', lambda d: d.accept())
        target.click()
        page.wait_for_load_state()
        signed_out(phone, phone_cookie)
        assert other.reload().ok and other.url == manage
        other_cookie = session(other.context)
        page.once('dialog', lambda d: d.accept())
        page.locator('button[value=others]').click()
        page.wait_for_load_state()
        assert rows.count() == 1 and page.locator('button[value=others]').count() == 0
        assert session(context)['value'] == cookie['value']
        signed_out(other, other_cookie)
        logout = page.locator('#menuDefault a[href^="/logout"]').get_attribute('href')
        page.goto(root + logout)
        signed_out(page, cookie)
        login(context, False, retry=True)

    with open_browser() as context:
        page = context.new_page()
        page.goto(manage)
        assert page.url == root + '/login'


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True)
    parser.add_argument('--username', required=True, help='隔离实例的测试账号，会退出该账号的其他会话')
    args = parser.parse_args()
    url = urlsplit(args.isolated_url)
    if url.hostname != '127.0.0.1' or not url.port or url.port in (80, 3188, 8080):
        parser.error('请指定独立的本机测试端口。')
    with sync_playwright() as pw, TemporaryDirectory() as profile:
        check(pw, args.isolated_url.rstrip('/'), args.username, getpass('测试账号密码：'), profile)
    print('浏览器重启、多端登录、续期、退出指定设备、退出其他设备和临时登录检查通过。')
