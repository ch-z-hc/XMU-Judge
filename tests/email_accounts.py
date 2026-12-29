"""仅供隔离库和本地 SMTP 收件目录，先用 example.invalid 验证本地投递。"""
import argparse
from datetime import datetime, timedelta, timezone
from email import policy
from email.parser import BytesParser
from pathlib import Path
import re
import secrets
import time
from urllib.parse import parse_qs, urljoin, urlsplit

from playwright.sync_api import sync_playwright


def mailbox(folder, address):
    assert address.lower().endswith('@example.invalid')
    for path in sorted(folder.glob('*.eml'), key=lambda p: p.stat().st_mtime_ns, reverse=True):
        message = BytesParser(policy=policy.default).parsebytes(path.read_bytes())
        if str(message['To']).strip('<>').lower() == address.lower():
            yield message.get_body().get_content()


def receive(folder, address, action, previous=0):
    for _ in range(50):
        messages = [text for text in mailbox(folder, address) if action in text]
        if len(messages) > previous:
            return re.search(r'\b[0-9]{6}\b', messages[0]).group()
        time.sleep(.1)
    raise AssertionError('隔离邮箱没有收到验证码')


def visit_form(page, selector, expected=200):
    with page.expect_navigation() as navigation:
        page.locator(selector).click()
    assert navigation.value.status == expected, (page.title(), navigation.value.status)


def layout(page):
    for width in (320, 390, 768, 1440):
        page.set_viewport_size({'width': width, 'height': 860})
        assert page.evaluate('''width => document.documentElement.scrollWidth <= width &&
            [...document.querySelectorAll("main :is(input, button, a)")].every(el =>
                el.getBoundingClientRect().right <= width + 1)''', width), (page.title(), width)
        domain = page.locator('#mail-domain')
        if domain.count() and domain.input_value() == 'stu.xmu.edu.cn':
            page.evaluate('document.fonts.ready')
            assert domain.evaluate('el => el.scrollWidth <= el.clientWidth'), (page.title(), width)
    page.set_viewport_size({'width': 390, 'height': 860})


def reveal(page):
    for toggle in page.locator('.xmu-reveal').all():
        field = page.locator('#' + toggle.get_attribute('aria-controls'))
        assert field.get_attribute('type') == 'password'
        toggle.focus()
        page.keyboard.press('Space')
        assert field.get_attribute('type') == 'text'
        page.keyboard.press('Enter')
        assert field.get_attribute('type') == 'password'


def request_code(page, address):
    fields = {'_token', 'email', 'mail_action'}
    if page.locator('#mail-domain').count():
        fields.add('email_domain')
        local, domain = address.split('@')
        assert page.input_value('#mail-domain') == 'stu.xmu.edu.cn'
        page.fill('#mail-address', local)
        if domain != 'stu.xmu.edu.cn':
            page.fill('#mail-domain', domain)
    else:
        page.fill('#mail-address', address)
        page.fill('#new-password', secrets.token_urlsafe(18))
        page.fill('#repeat-password', secrets.token_urlsafe(18))
    page.fill('#mail-code', '001234')
    with page.expect_request(lambda request: request.method == 'POST' and request.url == page.url) as pending:
        visit_form(page, '#send-code')
    assert set(parse_qs(pending.value.post_data, keep_blank_values=True)) == fields
    assert page.locator('#send-code').is_disabled()
    assert page.locator('.xmu-code-status').is_visible()


def check_retry(page):
    button = page.locator('#send-code')
    assert button.is_disabled() and '秒后重发' in button.inner_text()
    remaining = int(button.get_attribute('data-retry-after'))
    assert 0 < remaining <= 60
    return remaining


def check_repeat_send(page):
    page.fill('#mail-address', 'repeat@example.invalid')
    # 在页面最后一层拦截，不实际发信。连续回车时第二次提交应已被取消。
    page.evaluate("""() => {
        window.attempts = [];
        window.addEventListener('submit', event => {
            window.attempts.push(event.defaultPrevented);
            event.preventDefault();
        });
    }""")
    page.keyboard.press('Enter')
    # 首屏图片等加载完成不代表离开后返回，不能解除发送中的防重。
    page.evaluate("window.dispatchEvent(new PageTransitionEvent('pageshow'))")
    page.keyboard.press('Enter')
    assert page.evaluate('window.attempts') == [False, True]
    page.evaluate("window.dispatchEvent(new PageTransitionEvent('pageshow', {persisted: true}))")
    assert page.locator('#send-code').evaluate(
        "button => !button.form.hasAttribute('aria-busy') && !button.classList.contains('loading')")
    page.keyboard.press('Enter')
    assert page.evaluate('window.attempts') == [False, True, False]
    page.reload()
    if not page.evaluate("window.navigation && 'sourceElement' in NavigateEvent.prototype"):
        return
    # 保持真实导航未完成，超过快速连击窗口后停止加载。中止信号到达后应立即解锁。
    held = []
    url = page.url
    page.route(url, held.append, times=1)
    page.fill('#mail-address', 'repeat@example.invalid')
    page.evaluate("""() => navigation.addEventListener('navigate', event => {
        window.submitSignal = event.signal;
        setTimeout(() => {
            window.busyWhileWaiting = document.querySelector('#send-code').form.hasAttribute('aria-busy');
            window.stop();
        }, 2200);
    }, {once: true})""")
    with page.expect_event('requestfailed', predicate=lambda r: r.url == url and r.method == 'POST'):
        page.keyboard.press('Enter')
    assert page.evaluate('window.busyWhileWaiting')
    # 部分 WebKit 版本取消了请求但未发出中止信号，仍需恢复表单。
    if not page.evaluate('window.submitSignal.aborted'):
        page.locator('#send-code:not(.loading)').wait_for()
    assert page.locator('#send-code').evaluate(
        "button => !button.form.hasAttribute('aria-busy') && !button.classList.contains('loading')")
    held[0].abort('aborted')
    page.reload()


def paste_code(page):
    # 复制时带上首尾空白或分组空格，完整的 6 位数字应替换之前的输入，保留前导零。
    field = page.locator('#mail-code')
    field.fill('9')
    field.evaluate(r"""el => {
        const data = new DataTransfer();
        data.setData('text/plain', ' 001 234\n');
        el.dispatchEvent(new ClipboardEvent('paste', {clipboardData: data, bubbles: true, cancelable: true}));
    }""")
    assert field.input_value() == '001234' and field.evaluate('el => el.checkValidity()')
    field.fill('')


def verify_registration(page, folder, address, *, retry=False):
    request_code(page, address)
    paste_code(page)
    code = receive(folder, address, '注册个人账号')
    if retry:
        remaining = check_retry(page)
        time.sleep(1.1)
        page.fill('#mail-code', str((int(code) + 1) % 1000000).zfill(6))
        visit_form(page, '#confirm-code', 422)
        assert not page.input_value('#mail-code') and check_retry(page) < remaining
        page.fill('#mail-domain', 'other.invalid')
        assert page.locator('#send-code').is_enabled()
        page.fill('#mail-domain', 'EXAMPLE.INVALID')
        check_retry(page)
        page.fill('#mail-domain', 'example.invalid')
    page.fill('#mail-code', code)
    visit_form(page, '#confirm-code')
    assert page.input_value('#reg-email') == address
    assert page.locator('#reg-email').get_attribute('readonly') is not None


def check_registration_expiry(page, root, folder, set_offset, *, same_address=True):
    """在使用模拟时钟的隔离实例中验证过期回退。set_offset 接收相对真实时间的秒数。"""
    suffix = secrets.token_hex(5)
    address = 'expiry' + suffix + '@example.invalid'
    page.goto(root + '/register')
    verify_registration(page, folder, address)
    verified = time.monotonic()
    password = secrets.token_urlsafe(18)
    draft = {'username': 'expiry' + suffix, 'college': '测试学院', 'grade': '2020'}
    private = {'password': password, 'confirm_password': password, 'student_number': '00' + suffix, 'full_name': '模拟选手'}
    for name, value in (draft | private).items():
        page.fill(f'main [name={name}]', value)
    page.select_option('[name=gender]', '其他')
    token = page.locator('main [name=_token]').input_value()
    try:
        set_offset(1801)
        visit_form(page, 'main form button[type=submit]')
        assert page.url == root + '/register' and '邮箱验证已过期' in page.inner_text('main [role=alert]')
        assert page.input_value('#mail-address') == address.split('@')[0]
        assert page.input_value('#mail-domain') == 'example.invalid' and not page.input_value('#mail-code')
        assert all(value not in page.content() for value in private.values())
        assert page.request.post(root + '/register/username', form={'username': draft['username'], '_token': token}).status == 403
        if same_address:
            # 若只有控制器使用模拟时钟，邮件服务仍会执行真实的 60 秒发码间隔。
            time.sleep(max(0, 61 - (time.monotonic() - verified)))
        else:
            address = 'other' + address
            page.fill('#mail-address', address)
        visit_form(page, '#send-code')
        page.fill('#mail-code', receive(folder, address, '注册个人账号', previous=int(same_address)))
        visit_form(page, '#confirm-code')
        assert page.input_value('#reg-email') == address
        for name, value in draft.items():
            assert page.input_value(f'main [name={name}]') == (value if same_address else '')
        for name in [*private, 'gender']:
            assert not page.input_value(f'main [name={name}]')
    finally:
        set_offset(0)


def username_check(page, taken, available):
    field = page.locator('#reg-username')
    message = page.locator('#username-error')
    endpoint = field.get_attribute('data-check')
    assert page.request.post(urljoin(page.url, endpoint), form={'username': taken}).status == 403
    with page.expect_response('**' + endpoint) as pending:
        field.fill(taken.upper())
    response = pending.value
    assert response.ok and response.json() == {'taken': True}
    assert set(parse_qs(response.request.post_data)) == {'username', '_token'}
    message.wait_for()
    assert field.evaluate('el => el === document.activeElement')
    assert field.get_attribute('aria-invalid') == 'true'
    assert message.inner_text() == '用户名已使用，请换一个。'
    layout(page)
    field.fill('ab')
    assert not message.is_visible() and not field.get_attribute('aria-invalid')
    with page.expect_response('**' + endpoint) as pending:
        field.fill(available)
        field.press('Tab')
    assert pending.value.json() == {'taken': False} and not message.is_visible()


def empty_teams(page, root):
    page.locator('.xmu-account summary').click()
    page.locator('#menuDefault a[href="/team/teams"]').click()
    page.wait_for_url(root + '/team/teams')
    panel = page.locator('main .ui.placeholder.segment')
    action = panel.get_by_role('link', name='创建队伍')
    action.wait_for()
    assert page.locator('main a[href="/register/team"]').count() == 1
    for width in (320, 768, 1440):
        page.set_viewport_size({'width': width, 'height': 860})
        assert panel.get_by_role('heading', name='暂未加入队伍').is_visible()
        box, button = panel.bounding_box(), action.bounding_box()
        assert abs(button['x'] + button['width'] / 2 - box['x'] - box['width'] / 2) < 2
    action.focus()
    page.keyboard.press('Enter')
    page.wait_for_url(root + '/register/team')
    assert page.locator('#team_name').is_visible()


def login(page, root, account, password, expected=200):
    page.goto(root + '/login?contests=1')
    page.fill('#username', account)
    page.fill('#inputPassword', password)
    visit_form(page, '#login', expected)
    if expected == 200:
        assert page.url == root + '/contests'
    else:
        assert page.locator('#error').is_visible() and not page.input_value('#inputPassword')


def check(browser, root, folder, legacy):
    def tab():
        page = browser.new_page(locale='zh-CN', viewport={'width': 390, 'height': 860})
        page.set_default_timeout(5000)
        return page

    def choose(page, code, password, confirmation=None):
        page.fill('#mail-code', code)
        page.fill('#new-password', password)
        page.fill('#repeat-password', confirmation or password)

    def blocked(page, form):
        response = page.request.post(page.url, form=form, max_redirects=0)
        assert response.status == 302 and response.headers['location'].endswith('/login')

    suffix = secrets.token_hex(5)
    name = 'solo' + suffix
    address = name + '+test@example.invalid'
    password, new, other = (secrets.token_urlsafe(18) for _ in range(3))
    # 先确认预置账号的找回邮件进入本地收件目录。
    r = tab()
    r.goto(root + '/login')
    r.locator('main .xmu-forgot').click()
    assert r.url == root + '/forgot-password'
    layout(r)
    reveal(r)
    check_repeat_send(r)
    blocked(r, {'email': legacy, 'mail_action': 'send'})
    previous = sum('重置密码' in text for text in mailbox(folder, legacy))
    request_code(r, legacy.upper())
    paste_code(r)
    notice = r.locator('.xmu-code-status').text_content()
    code = receive(folder, legacy, '重置密码', previous)
    choose(r, code, new, other)
    visit_form(r, '#confirm-code', 422)
    assert not r.input_value('#new-password') and not r.input_value('#mail-code')
    check_retry(r)
    choose(r, str((int(code) + 1) % 1000000).zfill(6), new)
    visit_form(r, '#confirm-code', 422)
    check_retry(r)

    p = tab()
    p.goto(root + '/')
    p.locator('#menuDefault a[href="/register"]').click()
    layout(p)
    blocked(p, {'email': address, 'username': name})
    assert p.request.post(root + '/register/username', form={'username': name}).status == 403
    assert not r.locator('#mail-domain').count()
    assert p.input_value('#mail-domain') == 'stu.xmu.edu.cn'
    for local, domain in [('', 'example.invalid'), ('bad', ''), ('a@b@c.invalid', 'example.invalid'),
                          (name, 'bad domain'), (name, 'a@b.invalid'), ('x' * 65, 'example.invalid')]:
        for action in ('send', 'confirm'):
            rejected = p.request.post(p.url, form={
                'email': local, 'email_domain': domain, '_token': p.locator('main [name=_token]').input_value(),
                'mail_action': action, 'code': '000000',
            })
            assert rejected.status == 422 and '请填写有效的邮箱地址' in rejected.text()
    verify_registration(p, folder, address, retry=True)
    username_check(p, 'xmu-solo', name)
    layout(p)
    reveal(p)
    assert p.input_value('#gender') == '' and not p.locator('#gender').evaluate('el => el.checkValidity()')
    assert p.locator('#gender option:not([hidden])').all_text_contents() == ['男', '女', '其他']
    now = datetime.now(timezone(timedelta(hours=8)))
    p.click('#grade')
    years = p.locator('#grade-options [role=option]').all_text_contents()
    assert years == [str(y) for y in range(now.year - (now.month < 6), 2017, -1)]
    p.locator('#grade').press('Escape')
    values = dict(username=name, email=address, password=password, confirm_password=password, full_name='模拟选手',
                  student_number='00' + name, grade='2017', college='测试学院', gender='其他',
                  _token=p.locator('main [name=_token]').input_value())
    wrong = values | {'email': 'another' + address}
    blocked(p, wrong)
    for field, value in values.items():
        if field not in ('email', 'gender', 'college', '_token'):
            p.locator(f'main [name={field}]').fill(value)
    p.select_option('[name=gender]', '其他')
    p.fill('#college', '信息')
    p.get_by_role('option', name='信息学院', exact=True).click()
    assert p.input_value('#college') == '信息学院'
    p.fill('#college', values['college'])
    p.locator('#college').press('Tab')
    visit_form(p, 'main form button[type=submit]')
    assert p.url == root + '/contests'
    assert '注册成功，请登录' not in p.inner_text('body')
    p.goto(root + '/team/profile')
    assert p.input_value('[name=grade]') == values['grade']
    assert p.input_value('[name=college]') == values['college']
    assert p.locator('main a[href="/account/email"]').inner_text() == '修改邮箱'
    assert p.locator('#xmu-gender option:not([hidden])').all_text_contents() == ['男', '女', '其他']
    p.click('#xmu-grade')
    assert p.locator('#xmu-grade-options [role=option]').all_text_contents() == years
    p.locator('#xmu-grade').press('Escape')
    p.goto(root + '/contests')
    p.reload()
    assert p.url == root + '/contests'
    before = p
    owner = tab()
    login(owner, root, name, password)
    empty_teams(owner, root)
    team = tab()
    team.goto(root + '/register/team')
    assert team.url == root + '/login?team=1'
    reveal(team)
    team.fill('#username', address)
    team.fill('#inputPassword', password)
    visit_form(team, '#login')
    assert team.locator('#team_name').is_visible()
    username_check(team, name, 'team' + suffix)
    reveal(team)
    layout(team)

    choose(r, code, new)
    with r.expect_navigation() as navigation:
        r.locator('#repeat-password').press('Enter')
    assert navigation.value.ok
    assert r.url == root + '/login'
    login(r, root, legacy, new)
    replay = tab()
    replay.goto(root + '/forgot-password')
    replay.fill('#mail-address', legacy)
    choose(replay, code, other)
    visit_form(replay, '#confirm-code', 422)
    assert replay.locator('#send-code').is_enabled()
    missing = 'none' + suffix + '@example.invalid'
    request_code(replay, missing)
    assert replay.locator('.xmu-code-status').text_content() == notice
    assert not list(mailbox(folder, missing))
    assert not any(new in body for body in mailbox(folder, legacy))

    # 注册与找回复用邮箱发送额度，须等冷却结束。
    changed = tab()
    changed.goto(root + '/forgot-password')
    changed.fill('#mail-address', address)
    visit_form(changed, '#send-code', 422)
    assert '频繁' in changed.inner_text('main')
    time.sleep(61)
    request_code(changed, address)
    choose(changed, receive(folder, address, '重置密码'), other)
    visit_form(changed, '#confirm-code')
    for session in (before, owner, team):
        session.goto(root + '/contests')
        assert session.url == root + '/login'
    login(changed, root, name, password, 401)
    login(changed, root, address, other)

    updated = 'solo' + secrets.token_hex(5) + '+test@example.invalid'
    assert not changed.locator('.xmu-account a[href="/account/email"]').count()
    changed.locator('.xmu-account summary').click()
    changed.locator('#menuDefault a[href="/team/profile"]').click()
    profile = changed.locator('#xmu-profile-dialog')
    profile.locator('h2#xmu-profile-name').wait_for()
    assert not profile.locator('h1').count()
    profile.locator('[name=college]').fill('未保存的学院')
    with changed.expect_popup() as popup:
        profile.get_by_role('link', name='修改邮箱').click()
    assert profile.locator('[name=college]').input_value() == '未保存的学院'
    changed = popup.value
    changed.wait_for_url(root + '/account/email')
    assert address.lower() not in changed.inner_text('main').lower()
    assert changed.input_value('#mail-domain') == 'stu.xmu.edu.cn'
    layout(changed)
    resend = dict(_token=changed.locator('main [name=_token]').input_value(), email=updated, mail_action='resend')
    denied = changed.request.post(changed.url, form=resend)
    assert denied.status == 422 and '重新输入当前密码' in denied.text()
    assert not list(mailbox(folder, updated))
    for secret, status in [(password, 422), (other, 200)]:
        changed.fill('#mail-address', updated)
        assert changed.input_value('#mail-address') == updated.split('@')[0]
        assert changed.input_value('#mail-domain') == 'example.invalid'
        changed.fill('#current-password', secret)
        visit_form(changed, 'button[value=send]', status)
    assert changed.locator('#mail-address').is_editable() is False
    assert changed.locator('#send-code').is_disabled()
    assert not changed.locator('#current-password').count()
    paste_code(changed)
    assert address.lower() not in changed.inner_html('main').lower() and not urlsplit(changed.url).query
    layout(changed)
    limited = changed.request.post(changed.url, form=resend)
    assert limited.status == 422 and '频繁' in limited.text()
    assert 'no-store' in limited.headers['cache-control']
    assert changed.request.post(changed.url, form=resend | {'_token': ''}).status == 403
    wrong_address = 'other' + updated
    denied = changed.request.post(changed.url, form=resend | {'email': wrong_address})
    assert denied.status == 422 and '重新输入当前密码' in denied.text()
    assert not list(mailbox(folder, wrong_address))
    sibling = tab()
    login(sibling, root, name, other)
    sibling.goto(changed.url)
    denied = sibling.request.post(sibling.url, form=resend | {'_token': sibling.locator('main [name=_token]').input_value()})
    assert denied.status == 422 and '重新输入当前密码' in denied.text()
    sibling.close()
    token = receive(folder, updated, '修改邮箱')
    changed.fill('#mail-code', str((int(token) + 1) % 1000000).zfill(6))
    visit_form(changed, 'button[value=confirm]', 422)
    assert not changed.input_value('#mail-code')
    assert changed.locator('#send-code').is_disabled()
    changed.locator('#send-code:enabled').wait_for(timeout=65000)
    with changed.expect_request(lambda request: request.method == 'POST' and request.url == changed.url) as pending:
        visit_form(changed, '#send-code')
    assert set(parse_qs(pending.value.post_data)) == {'_token', 'email', 'mail_action'}
    assert changed.locator('#send-code').is_disabled()
    assert changed.input_value('#mail-address') == updated and not urlsplit(changed.url).query
    latest = receive(folder, updated, '修改邮箱', previous=1)
    if token != latest:
        changed.fill('#mail-code', token)
        visit_form(changed, 'button[value=confirm]', 422)
    changed.fill('#mail-code', latest)
    visit_form(changed, 'button[value=confirm]')
    assert '邮箱已修改' in changed.inner_text('main')
    assert changed.locator('main a[href="/team/profile"]').is_visible()
    assert updated.lower() not in changed.inner_html('main').lower()
    login(tab(), root, address, other, 401)
    login(tab(), root, updated.upper(), other)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True)
    parser.add_argument('--maildir', required=True, type=Path)
    parser.add_argument('--legacy-email', required=True, help='隔离库预置选手绑定的模拟邮箱')
    args = parser.parse_args()
    url = urlsplit(args.isolated_url)
    if url.hostname != '127.0.0.1' or not url.port or url.port in (80, 3188, 8080):
        parser.error('请指定独立的本机测试端口。')
    if not args.legacy_email.endswith('@example.invalid') or not args.maildir.is_dir():
        parser.error('只可使用本机模拟邮箱。')
    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        check(browser, args.isolated_url.rstrip('/'), args.maildir, args.legacy_email)
        browser.close()
    print('邮箱注册、两种登录、修改邮箱、老账号找回、验证码单次使用和旧会话失效检查通过。')
