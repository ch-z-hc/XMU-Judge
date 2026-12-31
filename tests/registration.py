"""仅在一次性隔离实例中运行，会写入模拟选手、队伍及邀请。"""
import argparse
import secrets
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

from email_accounts import verify_registration


def check_pickers(page):
    for name in ['grade', 'college']:
        field = page.locator(f'input[name="{name}"]')
        field.click()
        field.press('ArrowDown')
        assert field.evaluate("""el => {
            const selected = document.getElementById(el.getAttribute('aria-activedescendant'));
            const r = selected.getBoundingClientRect();
            return document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2) === selected;
        }"""), name
        field.press('Escape')
        assert field.get_attribute('aria-expanded') == 'false'


def check_profile(page, root, owner):
    def guarded():
        return page.evaluate("!window.dispatchEvent(new Event('beforeunload', {cancelable: true}))")

    person = page.locator('#xmu-person-form')
    image = page.locator('form[data-xmu-image]')
    photo = image.locator('.xmu-profile-photo')
    file = image.locator('input[type=file]')
    save_image = image.locator('[data-save]')
    save_person = page.locator('button[form="xmu-person-form"]')

    def reject_name(value):
        field = person.locator('#xmu-name')
        previous = field.input_value()
        field.fill(value)
        assert field.evaluate('el => el.validity.patternMismatch')
        save_person.click()
        expect(field).to_be_focused()
        field.fill(previous)

    def save(form, button, message):
        url = form.evaluate('el => el.action')
        with page.expect_response(lambda r: r.request.method == 'POST' and r.url == url) as pending:
            button.click()
        response = pending.value
        assert response.status == 200 and 'no-store' in response.headers['cache-control']
        assert response.json()['message'] == message
        status = form.locator('[data-profile-status]')
        expect(status).to_have_text(message)
        expect(status).to_be_visible()
        assert page.evaluate('window.sameProfilePage === true')

    page.goto(root + '/team/profile')
    page.evaluate('window.sameProfilePage = true')
    assert page.locator('h1#xmu-profile-name').is_visible()
    assert page.input_value('[name=student_number]') == '00' + owner
    assert page.input_value('[name=grade]') == '2020'
    reject_name('Example')
    assert not guarded()
    for width, height in ((375, 340), (844, 390)):
        page.set_viewport_size({'width': width, 'height': height})
        page.evaluate("window.scrollTo({top: document.body.scrollHeight, behavior: 'instant'})")
        check_pickers(page)
    page.set_viewport_size({'width': 390, 'height': 850})
    picture = {'name': 'avatar.png', 'mimeType': 'image/png', 'buffer': photo.screenshot()}
    default = photo.locator('img').get_attribute('src')
    file.set_input_files(picture)
    save_image.wait_for()
    page.fill('#xmu-grade', '9999')
    save_person.click()
    expect(person.locator('[role=alert]')).to_contain_text('入学年份')
    assert guarded() and save_image.is_visible()
    page.fill('#xmu-grade', '2021')
    page.fill('#xmu-name', '修改后的模拟选手')
    page.select_option('#xmu-gender', '男')
    save(person, save_person, '个人资料已保存。')
    assert page.input_value('#xmu-grade') == '2021' and not person.locator('[role=alert]').inner_text()
    assert save_image.is_visible() and file.evaluate('input => input.files.length') == 1 and guarded()
    save(image, save_image, '榜单图片已保存。')
    assert not guarded() and not file.input_value() and save_image.is_hidden()
    assert photo.locator('img').get_attribute('src').startswith('data:image/png;base64,')
    photo.click()
    save(image, image.locator('[name=remove]'), '已恢复默认榜单图片。')
    assert photo.locator('img').get_attribute('src') == default and not guarded()
    assert photo.get_attribute('aria-expanded') is None
    page.reload()
    assert page.input_value('#xmu-grade') == '2021' and page.input_value('#xmu-gender') == '男'
    assert page.input_value('#xmu-name') == '修改后的模拟选手'
    assert not page.locator('main .ui.positive.message:visible').count()

    # 从真实账号菜单打开弹窗，任何保存都不得重载承载页面或丢掉另一张表单。
    page.goto(root + '/contests')
    page.evaluate('window.sameProfilePage = true')
    page.locator('#menuDefault .xmu-account summary').click()
    page.locator('#menuDefault a[href="/team/profile"]').click()
    modal = page.locator('#xmu-profile-dialog')
    modal.locator('h2#xmu-profile-name').wait_for()
    reject_name('张A')
    # 长显示名不应挤掉底部保存操作，展开选项仍需避开固定操作栏。
    name = modal.locator('.xmu-profile-account strong')
    original = name.text_content()
    name.evaluate("el => el.textContent = '测试昵称'.repeat(32)")
    page.set_viewport_size({'width': 320, 'height': 520})
    expect(save_person).to_be_in_viewport(ratio=1)
    check_pickers(page)
    name.evaluate('(el, value) => el.textContent = value', original)
    page.set_viewport_size({'width': 390, 'height': 850})
    page.fill('#xmu-college', '待保存的学院')
    file.set_input_files(picture)
    save(image, save_image, '榜单图片已保存。')
    assert modal.is_visible() and page.input_value('#xmu-college') == '待保存的学院' and guarded()
    page.once('dialog', lambda dialog: dialog.dismiss())
    modal.locator('.btn-close').click()
    assert modal.is_visible() and guarded()
    photo.click()
    save(image, image.locator('[name=remove]'), '已恢复默认榜单图片。')
    assert page.input_value('#xmu-college') == '待保存的学院' and guarded()
    save(person, save_person, '个人资料已保存。')
    assert not guarded()
    modal.locator('.btn-close').click()
    modal.wait_for(state='detached')
    assert page.evaluate('window.sameProfilePage === true')
    page.goto(root + '/team/profile')
    assert page.input_value('#xmu-college') == '待保存的学院'
    assert photo.locator('img').get_attribute('src') == default


def check(browser, root, maildir):
    suffix = secrets.token_hex(5)
    password = secrets.token_urlsafe(18)
    team_password = secrets.token_urlsafe(18)
    owner, second, third, login = [key + suffix for key in ('owner', 'second', 'third', 'group')]
    name = '测试队伍' + suffix
    team_url = root + '/register/team'
    manage = root + '/team/teams'

    def tab():
        p = browser.new_page(locale='zh-CN', viewport={'width': 390, 'height': 850}, has_touch=True, is_mobile=True)
        p.set_default_timeout(5000)
        return p

    def login_as(p, username, secret, target='/contests'):
        p.fill('#username', username)
        p.fill('#inputPassword', secret)
        p.click('button#login')
        p.wait_for_url(root + target)

    def fill(p, **fields):
        for key, value in fields.items():
            p.locator(f'main [name="{key}"]').fill(value)

    def submit(p, expected=200):
        with p.expect_navigation() as nav:
            p.locator('main form button[type=submit]').click()
        assert nav.value.status == expected, (nav.value.status, p.title())
        if expected == 422:
            assert p.locator('[role=alert]').inner_text().strip()
            assert not p.locator('[name=password]').input_value()
            assert not p.locator('[name=confirm_password]').input_value()

    def click(p, action):
        with p.expect_navigation() as nav:
            p.locator(f'button[value="{action}"]').first.click()
        assert nav.value.status == 200 and p.url == manage
        assert p.locator('main .ui.positive.message[role=status]').count() == 1, action

    def layout(p):
        for width in [320, 390, 768, 1440]:
            p.set_viewport_size({'width': width, 'height': 810})
            assert p.evaluate('''width => document.documentElement.scrollWidth <= width &&
                document.querySelector('#menuDefault').scrollWidth <= width &&
                [...document.querySelectorAll('main input, main button')].every(el =>
                el.getBoundingClientRect().right <= width)''', width), (p.title(), width)
        p.set_viewport_size({'width': 390, 'height': 850})

    for username in [owner, second, third]:
        p = tab()
        p.goto(root + '/')
        p.locator('#menuDefault a[href="/register"]').click()
        p.wait_for_url(root + '/register')
        assert p.title() == '个人注册'
        assert p.locator('#menuDefault a[aria-current="page"]').inner_text() == '注册'
        verify_registration(p, maildir, username + '@example.invalid')
        assert not p.locator('main a[href^="/login"]').count()
        assert not p.locator('main form details').count()
        if username == owner:
            p.set_viewport_size({'width': 568, 'height': 320})
            p.evaluate("window.scrollTo({top: document.body.scrollHeight, behavior: 'instant'})")
            check_pickers(p)
        p.locator('#college').focus()
        p.keyboard.press('Tab')
        assert p.locator('main form button[type=submit]').evaluate('el => el === document.activeElement')
        layout(p)
        fill(p, username=username,
             full_name='模拟选手', college='测试学院', grade='2020', student_number='00' + username,
             password=password, confirm_password=password)
        p.select_option('[name=gender]', '其他')
        if username == owner:
            field = p.locator('#full-name')
            form = p.locator('main form').evaluate('el => Object.fromEntries(new FormData(el))')
            for invalid in ['Example', '张A', '张三1', '张 三', '张、三', '张😀']:
                field.fill(invalid)
                assert field.evaluate('el => el.validity.patternMismatch'), invalid
                # 直接提交表单，确认跳过浏览器校验也不能注册。
                rejected = p.request.post(p.url, form=form | {'full_name': invalid}, max_redirects=0)
                assert rejected.status == 422 and '姓名只能包含汉字。' in rejected.text(), invalid
            fill(p, full_name='模拟选手', grade='9999')
            submit(p, 422)
            fill(p, grade='2020', password=password, confirm_password=password + 'x')
            submit(p, 422)
            fill(p, password=password, confirm_password=password)
        if username == second:
            fill(p, full_name='張𠮷', student_number='00' + owner)
            submit(p, 422)
            fill(p, student_number='00' + second, password=password, confirm_password=password)
        submit(p)
        assert p.url == root + '/contests'
        assert p.locator('.xmu-account-name').inner_text() == username
        p.close()

    captain, invited, extra, guest = (tab() for _ in range(4))
    guest.goto(manage)
    assert guest.url == root + '/login'
    for url in [team_url, root + '/register']:
        blocked = guest.request.post(url, form={'username': login}, max_redirects=0)
        assert blocked.status == 302 and blocked.headers['location'].endswith('/login')
    # 登录失败后保留入口指定的目的地，尤其是题目提交区和赛后记录。
    for query in ['problem=1', 'live=1&section=records', 'resume=1&section=upsolve', 'contests=1']:
        guest.goto(root + '/login?' + query)
        target = guest.input_value('main input[name="_target_path"]')
        guest.fill('#username', owner)
        guest.fill('#inputPassword', password + 'x')
        with guest.expect_navigation() as nav:
            guest.click('button#login')
        assert nav.value.status == 401 and guest.locator('main [role=alert]').is_visible()
        assert guest.url == root + '/login?' + query
        assert guest.input_value('main input[name="_target_path"]') == target
    captain.goto(team_url)
    assert captain.url == root + '/login?team=1'
    assert captain.locator('main input[name="_target_path"]').input_value() == '/register/team'
    layout(captain)
    login_as(captain, owner, password + 'x', '/login?team=1')
    assert captain.locator('main [role=alert]').is_visible()
    assert captain.input_value('#username') == owner
    assert not captain.input_value('#inputPassword')
    login_as(captain, owner, password, '/register/team')
    layout(captain)
    fill(captain, username=login, team_name=name, password=team_password, confirm_password=team_password,
         member1=second, member2=second)
    submit(captain, 422)
    fill(captain, member2='missing' + suffix, password=team_password, confirm_password=team_password)
    submit(captain, 422)
    fill(captain, member2=third, password=team_password, confirm_password=team_password)
    submit(captain)
    assert captain.url == manage and captain.get_by_text(login, exact=True).count() == 1
    captain.goto(root + '/')
    captain.locator('#menuDefault .xmu-account summary').click()
    captain.locator('#menuDefault a[href="/team/teams"]').click()
    captain.wait_for_url(manage)
    assert captain.locator('button[value=cancel]').count() == 2
    assert not captain.locator('button[value=invite]').count()
    layout(captain)
    team_path = captain.locator('main h2 a').get_attribute('href')
    guest.goto(root + team_path)
    assert owner in guest.inner_text('main') and second not in guest.inner_text('main')
    profile_url = guest.locator('main a[href^="/team/"]').first.get_attribute('href')
    guest.goto(root + profile_url)
    assert '模拟选手' in guest.inner_text('main')
    assert all(text not in guest.content() for text in ['00' + owner, '@example.invalid', '2020 级'])

    for member, username in [(invited, second), (extra, third)]:
        member.goto(manage)
        login_as(member, username, password, '/team/teams')
        assert member.locator('#menuDefault a[href="/team/teams"]').count()
        assert member.locator('button[value=accept]').count() == 1
        layout(member)
    not_owner = invited.locator('form:has(button[value=accept])').evaluate('f => Object.fromEntries(new FormData(f))')
    not_owner.update(action='invite', username=third)
    denied = invited.request.post(manage, form=not_owner)
    assert '操作无效' in denied.text()
    click(invited, 'accept')
    assert not invited.locator('button[value=remove],button[value=invite]').count()
    key = extra.locator('form:has(button[value=accept])').evaluate('f => Object.fromEntries(new FormData(f))')
    key['action'] = 'accept'
    captain.reload()
    click(captain, 'cancel')
    stale = extra.request.post(manage, form=key)
    assert stale.ok and '邀请已失效' in stale.text()
    fill(captain, username=third)
    click(captain, 'invite')
    extra.reload()
    click(extra, 'decline')
    captain.reload()
    fill(captain, username=third)
    click(captain, 'invite')
    extra.reload()
    click(extra, 'accept')
    captain.reload()
    assert captain.locator('button[value=remove]').count() == 2
    guest.goto(root + team_path)
    assert all(user in guest.inner_text('main') for user in (owner, second, third))
    invited.on('dialog', lambda dialog: dialog.accept())
    click(invited, 'leave')
    captain.reload()
    captain.once('dialog', lambda dialog: dialog.accept())
    click(captain, 'remove')
    assert not captain.locator('button[value=remove]').count()

    group = tab()
    group.goto(root + '/login?contests=1')
    login_as(group, login, team_password)
    assert group.locator('.xmu-account-name').inner_text() == name
    denied = group.request.get(manage)
    assert denied.status == 403 and '无权访问' in denied.text()
    assert '请使用个人账号管理队伍' not in denied.text() and 'Access Denied' not in denied.text()
    assert group.request.post(team_url, form={'username': 'bad'}).status == 403
    assert not group.locator('a[href="/team/teams"], a[href="/team/manage/contests/add"]').count()
    group.goto(team_url)
    assert group.get_by_role('link', name='注销当前账号').is_visible()
    assert group.locator('main').get_by_role('link', name='返回首页').is_visible()
    assert not group.locator('main form').count()
    check_profile(captain, root, owner)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True, help='本机隔离测试服务的地址')
    parser.add_argument('--maildir', required=True, type=Path, help='隔离 SMTP 收件目录，每封邮件一个 .eml 文件')
    args = parser.parse_args()
    url = urlsplit(args.isolated_url)
    if url.hostname != '127.0.0.1' or not url.port or url.port in (80, 3188, 8080):
        parser.error('请指定独立的本机测试端口。')
    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        check(browser, args.isolated_url.rstrip('/'), args.maildir)
        browser.close()
    print('个人注册、资料、队伍注册、邀请、名单和登录权限检查通过。')
