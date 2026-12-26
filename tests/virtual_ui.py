"""检查隔离实例中已登录选手的进行中虚拟赛。仅打开已有场次，不预约或提交。"""
import argparse
from getpass import getpass
from urllib.parse import urlsplit

from playwright.sync_api import sync_playwright


def check_virtual(page, root):
    """测试账号需有可提交的虚拟赛，示例赛至少含两道带题面的题目。"""
    initial_size = page.viewport_size
    assert page.goto(root + '/contests').ok
    entry = page.get_by_role('link', name='进入虚拟赛', exact=True)
    assert entry.count() == 1
    contest = entry.get_attribute('href')
    assert contest.startswith('/team/virtual/') and contest.rsplit('/', 1)[1].isdigit()
    entry.press('Enter')
    page.wait_for_url(root + contest)
    menu = page.locator('#menuDefault')
    clock = page.locator('#timeleft')
    cards = page.locator('.problem-list .card')
    submit_button = 'a.btn-success[data-ajax-modal-after="initSubmitModal"]'
    ready = cards.filter(has=page.locator(submit_button))

    def check_nav(active):
        brand = page.locator('.xmu-dj-header .navbar-brand')
        assert 'XMU' in brand.inner_text() and '虚拟赛' not in page.locator('.xmu-dj-header').inner_text()
        assert not page.locator('.xmu-vp-badge, [data-current-contest], #menuDefault[data-update-url]').count()
        assert menu.locator('.nav-link.active').inner_text().strip() == active
        assert menu.locator('a[data-ajax-modal]').get_attribute('href') == contest + '/submit'
        assert menu.get_by_role('link', name='Back').get_attribute('href') == '/contests'
        assert clock.is_visible() and ':' in clock.inner_text()
        assert page.locator('[data-progress-bar] [role=progressbar]').count() == 1

    page.set_viewport_size({'width': 1440, 'height': 900})
    check_nav('Problemset')
    assert 'problems' in page.locator('h1.mt-4.text-center').inner_text()
    assert ready.count() >= 2
    assert cards.evaluate_all("""items => items.every(card =>
        card.querySelector('h2.card-title .problem-badge') && card.querySelector('h3.card-subtitle') &&
        card.querySelector('.text-center .xmu-problem-files'))""")
    assert not cards.locator('details.xmu-stats, .fa-chart-bar').count()
    stats = cards.locator('.problem-stats')
    if stats.count():
        assert stats.count() == 2 * cards.count()
        assert stats.first.locator('.problem-stats-item').first.is_visible()
    initial = clock.inner_text()
    page.wait_for_function("old => document.querySelector('#timeleft').innerText !== old", arg=initial)

    toggle = page.locator('.xmu-dj-header .navbar-toggler')
    for width, height, cols in [(1440, 900, 3), (768, 768, 2), (568, 260, 1), (320, 640, 1)]:
        page.set_viewport_size({'width': width, 'height': height})
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 1'), width
        # 原版统计直接居中显示，上游每个格子右侧留 3 px 间距。
        assert stats.evaluate_all("""rows => rows.every(row => {
            const box = row.getBoundingClientRect();
            const first = row.firstElementChild.getBoundingClientRect();
            const last = row.lastElementChild.getBoundingClientRect();
            return first.width > 0 && first.height > 0 &&
                Math.abs((first.left - box.left) - (box.right - last.right)) <= 4;
        })"""), width
        columns = cards.evaluate_all("""items => items.filter(el =>
            el.getBoundingClientRect().top === items[0].getBoundingClientRect().top).length""")
        assert columns == min(cards.count(), cols), width
        if width < 1200:
            assert toggle.is_visible() and clock.is_visible()
            toggle.press('Enter')
            page.locator('#menuDefault.collapse.show').wait_for()
            back = menu.get_by_role('link', name='Back')
            back.focus()
            assert back.evaluate('e => e.getBoundingClientRect().bottom <= innerHeight + 1'), width
            page.keyboard.press('Escape')
            menu.wait_for(state='hidden')
            assert toggle.evaluate("e => e === document.activeElement && e.getAttribute('aria-expanded') === 'false'")

    # 从非首题打开弹窗，防止默认选中第一项掩盖预选错误。
    card = ready.nth(1)
    letter = card.locator('h2 .problem-badge').inner_text().strip()
    link = card.locator(submit_button)
    action = link.get_attribute('href')
    pid = action.rsplit('/', 1)[1]
    assert pid.isdigit() and action == contest + '/submit/' + pid

    def check_form(form, separator):
        assert form.get_attribute('action') == action and form.get_attribute('method').lower() == 'post'
        problem = form.locator('#submit_problem_problem[name=problem_id]')
        assert problem.input_value() == pid
        assert problem.locator('option:checked').inner_text().startswith(letter + separator)
        assert form.locator('#submit_problem_language[name=language]').is_visible()
        assert form.locator('input[type=file][name=file]').is_visible()
        assert form.locator('[name=entry_point]').count() == 1
        assert form.locator('input[type=hidden][name=_token]').input_value()

    link.press('Enter')
    modal = page.locator('.modal.show')
    modal.locator('form').wait_for()
    assert modal.locator('.modal-title').inner_text().strip() == 'Submit'
    check_form(modal.locator('form'), ' - ')
    assert modal.evaluate('el => el.scrollWidth <= el.clientWidth + 1')
    page.locator('.modal.show:focus-within').wait_for()
    page.keyboard.press('Escape')
    page.locator('.modal').wait_for(state='hidden')
    assert page.url == root + contest
    page.set_viewport_size({'width': 1440, 'height': 900})
    # 普通 GET 仍可由命令行工具解析。保留虚拟赛字段名和题号分隔符。
    assert page.goto(root + action).ok
    check_form(page.locator('.submitform form'), '. ')
    menu.get_by_role('link', name='Problemset').click()
    page.wait_for_url(root + contest)
    statement = cards.locator('.xmu-problem-files a:has-text("statement")').first
    assert statement.get_attribute('href').startswith(contest + '/problem/')
    statement.press('Enter')
    page.get_by_role('link', name='返回比赛', exact=True).click()
    page.wait_for_url(root + contest)

    for label, suffix, body in [('Home', '/records', 'h1.teamoverview'), ('Scoreboard', '/board', 'table.scoreboard')]:
        target = root + contest + suffix
        menu.get_by_role('link', name=label).click()
        page.wait_for_url(target)
        check_nav(label)
        page.wait_for_function('window.refreshEnabled')
        content = page.locator('[data-ajax-refresh-target]').locator(body).first
        content.wait_for()
        before = content.element_handle()
        refreshed = page.wait_for_event('response', timeout=25000, predicate=lambda r:
                                        r.request.resource_type == 'xhr' and r.url.split('?')[0] == target)
        assert refreshed.ok and 'no-store' in refreshed.headers['cache-control']
        before.wait_for_element_state('hidden')
        content.wait_for()
        check_nav(label)
        assert page.url == target
    menu.get_by_role('link', name='Problemset').click()
    page.wait_for_url(root + contest)
    check_nav('Problemset')
    menu.get_by_role('link', name='Back').click()
    page.wait_for_url(root + '/contests')
    if initial_size:
        page.set_viewport_size(initial_size)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True, help='已有虚拟参赛的隔离实例地址')
    parser.add_argument('--username', required=True, help='隔离实例测试账号')
    args = parser.parse_args()
    root = args.isolated_url.rstrip('/')
    parsed = urlsplit(root)
    if parsed.hostname != '127.0.0.1' or parsed.port in (None, 3188) or parsed.scheme != 'http':
        parser.error('请使用本机隔离实例。')
    password = getpass('测试账号密码：')
    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        page = browser.new_page(locale='zh-CN')
        page.set_default_timeout(8000)
        page.goto(root + '/login?contests=1')
        page.fill('#username', args.username)
        page.fill('#inputPassword', password)
        page.click('#login')
        page.wait_for_url(root + '/contests')
        check_virtual(page, root)
        browser.close()
    print('虚拟参赛导航、题单、提交表单、提交记录和榜单检查通过。')
