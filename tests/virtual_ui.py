"""检查隔离实例中选手的虚拟赛。默认仅打开已有场次，不提交代码。"""
import argparse
import re
from datetime import datetime
from getpass import getpass
from urllib.parse import urlsplit
from zoneinfo import ZoneInfo

from playwright.sync_api import expect, sync_playwright

from preview import check_contest_ui


def check_source_picker(form):
    picker = form.locator('#submit_problem_code')
    language = form.locator('#submit_problem_language')
    entry = form.locator('#submit_problem_entry_point')

    multiple = picker.evaluate('input => input.multiple')

    def select_file(name, *extra):
        names = [name, *extra] if multiple else [name]
        picker.set_input_files([{'name': item, 'mimeType': 'text/plain', 'buffer': b'// demo'} for item in names])

    # 文件名完整显示，包括不允许上传的字符，不能撑宽弹窗。
    details = form.locator('#files_selected')
    if details.count():
        select_file('X<M>U.cpp')
        assert details.locator('.filename').text_content() == 'X<M>U.cpp'
        select_file('a' * 240 + '.cpp')
        assert details.evaluate('el => el.scrollWidth <= el.clientWidth + 1')
        picker.set_input_files([])
        assert details.is_hidden()
        language.select_option('')

    if not language.locator('option[value=kt][data-entry="1"]').count():
        return
    select_file('demo.cpp')
    select_file('first.kt')
    assert language.input_value() == 'kt'
    assert entry.is_visible() and entry.input_value() == 'FirstKt'
    select_file('_under.kt')
    assert entry.input_value() == '_underKt'
    select_file('5number.kt')
    assert entry.input_value() == '_5numberKt'
    select_file('next-task-code.kt')
    assert entry.input_value() == 'Next_task_codeKt'
    entry.fill('CustomKt')
    select_file('final.kt')
    assert entry.input_value() == 'CustomKt'
    language.select_option('')
    assert entry.is_hidden() and not entry.evaluate('el => el.required')
    language.select_option('kt')
    assert entry.input_value() == 'FinalKt'
    can_paste = form.locator('#xmu-paste-mode').count()
    if can_paste:
        form.locator('[for=xmu-paste-mode]').click()
        form.locator('#xmu-paste').fill('// test')
        assert entry.input_value() == 'MainKt'
        entry.fill('PasteKt')
        form.locator('[for=xmu-file-mode]').click()
        assert entry.input_value() == 'FinalKt'
        form.locator('[for=xmu-paste-mode]').click()
        assert entry.input_value() == 'PasteKt'
        form.locator('[for=xmu-file-mode]').click()

    # 手填的主类恰好与新文件的推断值一致时，切换来源、重排文件后仍保留手填值。
    select_file('helper.kt', 'Main.kt')
    assert entry.input_value() == 'HelperKt'
    if can_paste:
        entry.fill('MainKt')
    select_file('Main.kt', 'helper.kt')
    assert entry.input_value() == 'MainKt'
    if can_paste:
        form.locator('[for=xmu-paste-mode]').click()
        assert entry.input_value() == 'PasteKt'
        form.locator('[for=xmu-file-mode]').click()
    else:
        entry.fill('OtherKt')
        entry.fill('MainKt')
    select_file('helper.kt', 'Main.kt')
    assert entry.input_value() == 'MainKt'
    entry.fill('')
    select_file('final.kt')
    assert entry.input_value() == 'FinalKt'


def check_practice_receipt(page, form, *, modal=False):
    """只模拟补题回执。修改草稿时，原提交的详情不能带走当前页面。"""
    assert form.get_attribute('autocomplete') == 'off'
    endpoint = form.evaluate('f => f.action')
    send = form.locator('button[type=submit]')
    paste = form.locator('#xmu-paste')
    receipt = form.locator('[data-xmu-submit-result] a')
    error = form.locator('[data-xmu-submit-error]')
    pending = []

    def intercept(route):
        if route.request.method == 'POST':
            pending.append(route)
        else:
            route.continue_()

    def accept(dialog):
        assert dialog.type == 'confirm'
        dialog.accept()

    def submit():
        with page.expect_request(endpoint):
            send.click()
        expect(send).to_be_disabled()
        assert len(pending) == 1
        return pending.pop()

    page.on('dialog', accept)
    page.route('**/*', intercept)
    try:
        language = form.locator('#submit_problem_language')
        if not language.input_value():
            language.select_option(index=1)
        form.locator('[for=xmu-paste-mode]').click()
        paste.fill('first')
        submit().fulfill(status=422, json={'error': '模拟校验错误'})
        expect(error).to_contain_text('模拟校验错误')
        paste.fill('second')
        assert error.is_hidden()
        route = submit()
        # WebKit 的拦截接口省略 multipart 文件内容，在浏览器内核对同一份 File。
        if page.context.browser.browser_type.name == 'webkit':
            assert form.locator('#submit_problem_code').evaluate('el => el.files[0].text()') == 'second'
        else:
            assert b'second' in route.request.post_data_buffer
        if modal:
            # 关闭弹窗会从页面移除整张表单，回执必须留在题单上。
            page.locator('.modal.show .modal-footer [data-bs-dismiss]').click()
            expect(page.locator('.modal form')).to_have_count(0)
            expect(page.locator('[data-xmu-submit-waiting]')).to_be_visible()
            expect(page.locator('[data-xmu-submit-waiting]')).to_be_in_viewport()
            previous = page.url
            route.fulfill(json={'detailUrl': '#mock-submission'})
            link = page.locator('[data-xmu-submit-result] a')
            expect(link).to_be_visible()
            expect(link).to_be_in_viewport()
            page.keyboard.press('Tab')
            expect(link).to_be_focused()
            assert page.url == previous and link.get_attribute('href') == '#mock-submission'
            assert not page.locator('[data-xmu-submit-waiting]').count()
            return
        paste.fill('third')
        previous = page.url
        route.fulfill(json={'detailUrl': '#mock-submission'})
        expect(receipt).to_be_visible()
        assert receipt.get_attribute('href') == '#mock-submission' and receipt.get_attribute('target') == '_blank'
        assert page.url == previous and paste.input_value() == 'third' and send.is_enabled()
        form.locator('[for=xmu-file-mode]').click()
    finally:
        page.unroute('**/*', intercept)
        page.remove_listener('dialog', accept)


def check_auto_problem(form):
    problem = form.locator('#submit_problem_problem')
    language = form.locator('#submit_problem_language')
    picker = form.locator('#submit_problem_code')
    options = problem.locator('option:not([value=""])')
    first, second = [options.nth(i).get_attribute('value') for i in (0, 1)]

    def choose(index, suffix='.cpp'):
        name = options.nth(index).inner_text().split(' - ', 1)[0].lower() + suffix
        picker.set_input_files({'name': name, 'mimeType': 'text/plain', 'buffer': b'// demo'})

    choose(0)
    assert problem.input_value() == first
    choose(1, '.unknown')
    assert problem.input_value() == second and not language.input_value()
    choose(1)
    assert problem.input_value() == second
    # 明确改选后再选回自动识别值，仍算手动选择。
    problem.select_option(first)
    problem.select_option(second)
    detected = language.input_value()
    language.select_option(index=1)
    if detected:
        language.select_option(detected)
    selected = language.input_value()
    choose(0, '.unknown')
    assert problem.input_value() == second and language.input_value() == selected


def check_board_refresh(page):
    def refresh():
        page.evaluate("""async () => {
            const response = await fetch(location.href, {headers: {'X-Requested-With': 'XMLHttpRequest'}});
            if (!response.ok) throw Error('榜单刷新失败');
            processAjaxResponse({getResponseHeader: name => response.headers.get(name)}, await response.text());
        }""")

    # 很宽的榜单在大屏上也只能在表格内横滚，局部刷新后恢复原来的表格。
    table = page.locator('.desktop-scoreboard').first
    assert table.evaluate("""table => {
        for (const row of table.rows) {
            for (let i = 0; i < 24; ++i) row.append(row.lastElementChild.cloneNode(true));
        }
        const box = table.parentElement;
        return box.scrollWidth > box.clientWidth && document.documentElement.scrollWidth <= innerWidth;
    }""")
    refresh()
    assert page.locator('.mobile-scoreboard .scoreheader').first.evaluate("el => el.style.fontSize === '75%'")
    page.set_viewport_size({'width': 768, 'height': 640})
    assert table.locator('.scoretn .forceWidth').first.evaluate('el => el.clientWidth >= 60')
    heading = table.locator('.scoreheader a').last
    heading.focus()
    left = table.evaluate('el => {el.parentElement.scrollLeft = 64; return el.parentElement.scrollLeft}')
    refresh()
    assert table.evaluate('el => el.parentElement.scrollLeft') == left
    assert heading.evaluate('a => document.activeElement === a')
    page.set_viewport_size({'width': 320, 'height': 568})
    details = page.locator('.xmu-grid button[aria-controls]').first
    if details.count():
        details.press('Enter')
        page.locator('.xmu-attempts.show').first.wait_for()
        refresh()
        assert details.evaluate("el => el === document.activeElement && el.ariaExpanded === 'true'")
        assert page.locator('.xmu-attempts.show').first.is_visible()
        details.press('Enter')
    assert page.locator('.mobile-scoreboard .xmu-grid').first.evaluate("""grid => {
        const cells = grid.querySelectorAll(':scope > :not(.xmu-attempts)');
        for (const el of cells) el.textContent = 'Q03';
        return [...cells].every(el => el.offsetWidth >= 24 && el.scrollWidth <= el.clientWidth + 1);
    }""")
    if page.locator('#filter-toggle').count():
        # 只有组别时，模拟同时提供学校、国家和组别三组筛选的长选项。
        page.locator('.filterbox .row').evaluate("""row => {
            while (row.childElementCount < 3) {
                const col = row.firstElementChild.cloneNode(true);
                const select = col.querySelector('select');
                select.id = select.name = 'test-filter-' + row.childElementCount;
                col.querySelector('label').htmlFor = select.id;
                select.options[0].textContent = 'University'.repeat(6);
                row.append(col);
            }
        }""")
        page.locator('#filter-toggle').click()
        select = page.locator('.filterbox select').first
        select.focus()
        selected = select.select_option(index=0)
        refresh()
        assert select.evaluate('el => el === document.activeElement') and select.input_value() == selected[0]
        for width, height in [(320, 568), (660, 320), (768, 600)]:
            page.set_viewport_size({'width': width, 'height': height})
            # 等待 Bootstrap 根据横竖屏切换重新定位菜单。
            page.wait_for_function("""el => {
                const box = el.getBoundingClientRect();
                const menu = el.closest('.dropdown-menu');
                return box.top >= 0 && box.bottom <= innerHeight && menu.scrollWidth <= menu.clientWidth + 1;
            }""", arg=page.locator('.filterbox [name=filter]').element_handle(), timeout=2000)
        page.keyboard.press('Escape')
        assert not select.is_visible()
    page.set_viewport_size({'width': 1440, 'height': 900})


def start_virtual(page, root, cid):
    """仅在调用者指定的隔离场次中验证确认后立即计时。"""
    path = f'/team/virtual/{cid}'
    assert page.goto(root + '/p').ok
    form = page.locator(f'form[action="{path}/start"]')
    assert form.get_attribute('method').lower() == 'post'
    assert not page.locator('a[href$="/setup"], [name=start_mode], [name=start_time]').count()
    assert page.request.get(root + path + '/setup').url == root + '/p'
    assert page.request.post(root + path + '/start', form={'_token': 'invalid'}).status == 403
    token = form.locator('[name=_token]').input_value()
    assert page.request.post(root + path + '/start', form={'_token': token}).url == root + '/p'
    trigger = page.locator(f'[commandfor="virtual-confirm-{cid}"]')
    dialog = page.locator(f'#virtual-confirm-{cid}')
    assert trigger.is_visible() and not dialog.is_visible()
    trigger.press('Enter')
    assert dialog.is_visible() and dialog.locator('h2').evaluate('e => e === document.activeElement')
    assert dialog.get_by_role('heading', name=re.compile('^开始虚拟参赛')).is_visible()
    title = trigger.get_attribute('aria-label').split('，', 1)[1]
    assert dialog.locator('h2').evaluate('el => el.lastChild.textContent.trim()') == title
    assert dialog.get_by_role('button', name='取消').evaluate('el => el.offsetWidth > 1 && el.offsetHeight >= 38')
    assert dialog.locator('dt').all_inner_texts() == ['赛制', '时长']
    assert dialog.locator('dd').first.inner_text() == 'ICPC'
    assert re.fullmatch(r'\d+:[0-5]\d(?::[0-5]\d)?', dialog.locator('dd').last.inner_text())
    page.keyboard.press('Enter')
    assert dialog.is_visible()
    page.keyboard.press('Escape')
    assert not dialog.is_visible() and trigger.evaluate('e => e === document.activeElement')
    # 矮屏上入口和弹出的「开始」可能重叠，模拟落在同一坐标的第二下。
    assert trigger.evaluate('''button => {
        const init = {bubbles: true, cancelable: true, clientX: 200, clientY: 210, detail: 1};
        button.dispatchEvent(new MouseEvent('click', init));
        const dialog = document.getElementById(button.getAttribute('commandfor'));
        const start = dialog.querySelector('button[name=confirm]');
        return dialog.open && !start.dispatchEvent(new MouseEvent('click', {...init, detail: 2}));
    }''')
    page.mouse.click(5, 5)
    assert not dialog.is_visible()
    trigger.click()
    dialog.get_by_role('button', name='取消').press('Enter')
    assert not dialog.is_visible() and trigger.evaluate('e => e === document.activeElement')
    assert page.request.get(root + path + '/setup').url == root + '/p'
    trigger.click()
    with page.expect_response(root + path + '/start') as response:
        dialog.get_by_role('button', name='开始', exact=True).press('Enter')
    assert response.value.status == 303
    page.wait_for_url(root + path)
    page.locator('.problem-list .card').first.wait_for()
    times = page.evaluate('[starttime, endtime]')
    repeated = page.request.post(root + path + '/start', form={'_token': token, 'confirm': '1'})
    assert repeated.url == root + path
    assert page.reload().ok and page.evaluate('[starttime, endtime]') == times


def check_virtual(page, root):
    """测试账号需有可提交的虚拟赛，示例赛至少含两道带题面的题目。"""
    initial_size = page.viewport_size
    assert page.goto(root + '/p').ok
    entry = page.get_by_role('link', name='进入虚拟赛', exact=True)
    assert entry.count() == 1
    contest = entry.get_attribute('href')
    assert contest.startswith('/team/virtual/') and contest.rsplit('/', 1)[1].isdigit()
    # 场次题单和榜单必须使用虚拟赛时钟，不能把选手带到普通补题或原终榜。
    row = page.locator('.xmu-archive-list tbody tr').filter(has=entry)
    assert row.locator('.xmu-archive-actions a').first.get_attribute('href') == contest + '/board'
    title = row.locator('a.xmu-problem-link')
    library = '/p/contest/' + contest.rsplit('/', 1)[1]
    assert title.get_attribute('href') == library
    title.press('Enter')
    page.wait_for_url(root + library)
    assert not page.locator('main a[href^="/practice/"]').count()
    assert page.locator('main a.xmu-problem-link').first.get_attribute('href').startswith(contest + '/problem/')
    page.get_by_role('link', name='榜单', exact=True).click()
    page.wait_for_url(root + contest + '/board')
    assert page.locator('#menuDefault a[data-ajax-modal]').get_attribute('href') == contest + '/submit'
    page.get_by_role('link', name='Back', exact=True).click()
    page.wait_for_url(root + '/p')
    entry.press('Enter')
    page.wait_for_url(root + contest)
    menu = page.locator('#menuDefault')
    clock = page.locator('#timeleft')
    cards = page.locator('.problem-list .card')
    submit_button = 'a.btn-success[data-ajax-modal-after="initSubmitModal"]'
    statement_link = '.xmu-problem-files a:has-text("statement")'
    ready = cards.filter(has=page.locator(submit_button)).filter(has=page.locator(statement_link))

    def check_nav(active, current=page):
        check_contest_ui(current)
        header = current.locator('.xmu-dj-header')
        nav = header.locator('#menuDefault')
        timer = header.locator('#timeleft')
        assert 'XMU' in header.locator('.navbar-brand').inner_text() and '虚拟赛' not in header.inner_text()
        assert not current.locator('.xmu-vp-badge, [data-current-contest], #menuDefault[data-update-url]').count()
        assert nav.locator('.nav-link.active').inner_text().strip() == active
        # 从榜单打开题面后，顶栏和题面上的 Submit 都应预选当前题。
        path = urlsplit(current.url).path
        submit = path.replace('/problem/', '/submit/') if '/problem/' in path else contest + '/submit'
        assert nav.locator('a[data-ajax-modal]').get_attribute('href') == submit
        assert nav.get_by_role('link', name='Back').get_attribute('href') == '/p'
        assert timer.is_visible() and ':' in timer.inner_text()
        assert current.locator('[data-progress-bar] [role=progressbar]').count() == 1

    page.set_viewport_size({'width': 1440, 'height': 900})
    check_nav('Problemset')
    # Chromium 无头模式可能禁用往返缓存，显式触发同一登录状态下的离开和恢复。
    assert page.evaluate("""() => {
        dispatchEvent(new PageTransitionEvent('pagehide', {persisted: true}));
        const hidden = document.body.style.visibility === 'hidden';
        dispatchEvent(new PageTransitionEvent('pageshow', {persisted: true}));
        return hidden && getComputedStyle(document.body).visibility === 'visible';
    }""")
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
        assert form.get_attribute('autocomplete') == 'off'
        problem = form.locator('#submit_problem_problem[name=problem_id]')
        assert problem.input_value() == pid
        assert problem.locator('option:checked').inner_text().startswith(letter + separator)
        assert form.locator('#submit_problem_language[name=language]').is_visible()
        assert form.locator('#submit_problem_code[type=file][name=file]').is_visible()
        assert not form.locator('[data-xmu-paste], .xmu-source-methods, [name=source_mode]').count()
        assert 'Paste code' not in form.inner_text()
        assert form.locator('[name=entry_point]').count() == 1
        assert form.locator('input[type=hidden][name=_token]').input_value()

    def check_modal(current, trigger):
        previous = current.url
        assert trigger.get_attribute('href') == action
        trigger.press('Enter')
        modal = current.locator('.modal.show')
        modal.locator('form').wait_for()
        current.locator('.modal.show:focus-within').wait_for()
        assert modal.locator('.modal-title').inner_text().strip() == 'Submit'
        check_form(modal.locator('form'), ' - ')
        check_source_picker(modal.locator('form'))
        assert modal.locator('#submit_problem_problem').input_value() == pid
        assert modal.evaluate('el => el.scrollWidth <= el.clientWidth + 1')
        modal.locator('#submit_problem_language').press('Escape')
        current.locator('.modal').wait_for(state='hidden')
        assert current.url == previous

    check_modal(page, link)
    assert page.url == root + contest
    page.set_viewport_size({'width': 1440, 'height': 900})
    # 网页弹窗和整页一致，已发布的命令行客户端仍能识别原字段和题号。
    assert page.goto(root + action).ok
    check_form(page.locator('.submitform form'), ' - ')
    client_form = page.request.get(root + action, headers={'User-Agent': 'XMUOJ-Submit/test'})
    assert client_form.ok and f'value="{pid}" selected="selected">{letter}. ' in client_form.text()
    # 补题与虚拟赛共用入口点识别，补题还可以切换到粘贴模式。
    assert page.goto(root + action.replace('/virtual/', '/practice/')).ok
    check_source_picker(page.locator('.submitform form'))
    check_practice_receipt(page, page.locator('.submitform form'))
    assert page.goto(root + contest.replace('/team/virtual/', '/practice/') + '/upsolve').ok
    page.set_viewport_size({'width': 568, 'height': 240})
    page.locator(submit_button).first.press('Enter')
    modal_form = page.locator('.modal.show form')
    modal_form.wait_for()
    check_practice_receipt(page, modal_form, modal=True)
    page.set_viewport_size({'width': 1440, 'height': 900})
    assert page.goto(root + action.rsplit('/', 1)[0]).ok
    check_auto_problem(page.locator('.submitform form'))
    menu.get_by_role('link', name='Problemset').click()
    page.wait_for_url(root + contest)
    notices = cards.locator('a[href$="/clarifications"]')
    if notices.count():
        notices.first.press('Enter')
        listing = page.locator('.modal.show:focus-within')
        detail = listing.locator('a[href*="/clarification/"]').first
        detail.wait_for()
        assert detail.get_attribute('href').startswith(contest + '/clarification/')
        detail.press('Enter')
        page.locator('.modal.show:focus-within .clarificationform').wait_for()
        assert page.locator('.modal-backdrop').count() == 1
        assert not page.locator('.modal.show form, #clarification-reply-button').count()
        page.keyboard.press('Escape')
        page.locator('.modal-backdrop').wait_for(state='hidden')
    # 题卡打开独立题面，榜单的题号打开带导航、切题和提交入口的比赛题面。
    statement = ready.first.locator(statement_link)
    first_pid = ready.first.locator(submit_button).get_attribute('href').rsplit('/', 1)[1]
    first_path = contest + '/problem/' + first_pid
    second_path = contest + '/problem/' + pid
    assert statement.get_attribute('href') == first_path + '?statement=1'
    statement.press('Enter')
    back = page.get_by_role('link', name='返回比赛', exact=True)
    back.wait_for()
    assert back.get_attribute('href') == contest and not page.locator('#menuDefault').count()
    assert page.title() == page.locator('header h1').inner_text().strip()
    assert page.locator('html[data-xmu-contest] header h1').evaluate(
        "el => parseFloat(getComputedStyle(el).fontSize) > 18")
    back.click()
    page.wait_for_url(root + contest)

    def check_section(label):
        if label == 'Home':
            assert page.locator('[data-flash-messages]').count() == 1
            assert not page.locator('#teamscoresummary .scorethisisme, .xmu-clarify').count()
            headings = page.locator('[data-ajax-refresh-target] h1.teamoverview')
            assert headings.all_inner_texts() == ['Submissions', 'Clarifications', 'Clarification Requests']
            assert headings.evaluate_all("""([left, right, requests]) =>
                left.getBoundingClientRect().left < right.getBoundingClientRect().left &&
                right.closest('.col') === requests.closest('.col')""")
        else:
            timer = page.locator('.card-header #contesttimer')
            assert timer.locator('.fa-clock').is_visible()
            times = re.findall(r'\b\d{1,2}:\d{2}(?::\d{2})?\b', timer.inner_text())
            assert len(times) == 2 and '–' in timer.inner_text()
            # 导航向上取整，榜单显示时间可能早一秒。两处均应采用本次虚拟赛时间。
            for text, seconds in zip(times, page.evaluate('[starttime, endtime]')):
                fmt = '%H:%M:%S' if text.count(':') == 2 else '%H:%M'
                assert text.zfill(8 if text.count(':') == 2 else 5) in {
                    datetime.fromtimestamp(seconds - delta, ZoneInfo('Asia/Shanghai')).strftime(fmt)
                    for delta in (0, 1)
                }

    for label, suffix, body in [('Home', '/records', 'h1.teamoverview'), ('Scoreboard', '/board', 'table.scoreboard')]:
        target = root + contest + suffix
        menu.get_by_role('link', name=label).click()
        page.wait_for_url(target)
        check_nav(label)
        check_section(label)
        page.wait_for_function('window.refreshEnabled')
        content = page.locator('[data-ajax-refresh-target]').locator(body).first
        content.wait_for()
        before = content.element_handle()
        # 只中断首轮局部刷新。恢复后在同一页面更新，不能一直挂着加载动画。
        page.set_viewport_size({'width': 320, 'height': 640})

        def interrupt(route):
            assert route.request.resource_type == 'xhr' and route.request.method == 'GET'
            if label == 'Home':
                route.abort('internetdisconnected')
            else:
                route.fulfill(status=503, body='')

        page.route(re.compile(re.escape(target) + r'(?:\?.*)?$'), interrupt, times=1)
        refreshed = page.wait_for_event('response', timeout=40000, predicate=lambda r:
                                        r.ok and r.request.resource_type == 'xhr' and r.url.split('?')[0] == target)
        assert refreshed.ok and 'no-store' in refreshed.headers['cache-control']
        page.wait_for_function('old => !old.isConnected', arg=before)
        assert not page.locator('.loading-indicator.ajax-loader').count()
        assert page.evaluate("""() => {
            const name = document.querySelector('.mobile-scoreboard .scoretn .forceWidth');
            if (!name) return true;
            const original = [...name.childNodes];
            name.textContent = 'W'.repeat(30);
            const fits = document.documentElement.scrollWidth <= innerWidth + 1;
            name.replaceChildren(...original);
            return fits;
        }""")
        page.set_viewport_size({'width': 1440, 'height': 900})
        content.wait_for()
        check_nav(label)
        check_section(label)
        assert page.url == target

    check_board_refresh(page)
    heading = page.locator(f'table.desktop-scoreboard .scoreheader a[href="{first_path}"]')
    with page.expect_popup() as opened:
        heading.press('Enter')
    problem = opened.value
    try:
        problem.set_viewport_size({'width': 1440, 'height': 900})
        problem.wait_for_url(root + first_path)
        check_nav('Problemset', problem)
        switcher = problem.get_by_role('group', name='Problems', exact=True)
        active = switcher.locator('a[aria-current=page]')
        assert active.get_attribute('href') == first_path
        switcher.locator(f'a[href="{second_path}"]').press('Enter')
        problem.wait_for_url(root + second_path)
        check_nav('Problemset', problem)
        assert active.get_attribute('href') == second_path
        assert problem.locator('main h1 .problem-badge').inner_text().strip() == letter
        check_modal(problem, problem.locator('main .card-header').locator(submit_button))
    finally:
        problem.close()
    assert page.url == root + contest + '/board'
    menu.get_by_role('link', name='Problemset').click()
    page.wait_for_url(root + contest)
    check_nav('Problemset')
    menu.get_by_role('link', name='Back').click()
    page.wait_for_url(root + '/p')
    if initial_size:
        page.set_viewport_size(initial_size)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True, help='已有虚拟参赛的隔离实例地址')
    parser.add_argument('--username', required=True, help='隔离实例测试账号')
    parser.add_argument('--start', type=int, metavar='CID', help='先在隔离实例中开始指定测试场次')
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
        if args.start is not None:
            start_virtual(page, root, args.start)
        check_virtual(page, root)
        browser.close()
    print('虚拟参赛导航、题单、题面、提交表单、提交记录和榜单检查通过。')
