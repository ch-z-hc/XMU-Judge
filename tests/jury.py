"""登录本机预览检查 Jury 菜单、列表和表单。只在页面上操作，不提交管理表单。"""
import argparse
from getpass import getpass

from playwright.sync_api import sync_playwright

from preview import check_ui


def check_overview_title(page):
    heading = page.locator('.xjury-content').get_by_role('heading', level=1)
    assert heading.count() == 1 and heading.text_content().strip(), page.url
    assert heading.evaluate("""h => [h, h.parentElement].some(node =>
        node.offsetWidth <= 1 && getComputedStyle(node).position === 'absolute')"""), page.url


def check_members(page, root):
    url = root + '/jury/xmu-members'
    roster = page.locator('.xjury-roster')

    def check_widths():
        for width in [1280, 768, 320, 390]:
            page.set_viewport_size({'width': width, 'height': 844})
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), width
            assert roster.locator('tbody :is(th, td):visible').evaluate_all(
                'cells => cells.every(el => el.scrollWidth <= el.clientWidth + 1)'), width

    assert roster.locator('h1').inner_text() == '绑定队员'
    check_widths()
    roster.get_by_role('link', name='创建队伍').press('Enter')
    page.wait_for_url(root + '/jury/teams/add?division=xmu-team')
    assert page.locator('#team_category option:checked').inner_text() == '团队组'
    page.goto(url)

    teams = roster.get_by_role('table', name='队伍名单')
    if teams.count():
        search = roster.get_by_role('searchbox')
        search.fill('不存在的队伍名称')
        assert teams.is_hidden() and roster.get_by_role('status').is_visible()
        search.fill('')
        first = teams.locator('tbody a').first
        name = first.inner_text()
        first.press('Enter')
        page.wait_for_url(url + '?teamId=*')
        assert name in roster.locator('h1').inner_text()
        if roster.locator('form').count():
            assert roster.locator('[name^="seat["]').count() == 3
            first_seat = roster.locator('#seat-1[required]')
            assert first_seat.is_visible()
            if first_seat.get_attribute('type') == 'checkbox':
                selected = first_seat.is_checked()
                first_seat.check()
                assert first_seat.evaluate('''el => {
                    const data = new FormData(el.form)
                    return data.get('seat[1]') === el.value && data.get('seat[2]') === '' && data.get('seat[3]') === ''
                }''')
                first_seat.set_checked(selected)
        else:
            assert roster.get_by_role('link', name='添加选手').is_visible()
        if roster.get_by_role('table', name='个人选手').count():
            extra = roster.locator('tbody [data-label="学院"]').first
            toggle = roster.get_by_role('switch', name='全部列')
            assert extra.is_hidden()
            toggle.press('Space')
            assert extra.is_visible()
            check_widths()
            toggle.press('Space')
            assert extra.is_hidden()
        check_widths()
        roster.get_by_role('link', name='全部队伍').press('Enter')
        page.wait_for_url(url)
    else:
        assert roster.get_by_text('暂无队伍').is_visible()
        assert not roster.locator('table:not(:has(tbody tr))').count()

    assert not roster.get_by_role('link', name='个人选手').count()
    page.goto(url + '?view=players')
    page.wait_for_url(root + '/jury/users?division=xmu-solo')
    assert page.title() == '人员管理'
    page.goto(url)


def check_awards(page, root):
    people = page.locator('.xjury-people-menu')
    people.locator('summary').press('Enter')
    people.get_by_role('link', name='赛季奖项').click()
    page.wait_for_url(root + '/jury/xmu-members/awards')
    check_overview_title(page)
    assert page.title() == '赛季奖项'
    assert people.locator('summary').inner_text().strip() == '人员'
    assert people.locator('summary').evaluate("""el =>
        getComputedStyle(el).borderBottomColor !== 'rgba(0, 0, 0, 0)'""")
    table = page.get_by_role('table', name='获奖队员')
    search = page.get_by_role('searchbox', name='搜索姓名')
    rows = table.locator('tbody tr:visible')
    total = rows.count()
    assert total
    for width in [320, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 844})
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), width
    member = rows.first.get_by_role('link').inner_text()
    counts = rows.first.locator('td').all_inner_texts()[:4]
    search.fill('不存在的参赛姓名')
    assert not rows.count() and page.get_by_text('未找到匹配的队员').is_visible()
    search.fill('')
    assert rows.count() == total
    search.fill(member)
    assert rows.count() and all(member in name for name in rows.locator('th').all_inner_texts())
    rows.first.get_by_role('link').press('Enter')
    page.wait_for_url(root + '/jury/xmu-members/awards?member=*')
    assert page.locator('.xjury-content h1').inner_text() == member
    assert page.locator('.xjury-content h1').evaluate('el => el.offsetWidth > 1')
    rows = page.locator('.xjury-award-details tbody tr')
    assert rows.count() and rows.locator('select').count() == rows.count()
    assert rows.locator('select option[value=""]').count() == rows.count()
    assert rows.locator('select option[value="0"]').count() == rows.count()
    assert all(member in team for team in rows.locator('td[data-label="队伍或个人"]').all_inner_texts())
    awards = rows.locator('td[data-label="奖项"]').all_inner_texts()
    assert counts[:3] == [str(awards.count(medal)) for medal in ['金牌', '银牌', '铜牌']]
    assert counts[3] == str(sum(award in ['国一', '国二', '国三'] for award in awards))
    for width in [1440, 768, 390, 320]:
        page.set_viewport_size({'width': width, 'height': 844})
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), width
        assert rows.locator('select').evaluate_all("""items =>
            items.every(item => item.getBoundingClientRect().right <= innerWidth)"""), width
    page.locator('.xjury-crumb a').press('Enter')
    page.wait_for_url(root + '/jury/xmu-members/awards')
    assert table.is_visible()
    page.set_viewport_size({'width': 390, 'height': 844})


def check_people_selection(table):
    # 仅核对链接，不提交删除。多账号共用一个参赛者时，参赛者 ID 必须去重。
    for kind, field in [('users', 'userId'), ('teams', 'teamId')]:
        assert table.evaluate("""(table, [kind, field]) => {
            const ids = new Set([...table.querySelectorAll('tbody input:checked')]
                .map(item => item.dataset[field]).filter(Boolean));
            const button = document.querySelector('#delete-selected-' + kind);
            if (!ids.size) return !button || !button.getClientRects().length;
            if (!button?.getClientRects().length) return false;
            const menu = document.querySelector('.xjury-people-add > summary');
            if (button.offsetHeight !== menu.offsetHeight || !button.classList.contains('btn-outline-danger')) return false;
            const url = new URL(button.href);
            const selected = url.searchParams.getAll('ids[]');
            return url.pathname === '/jury/' + kind + '/delete-multiple' &&
                selected.length === ids.size && new Set(selected).size === ids.size &&
                selected.every(id => ids.has(id));
        }""", [kind, field]), kind


def check_list(page, path):
    search = page.locator('#xjury-search')
    columns = page.get_by_role('switch', name='全部列', exact=True)
    tables = page.locator('[data-jury-table]')
    assert search.is_visible() and not page.locator('.table-wrapper .dt-search').count(), path
    assert page.locator('.xmu-list-search #xjury-search').count() == 1, path
    assert not search.get_attribute('placeholder').endswith(('…', '...')), path
    people = path == '/users'
    if people:
        assert tables.count() == 1
        headers = tables.locator('thead th').all_inner_texts()
        assert {'姓名', '学号', '学院'}.issubset(title.strip() for title in headers)
        assert not tables.locator('thead th', has_text='学校').count()
        assert tables.evaluate("""table => {
            const people = $(table).DataTable();
            return people.order().map(([index, dir]) => [people.column(index).header().textContent.trim(), dir]);
        }""") == [['角色', 'asc'], ['账号', 'asc']]
    if path == '/categories':
        assert not tables.locator('tbody tr[style*="background-color"]').count()
    assert tables.locator('tbody input[name="ids[]"]').evaluate_all("""boxes => boxes.every(box =>
        box.labels.length && !box.closest('a'))"""), path
    assert tables.locator('tbody tr:has(.xjury-name)').evaluate_all("""rows => rows.every(row =>
        row.querySelector('.xjury-name a[href]:not([tabindex="-1"])'))"""), path
    assert tables.locator('a[aria-label="查看题面"] i').evaluate_all("""icons => icons.every(icon =>
        getComputedStyle(icon, '::before').content !== 'none')"""), path

    # 窄屏只收起次要列。即使横向滚动完整的表格，搜索框仍留在原处。
    page.set_viewport_size({'width': 320, 'height': 820})
    if people:
        for group in ['个人组', '团队组']:
            match = tables.locator(f'tbody td[data-search*="{group}"]').first
            if match.count():
                search.fill(group)
                assert match.is_visible(), group
                search.fill('')
        assert tables.locator('tbody input[type="checkbox"]').evaluate_all("""boxes => boxes.every(box => {
            const row = box.closest('tr');
            const {userId, teamId} = box.dataset;
            return (userId || teamId) && box.labels.length &&
                (!userId || row.querySelector('a[href="/jury/users/' + userId + '"]')) &&
                (!teamId || row.querySelector('a[href="/jury/teams/' + teamId + '"]'));
        })""")
    wide = tables.locator('thead .xjury-wide-field').first
    wide.wait_for(state='detached')
    search.press('Tab')
    assert columns.evaluate("""input => input === document.activeElement &&
        getComputedStyle(input).outlineStyle !== 'none'"""), path
    columns.press('Space')
    assert columns.is_checked() and tables.locator('thead .xjury-extra').count(), path
    if people:
        assert tables.locator('td[title^="上次登录"], td[title="从未登录"]').count()
        assert not tables.locator('td[title^="logged in:"], td[title="no connections made"]').count()
    assert page.evaluate("""() => {
        const input = document.getElementById('xjury-search');
        const left = input.getBoundingClientRect().left;
        for (const box of document.querySelectorAll('.table-wrapper')) {
            box.scrollLeft = box.scrollWidth;
            if (input.getBoundingClientRect().left !== left) return false;
            box.scrollLeft = 0;
        }
        return document.documentElement.scrollWidth <= innerWidth;
    }"""), path
    columns.press('Space')
    assert not tables.locator('thead .xjury-extra, thead .xjury-wide-field').count(), path

    # 只变更本页的勾选状态，不触发删除或提交。
    selector = 'tbody input[type="checkbox"]' if people else 'tbody input[name="ids[]"]'
    table = tables.filter(has=page.locator(selector)).first
    remove = page.locator('#delete-selected-button')
    if table.count():
        rows = table.locator(selector)
        select_all = table.locator('.select-all')
        assert remove.is_hidden(), path
        rows.first.press('Space')
        if people:
            check_people_selection(table)
        else:
            assert remove.is_visible() and '（1）' in remove.inner_text(), path
        assert select_all.evaluate('box => box.indeterminate') == (rows.count() > 1), path
        select_all.check()
        assert tables.locator(selector + ':checked').count() == rows.count(), path
        if people:
            check_people_selection(table)

    search.fill('xmu-no-such-record-5acbdb07')
    assert tables.locator('tbody .dt-empty').count() == tables.count(), path
    assert not tables.locator('.select-all:enabled').count() and remove.is_hidden(), path
    search.press('Escape')
    assert not search.input_value() and not tables.locator(selector + ':checked').count(), path
    page.set_viewport_size({'width': 1920, 'height': 1080})
    if people:
        check_people_selection(tables)
    else:
        wide.wait_for()


def check_contest_menu(page):
    scope = page.locator('.xjury-current[data-current-contest]')
    if scope.locator('.xjury-single-contest').count():
        assert not scope.locator('details').count()
        assert scope.locator('a').count() == 1
        assert scope.locator('a').is_visible()
        return
    menu = page.locator('.xjury-current details.xmu-action-menu')
    if not menu.count():
        return
    assert menu.locator('.menu a').count() >= 2
    # 用长赛名撑开菜单，横屏时右边缘也应留在屏幕内。只改当前页面的文字。
    label = menu.locator('.menu a').first
    original = label.evaluate("a => a.textContent")
    label.evaluate("a => a.textContent = '长赛名'.repeat(18)")
    trigger = menu.locator('summary')
    trigger.press('Enter')
    menu.locator('.menu').wait_for()
    for width, height in [(568, 320), (390, 700), (320, 568)]:
        page.set_viewport_size({'width': width, 'height': height})
        page.wait_for_function("""panel => {
            const r = panel.getBoundingClientRect();
            return r.width > 0 && r.left >= 0 && r.right <= innerWidth &&
                r.top >= 0 && r.bottom <= innerHeight && panel.scrollWidth <= panel.clientWidth + 1;
        }""", arg=menu.locator('.menu').element_handle(), timeout=2000)
    page.keyboard.press('ArrowUp')
    assert menu.locator('.menu a:last-child:focus').count()
    page.keyboard.press('Escape')
    assert trigger.evaluate('el => el === document.activeElement && !el.parentElement.open')
    label.evaluate('(a, text) => a.textContent = text', original)


def check_clarification_preview(page):
    link = page.locator('a[href="/jury/clarifications/send"]')
    if not link.count():
        return
    link.first.click()
    message = page.locator('#jury_clarification_message')
    message.wait_for()
    assert message.evaluate("el => el.form.autocomplete === 'off'")
    pending = []

    def preview(route):
        pending.append(route)
        if len(pending) == 4:
            route.fulfill(status=503, body='')
        elif len(pending) == 2:
            route.fulfill(json={'html': '<p>新消息</p>'})

    # 仅在浏览器模拟预览。先返回后一次输入的预览，再让旧请求完成。
    page.route('**/markdown-preview', preview)
    try:
        with page.expect_request('**/markdown-preview'):
            message.fill('旧消息')
        message.dispatch_event('compositionstart')
        message.fill('xin')
        assert page.locator('#messagepreview').get_attribute('aria-busy') == 'true'
        page.wait_for_timeout(350)
        assert len(pending) == 1
        message.fill('新消息')
        message.dispatch_event('compositionend')
        page.locator('#messagepreview p').wait_for()
        assert len(pending) == 2
        pending[0].fulfill(json={'html': '<p>旧消息</p>'})
        page.wait_for_timeout(100)
        assert page.locator('#messagepreview').inner_text().strip() == '新消息'
        with page.expect_request('**/markdown-preview'):
            message.fill('慢请求')
        busy = page.locator('#messagepreview[aria-busy="true"]')
        busy.wait_for()
        assert '新消息' not in busy.inner_text()
        message.fill('请求失败')
        page.locator('#messagepreview', has_text='预览暂不可用').wait_for()
        assert not busy.count()
        pending[2].fulfill(json={'html': '<p>慢请求</p>'})
        assert message.input_value() == '请求失败'
        message.fill('')
        assert page.locator('#messagepreview').is_hidden()
        assert not busy.count()
    finally:
        page.unroute('**/markdown-preview', preview)


def check_views(page, visit):
    page.set_viewport_size({'width': 320, 'height': 568})
    for path in ['/submissions', '/clarifications']:
        visit(path)
        views = page.locator('.xjury-views')
        if path == '/clarifications' and not views.count():
            assert page.locator('.xjury-empty').is_visible()
            continue
        assert views.locator('a').evaluate_all("""links => links.length === 4 &&
            links.every(a => a.offsetTop === links[0].offsetTop && a.getBoundingClientRect().right <= innerWidth)"""), path
        assert views.locator('[aria-current="page"]').count() == 1, path
        assert page.locator('.xjury-attempts, .xjury-questions-list').evaluate_all('''tables =>
            tables.every(table => Array.from(table.rows).slice(1).every(row => {
                const key = row.cells[table.classList.contains('xjury-attempts') ? 6 : 5];
                const rect = key.getBoundingClientRect();
                const links = [...row.querySelectorAll('a[href]:not(.btn)')];
                const primary = links.filter(a => a.tabIndex >= 0);
                const actions = [...row.querySelectorAll('.btn')];
                return rect.width > 0 && rect.left >= 0 && rect.right <= innerWidth
                    && primary.length === 1 && primary[0].closest('td') === row.cells[0]
                    && links.every(a => a.href === primary[0].href)
                    && actions.every(a => a.tabIndex >= 0 && a.offsetWidth >= 48 && a.offsetHeight >= 34
                        && a.scrollWidth <= a.clientWidth + 1 && a.getAttribute('aria-label')?.includes(a.innerText.trim()));
            }))'''), path
        if path == '/clarifications':
            assert page.locator('.xjury-empty').count() <= 1
            assert page.locator('#newrequests, #oldrequests, #clarifications').count() == 3
            check_clarification_preview(page)
            continue
        check_contest_menu(page)
        toggle = page.locator('#filter-toggle')
        if toggle.get_attribute('aria-expanded') == 'false':
            toggle.press('Space')
        panel = page.locator('#filter-card.show')
        panel.wait_for()
        assert panel.locator('label[for]').all_inner_texts() == ['题目', '编程语言', '参赛分组', '选手或队伍', '评测结果']
        assert panel.locator('button').all_inner_texts() == ['应用筛选', '清空筛选']
        assert panel.locator('select[data-filter-field="result"] option').evaluate_all("""choices =>
            choices.some(option => option.value === 'wrong-answer' && option.text === '答案错误') &&
            choices.every(option => !['correct', 'compiler-error', 'timelimit'].includes(option.text))""")
        check_verify_labels(page)
        assert panel.locator('label[for]').evaluate_all("""labels =>
            new Set(labels.map(label => label.getBoundingClientRect().top)).size === 3""")
        assert panel.locator('label[for]').evaluate_all("""labels => labels.every(label => {
            const field = label.control;
            if (field.matches('input[type=checkbox], output')) return field.offsetWidth > 0;
            const search = field.nextElementSibling.querySelector('.select2-search__field');
            return label.id && search?.getAttribute('aria-labelledby') === label.id && search.offsetWidth > 0;
        })""")
        # 只在浏览器中选择和清除，不提交筛选表单。
        for checkbox in panel.locator('.xmu-only-option input').all():
            original = checkbox.is_checked()
            for _ in range(2):
                checkbox.press('Space')
                assert checkbox.evaluate('''el => {
                    const values = new FormData(el.form).getAll(el.name);
                    return el.checked ? values.length === 1 && values[0] === el.value : !values.length;
                }''')
            assert checkbox.is_checked() == original
        languages = panel.locator('select[name*="language_id"]')
        if languages.locator('option').count() >= 2:
            original = languages.evaluate('el => Array.from(el.selectedOptions, option => option.value)')
            languages.select_option(index=[0, 1])
            field = panel.locator('select[name*="language_id"] + .select2')
            assert field.locator('.select2-selection__choice').count() == 2
            field.locator('.select2-selection__choice__remove').first.click()
            page.keyboard.press('Escape')
            assert field.locator('.select2-selection__choice').count() == 1
            languages.select_option(value=original)
        toggle.press('Space')
        page.locator('#filter-card').wait_for(state='hidden')
        links = page.locator('table.submissions-table tbody a[href^="/jury/submissions/"]')
        if links.count():
            # 与自动刷新一样替换整段内容。认领按钮变化时，焦点回到原记录。
            assert page.evaluate('''() => {
                const box = document.querySelector('[data-ajax-refresh-target]');
                const link = box.querySelector('a.xjury-record');
                const row = link.closest('tr');
                const action = row.querySelector('a.btn');
                // 只有一条提交时，仍要留出一行以上的滚动距离供还原焦点位置。
                const spacer = document.createElement('div');
                spacer.style.height = '100vh';
                box.after(spacer);
                (action || link).focus();
                (action || link).scrollIntoView({block: 'center', behavior: 'instant'});
                const top = document.activeElement.getBoundingClientRect().top;
                window[box.dataset.ajaxRefreshBefore]();
                const next = row.cloneNode(true);
                next.querySelector('a.btn')?.setAttribute('href', '?changed');
                const extra = row.cloneNode(true);
                extra.querySelector('a.xjury-record').href = '?new';
                row.replaceWith(extra, next);
                window[box.dataset.ajaxRefreshAfter]();
                const restored = document.activeElement === next.querySelector('a.xjury-record')
                    && document.activeElement.href === link.href
                    && Math.abs(document.activeElement.getBoundingClientRect().top - top) <= 2;
                extra.remove();
                next.replaceWith(row);
                spacer.remove();
                return restored;
            }''')
            href = links.first.get_attribute('href')
            if href.split('?')[0].split('/')[-1].isdigit():
                visit(href.removeprefix('/jury'))
                check_submission_layout(page)
                page.set_viewport_size({'width': 320, 'height': 568})
    page.set_viewport_size({'width': 1920, 'height': 1080})


def check_verify_labels(page):
    assert page.locator('.xjury-verify input[name=comment]').evaluate_all("""inputs =>
        new Set(inputs.map(input => input.id)).size === inputs.length &&
        inputs.every(input => input.id && input.labels.length === 1 &&
            input.labels[0].form === input.form && input.labels[0].control === input &&
            (input.id !== 'comment' || input.form.querySelector('#post-to-icat')))""")


def check_submission_layout(page):
    assert page.locator('.xjury-submission-meta').is_visible()
    check_verify_labels(page)
    assert page.locator('.judging-table tbody tr').evaluate_all("""rows => rows.every(row => {
        const links = [...row.querySelectorAll('a')].filter(link => link.tabIndex >= 0);
        return links.length === 1 && links[0].getAttribute('aria-label') === '评测 ' + links[0].textContent;
    })""")
    assert not page.locator('.xjury-content pre.output_text:not([tabindex="0"])').count()
    assert page.locator('.xjury-content span[class^="compile-"]').evaluate_all("""nodes => nodes.every(node =>
        node.classList.contains('compile-' + (
            node.textContent.startsWith('成功') ? 'successful' : node.textContent.startsWith('失败') ? 'unsuccessful' : 'pending')))""")
    assert not page.locator('.xjury-submission-actions a > button').count()
    for width in [320, 390, 768, 1280]:
        page.set_viewport_size({'width': width, 'height': 800})
        assert page.evaluate('''() => {
            const controls = document.querySelectorAll(
                '.xjury-submission-head a, .xjury-submission-actions .btn, .xjury-verify input, .xjury-judging-result'
            )
            return document.documentElement.scrollWidth <= innerWidth && [...controls].every(el => {
                const r = el.getBoundingClientRect()
                return !r.width || (r.left >= 0 && r.right <= innerWidth + 1 && el.scrollWidth <= el.clientWidth + 1)
            })
        }'''), width


def check_testcases(page):
    table = page.locator('.testcases')
    row = table.locator('tbody').first
    edit = row.locator('[data-case-edit]')
    sample = row.locator('input[type=checkbox]')
    initially_checked = sample.is_checked()
    assert row.locator('.xjury-case-fields').is_hidden()
    assert not row.locator('a[href$="/move/up"]').count()
    assert not table.locator('tbody').last.locator('a[href$="/move/down"]').count()
    assert table.locator('code').first.is_hidden()
    page.locator('#show-checksums').check()
    assert table.locator('code').first.is_visible()
    edit.press('Enter')
    text = row.locator('textarea')
    # 模拟折叠的多行说明，撤销时不能把摘要或按钮文案写回表单。
    original = '第一行\n第二行\n第三行\n第四行'
    text.evaluate('(e, value) => e.defaultValue = value', original)
    text.fill('临时修改')
    sample.press('Space')
    selected = row.locator('input[type=file]').first
    selected.set_input_files({'name':'测试数据.in', 'mimeType':'text/plain', 'buffer':b'1\n'})
    edit.press('Space')
    assert row.locator('[data-case-status]').is_visible()
    edit.press('Enter')
    assert text.input_value() == '临时修改'
    for width in [320, 390, 768, 1024, 1440]:
        page.set_viewport_size({'width':width, 'height':700})
        assert table.evaluate("""t => document.body.scrollWidth <= innerWidth &&
            t.scrollWidth <= t.clientWidth + 1 && [...t.querySelectorAll('button, input, textarea')].every(el =>
                !el.offsetWidth || el.getBoundingClientRect().right <= innerWidth)"""), width
    row.locator('[data-case-undo]').press('Enter')
    assert row.locator('[data-case-status]').is_hidden()
    assert text.evaluate('e => new FormData(e.form).get(e.name)') == original
    assert sample.is_checked() == initially_checked and not selected.input_value()

    # 新测试点的输入输出需要成对出现，普通编辑无需新增文件。
    addition = page.locator('[data-new-case]')
    addition.locator('summary').press('Enter')
    source = addition.locator('#add_input')
    source.set_input_files({'name':'case.in', 'mimeType':'text/plain', 'buffer':b'1\n'})
    addition.locator('summary').press('Enter')
    assert not source.evaluate('e => e.form.reportValidity()')
    assert addition.locator('#add_output:focus').count() == 1
    addition.locator('.xmu-file-choice button:visible').click()
    assert source.evaluate('e => e.form.checkValidity()')


def check_languages(page, visit):
    tables = page.locator('.xjury-languages [data-jury-table]')
    if not tables.count():
        assert page.locator('.xjury-empty').is_visible()
        return
    search = page.locator('#xjury-search')
    assert search.is_visible() and not page.locator('.dt-search').count()
    assert page.locator('.xjury-list-header a[href$="/languages/add"]').is_visible()
    disabled = page.locator('details.xjury-languages')
    if disabled.count():
        was_open = disabled.evaluate('d => d.open')
        sample = disabled.locator('tbody td.xjury-name a').first.text_content().strip()
        search.fill(sample)
        assert disabled.evaluate('d => d.open')
        assert disabled.locator('tbody td.xjury-name a').first.is_visible()
        search.fill('')
        assert disabled.evaluate('d => d.open') == was_open
        if not was_open:
            disabled.locator('summary').press('Enter')
    search.fill('no-matching-language-123456789')
    assert page.locator('#xjury-no-languages').is_visible()
    search.fill('')
    assert not disabled.count() or disabled.evaluate('d => d.open')
    for width in [320, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 730})
        tables.locator('thead .xjury-wide-field').first.wait_for(state='detached' if width < 768 else 'attached')
        assert tables.evaluate_all("""tables => tables.every(t =>
            t.offsetWidth <= t.parentElement.closest('.table-wrapper').clientWidth + 1 &&
            [...t.tBodies[0].rows].every(row =>
                row.querySelector('form[method=post] input[role=switch][aria-label]') &&
                row.querySelector('a[aria-label="编辑语言"]') &&
                row.querySelector('a[aria-label="删除语言"]')))"""), width
    page.locator('#xjury-columns').check()
    assert tables.evaluate_all("ts => ts.every(t => t.querySelectorAll('thead th.xjury-extra').length === 3)")
    page.locator('#xjury-columns').uncheck()
    link = tables.locator('td.xjury-name a').first
    path = link.get_attribute('href')
    visit(path.removeprefix('/jury'))
    assert page.locator('.xjury-quick-item input[role=switch][aria-label]').count() == 3
    settings = page.locator('details.xjury-language-config')
    assert not settings.evaluate('d => d.open')
    settings.locator('summary').press('Enter')
    assert settings.locator('dl').is_visible()
    check_rejudge_dialog(page, 'language', path.split('/')[-1])
    page.set_viewport_size({'width': 390, 'height': 844})


def check_import_export(page):
    section = page.locator('.xjury-transfer')
    assert section.locator('> details[open]').get_attribute('id') == 'problemarchive'
    archive = section.locator('#problemarchive')
    assert 'submissions/accepted/' in archive.inner_text() and 'submissions/wrong_answer/' in archive.inner_text()
    contest = section.locator('#problemarchive select, #problemarchive output')
    assert contest.evaluate("""el => {
        if (el.tagName === 'OUTPUT') return el.innerText.trim() !== '';
        const style = getComputedStyle(el);
        return el.options.length > 1 && style.whiteSpace === 'normal' && style.textOverflow === 'ellipsis';
    }""")
    # 只切换表单，不发起导入。场次为空时不应继续显示上次的题号。
    if contest.locator('option[data-next-label]:not(:disabled)').count():
        old = contest.input_value()
        option = contest.locator('option[data-next-label]:not(:disabled)').first
        expected = option.get_attribute('data-next-label')
        cid = option.get_attribute('value')
        assert option.inner_text().endswith(f'（#{cid}）')
        contest.select_option(cid)
        hint = archive.locator('#xmu-next-label')
        assert (expected or 'short-name') in hint.inner_text()
        contest.select_option('')
        assert not hint.text_content()
        contest.select_option(old)
    for name in ['teams', 'contests', 'problems', 'results', 'problemarchive']:
        page.evaluate('name => location.hash = name', name)
        panel = section.locator(f'#{name}[open]')
        panel.wait_for()
        assert section.locator('> details[open]').count() == 1
        for width in [320, 768, 1440]:
            page.set_viewport_size({'width': width, 'height': 600})
            # 页面可能裁掉溢出的右边缘，直接检查文件框、菜单和操作按钮。
            assert panel.evaluate("""panel => {
                const bounds = panel.getBoundingClientRect();
                return [...panel.querySelectorAll('input, select, button, a')].every(el => {
                    const box = el.getBoundingClientRect();
                    return !box.width || (box.left >= bounds.left - 1 && box.right <= bounds.right + 1);
                });
            }"""), (name, width)
        if name == 'teams':
            radio = panel.locator('input[name=roster]:checked')
            radio.focus()
            assert panel.locator('#json_import_type option').evaluate_all(
                'items => items.map(item => item.value)') == ['groups', 'teams', 'accounts']
            for form in ['tsv_import', 'json_import', 'icpc_cms']:
                assert panel.locator('form:visible').get_attribute('name') == form
                radio.press('ArrowRight')
            assert panel.locator('#icpc_cms_access_token').get_attribute('type') == 'password'
        if name == 'results':
            if panel.locator('output#export_results_sortorder').count():
                assert panel.locator('input[name="export_results[sortorder]"]').evaluate(
                    'el => document.querySelector("#export_results_sortorder").innerText.includes(el.value)')
            elif panel.locator('#export_results_sortorder').count():
                assert panel.locator('#export_results_sortorder option').evaluate_all("""options =>
                    options.length && options.every(o => JSON.parse(o.dataset.categories).every(c => o.text.includes(c)))""")
            else:
                assert panel.locator('.form-text').is_visible()
    page.set_viewport_size({'width': 390, 'height': 844})


def check_person(page, visit, kind):
    visit('/users')
    href = page.locator(f'[data-jury-table] a[href^="/jury/{kind}/"]').evaluate_all(
        "links => links.map(link => link.pathname).find(href => /\\/[0-9]+$/.test(href))")
    if not href:
        return
    visit(href.removeprefix('/jury'))
    assert page.locator('.xjury-crumb a[href="/jury/users"]').inner_text().endswith('人员管理')
    assert page.locator('.xjury-people-menu a[href="/jury/users"]').get_attribute('aria-current') == 'location'
    header = page.locator('.xjury-person-header')
    assert header.locator('a[href$="/edit"]').is_visible()
    heights = header.locator('.button-row .btn:visible').evaluate_all('items => items.map(el => el.offsetHeight)')
    assert len(set(heights)) == 1, heights
    more_menu = header.locator('details.xjury-inline-menu')
    more_menu.locator('> summary').click()
    delete = more_menu.locator('a[data-ajax-modal]')
    assert delete.count() == 1
    # 只查看确认弹窗，按 Escape 取消，不向删除地址提交表单。
    delete.press('Enter')
    confirm = page.locator('.modal.show')
    confirm.wait_for()
    confirm.evaluate("el => Promise.all(el.getAnimations({subtree: true}).map(a => a.finished))")
    assert confirm.get_attribute('aria-label') == confirm.locator('.modal-title').inner_text().strip()
    page.keyboard.press('Escape')
    page.wait_for_function('el => document.activeElement === el', arg=more_menu.locator('> summary').element_handle())
    more = page.locator('.xjury-more > summary')
    if more.count():
        more.press('Enter')
    for width in [320, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 820})
        assert header.evaluate("""el => el.getBoundingClientRect().bottom <=
            document.querySelector('.xjury-person').getBoundingClientRect().top &&
            el.scrollWidth <= el.clientWidth + 1 && document.body.scrollWidth <= innerWidth"""), (kind, width)
    if kind == 'teams':
        assert not page.locator('.desktop-scoreboard:not(:has(tbody tr))').count()
        more_menu.locator('> summary').click()
        assert more_menu.get_by_role('link', name='发送消息').is_visible()
        page.keyboard.press('Escape')
    check_rejudge_dialog(page, kind[:-1], href.split('/')[-1])


def check_related_rows(page, name_column):
    rows = page.locator('.xjury-content > .row .data-table tbody tr')
    assert rows.evaluate_all("""(rows, column) => rows.every(row => {
        const name = row.cells[column].querySelector('a[href]');
        if (!name || name.tabIndex !== 0) return false;
        const links = [...row.querySelectorAll('a[href]')];
        const same = links.filter(a => a.href === name.href);
        return same.length === (column === 1 ? 6 : 5) && same.filter(a => a.tabIndex >= 0).length === 1 &&
            links.filter(a => a.href !== name.href).every(a =>
                a.tabIndex === 0 && a.ariaLabel?.includes(row.cells[2].textContent.trim())) &&
            row.querySelectorAll('input[role=switch]').length === 2;
    })""", name_column)


def check_rejudge_dialog(page, table, identifier):
    # 仅检查表单的目标和布局，始终按 Escape 退出。
    original = page.viewport_size
    menu = page.locator('.xjury-person-header details.xjury-inline-menu')
    trigger = page.locator('[data-bs-target="#rejudge-modal"]')
    dialog = page.locator('#rejudge-modal')
    for width, height in [(320, 568), (667, 320)]:
        page.set_viewport_size({'width': width, 'height': height})
        assert page.locator('.button-row').evaluate("""row =>
            getComputedStyle(row).display === 'flex' && parseFloat(getComputedStyle(row).rowGap) > 0 &&
            row.scrollWidth <= row.clientWidth + 1""")
        if menu.count():
            menu.locator('> summary').click()
        trigger.press('Enter')
        page.locator('#rejudge-modal.show').wait_for()
        # Bootstrap 入场后才聚焦弹窗。输入框的悬停过渡可能因弹窗移动而取消。
        page.locator('#rejudge-modal:focus-within').wait_for()
        assert dialog.locator('form').get_attribute('method') == 'post'
        assert dialog.locator('input[name=table]').input_value() == table
        assert dialog.locator('input[name=id]').input_value() == identifier
        if table in ['language', 'judgehost']:
            assert '#' + identifier not in dialog.locator('#rejudge-title').inner_text()
        assert dialog.locator('#priority').input_value() == 'default'
        assert dialog.locator('#repeat').input_value() == '1'
        assert dialog.locator('#overshoot').input_value() == '0'
        assert dialog.locator('.modal-footer').evaluate("""footer => {
            const [cancel, submit] = [...footer.children].map(el => el.getBoundingClientRect());
            return cancel.top === submit.top && submit.bottom <= innerHeight && submit.right <= innerWidth;
        }"""), (table, width)
        page.keyboard.press('Escape')
        if menu.count():
            menu.locator('> summary:focus').wait_for()
        else:
            page.locator('[data-bs-target="#rejudge-modal"]:focus').wait_for()
    page.set_viewport_size(original)


def check_rejudge_scope(page):
    # 本地模拟乱序响应和异常响应，不发送更新重判范围的 POST 请求。
    assert page.evaluate("""() => {
        const ajax = $.ajax;
        const pending = [];
        $.ajax = () => {
            const request = $.Deferred();
            request.abort = () => {};
            pending.push(request);
            return request;
        };
        try {
            const contests = $('#rejudging_contests');
            const save = document.getElementById('rejudging_save');
            const retry = document.getElementById('rejudge-retry');
            const rows = value => ['problems', 'teams'].map(field =>
                '<div data-rejudge-field="' + field + '"><label for="rejudging_' + field + '">' + field +
                '</label><select multiple id="rejudging_' + field + '"><option selected>' +
                value + '</option></select></div>').join('');
            const applied = value => !save.disabled && retry.hidden &&
                ['problems', 'teams'].every(field => {
                    const select = document.getElementById('rejudging_' + field);
                    return select.options[0].value === value && !select.closest('[inert]') &&
                        select.classList.contains('select2-hidden-accessible');
                });
            contests.trigger('change').trigger('change');
            if (!save.disabled || document.querySelectorAll('[data-rejudge-field][inert]').length !== 2) return false;
            pending[1].resolve(rows('new'));
            pending[0].resolve(rows('old'));
            if (!applied('new')) return false;
            $('#rejudging_problems').val(['new']);
            contests.trigger('change');
            pending[2].resolve('<div></div>');
            if (!save.disabled || retry.hidden || save.form.dispatchEvent(new Event('submit', {cancelable: true}))) return false;
            retry.click();
            pending[3].reject({}, 'timeout');
            if (!save.disabled || retry.hidden) return false;
            retry.click();
            pending[4].resolve(rows('new'));
            return applied('new') && $('#rejudging_problems').val()[0] === 'new' &&
                !$('#rejudging_teams').val().length;
        } finally {
            $.ajax = ajax;
        }
    }""")


def check_rejudging(page, visit):
    links = page.locator('.xjury-content table tbody tr a[href^="/jury/rejudgings/"]:not([tabindex="-1"])')
    if not links.count():
        return
    assert links.evaluate_all("""links => links.every(link => link.textContent.trim()) &&
        new Set(links.map(a => a.href)).size === links.length""")
    path = links.first.get_attribute('href').removeprefix('/jury')
    visit(path + '?show_statistics=0')
    assert page.locator('.xjury-views a[aria-current="page"]').count() == 1
    assert page.locator('.xjury-compare option').evaluate_all('options => options.every(o => o.textContent.trim())')
    if page.locator('#statistics-toggle').count():
        assert not page.locator('#statistics-toggle').is_checked()
        assert page.locator('.xjury-compare input[name=show_statistics]').input_value() == '0'
        assert page.locator('.xjury-views a, .xjury-compare a').evaluate_all("""links => links.every(link =>
            new URL(link.href).searchParams.get('show_statistics') === '0')""")

    trigger = page.locator('[data-bs-target="#rejudge-modal"]')
    open_dialog = trigger.count() > 0
    if open_dialog:
        trigger.press('Enter')
        page.locator('#rejudge-modal.show:focus-within').wait_for()
    # 用当前页面的操作区模拟一次局部刷新，保留对话框及其键盘焦点。
    assert page.evaluate("""() => {
        const target = document.querySelector('[data-ajax-refresh-target]');
        target.innerHTML = '<span data-new-todo data-total="10">4</span>' +
            '<div data-new-rejudging-buttons>' + document.querySelector('[data-rejudging-buttons]').innerHTML + '</div>' +
            '<div data-new-rejudging-matrix></div>';
        window.updateMatrix();
        const bar = document.querySelector('[role=progressbar]');
        return bar.style.width === '60%' && bar.getAttribute('aria-valuenow') === '60' &&
            document.querySelector('[data-total]').textContent === '10';
    }""")
    if open_dialog:
        assert page.locator('#rejudge-modal.show:focus-within').count() == 1
        page.keyboard.press('Escape')
        page.locator('.modal-backdrop').wait_for(state='detached')
        page.locator('[data-bs-target="#rejudge-modal"]:focus').wait_for()


def check_schedule_layout(page):
    table = page.get_by_role('table', name='比赛列表')
    if not table.count():
        assert page.get_by_text('暂无比赛', exact=True).is_visible()
        return
    assert table.locator('thead th').all_text_contents() == ['组别', '比赛名称', '开始时间', '结束时间']
    page.evaluate('document.fonts.ready')
    assert table.locator('tbody td:nth-child(2)').evaluate_all(r'''cells => cells.every(cell => {
        const stage = cell.querySelector('a[title="管理比赛"] .label').textContent.trim();
        const board = cell.querySelector('a[href$="/scoreboard"]');
        const extra = [...cell.childNodes].filter(n => n.nodeType === Node.TEXT_NODE).map(n => n.textContent).join('');
        return !/\d+\s*题/.test(extra) && !cell.querySelector('.xjury-row-info') &&
            Boolean(board) === ['进行中', '封榜中'].includes(stage) &&
            (!board || (board.pathname === cell.querySelector('a[title="管理比赛"]').pathname + '/scoreboard' &&
                board.ariaLabel?.includes('榜单') && board.ariaLabel.length > 2));
    })''')
    # 只在浏览器中加长赛名。桌面时间列不应移动，手机两行时间应保持完整。
    for width in [320, 375, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 820})
        assert table.locator('tbody tr').first.evaluate("""row => {
            const [group, name, start, end] = row.cells;
            const title = name.querySelector('a[title="管理比赛"]');
            const original = title.firstChild.nodeValue;
            const left = start.getBoundingClientRect().left;
            try {
                title.firstChild.nodeValue = '长赛名 XMU'.repeat(20);
                const board = name.querySelector('a[href$="/scoreboard"]');
                if (!title.querySelector('.ui.label') || board?.getBoundingClientRect().right > innerWidth ||
                    document.documentElement.scrollWidth > innerWidth) return false;
                if (innerWidth >= 768) return Math.abs(start.getBoundingClientRect().left - left) < 1;
                return group.getBoundingClientRect().left >= name.getBoundingClientRect().right &&
                    start.getBoundingClientRect().bottom <= end.getBoundingClientRect().top &&
                    [...row.querySelectorAll('time')].every(time =>
                        time.getClientRects().length === 1 && time.getBoundingClientRect().right <= innerWidth);
            } finally {
                title.firstChild.nodeValue = original;
            }
        }"""), width

    page.set_viewport_size({'width': 320, 'height': 568})
    category = page.locator('#select_category')
    category.locator('summary').press('ArrowDown')
    page.keyboard.press('ArrowDown')
    category.locator('a[href*="division=xmu-solo"]:focus').press('Enter')
    page.wait_for_url('**/jury?division=xmu-solo')
    assert category.locator('summary').inner_text().strip() == '个人赛'
    assert not page.locator('[data-xmu-contest-row]:not([data-xmu-division="xmu-solo"])').count()
    assert page.locator('.xmu-contest-toolbar').evaluate("""bar => {
        const rect = bar.getBoundingClientRect();
        return bar.scrollWidth <= bar.clientWidth && [...bar.children].every(el =>
            Math.abs(el.getBoundingClientRect().top - rect.top) < 1);
    }""")
    category.locator('summary').press('ArrowDown')
    category.locator('a:first-child:focus').press('Enter')
    page.wait_for_url('**/jury')
    assert table.is_visible()

    for menu in page.locator('#select_category, .xjury-people-menu, .xjury-more-menu').all():
        trigger = menu.locator('summary')
        trigger.press('ArrowDown')
        menu.locator('.menu a:first-child:focus').wait_for()
        assert menu.locator('.menu').evaluate("""el => {
            const rect = el.getBoundingClientRect();
            return rect.left >= 0 && rect.right <= innerWidth && rect.bottom <= innerHeight;
        }""")
        page.keyboard.press('Escape')
        assert trigger.evaluate('el => el === document.activeElement && !el.parentElement.open')


def check_qoj_import(page, root):
    from pathlib import Path

    assert page.goto(root + '/p/qoj').ok
    size = page.viewport_size
    sources = page.locator('#qoj-sources')
    toggle = page.locator('[data-file-toggle]')
    upload = page.locator('#qoj-file')
    consent = page.locator('#qoj-confirm')
    start = page.locator('button[type=submit][form=qoj-add]')
    assert sources.evaluate('el => el.labels.length && el.required')
    assert start.is_visible()
    sources.fill('12345')
    page.route('**/p/qoj', lambda route: route.continue_() if route.request.method == 'GET' else route.abort())
    for width in [1440, 768, 320]:
        page.set_viewport_size({'width': width, 'height': 844})
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), width
        assert toggle.is_visible() and upload.is_hidden()
        toggle.press('Enter')
        assert toggle.get_attribute('aria-expanded') == 'true'
        assert upload.evaluate('el => el === document.activeElement && el.form.id === "qoj-add"')
        upload.set_input_files({'name': 'example.json', 'mimeType': 'application/json', 'buffer': b'{}'})
        assert page.locator('#qoj-account').is_hidden()
        start.press('Enter')
        consent.wait_for()
        assert 'OpenAI' in consent.inner_text() and consent.evaluate('el => el.scrollWidth <= el.clientWidth')
        page.keyboard.press('Escape')
        consent.wait_for(state='hidden')
        assert start.evaluate('el => el === document.activeElement') and upload.input_value()
        toggle.press('Space')
        assert toggle.get_attribute('aria-expanded') == 'false'
        assert upload.is_hidden() and not upload.input_value()
        assert page.locator('#qoj-offline .xmu-file-choice bdi').text_content() == '未选择文件'
        assert page.locator('#qoj-account').is_visible()
    # 使用磁盘文件才能复现浏览器在后退时恢复文件句柄的行为。
    toggle.press('Enter')
    upload.set_input_files(Path(__file__).resolve().parents[1] / 'extension/resources/qoj/example.json')
    page.goto(root + '/p')
    page.go_back()
    assert upload.is_hidden() and not upload.input_value() and upload.is_disabled()
    assert page.locator('#qoj-account').is_visible()
    # 确认期间内容变更会取消此次提交，进度轮询不应抹掉重试提示。
    sources.fill('12345')
    start.press('Enter')
    consent.wait_for()
    sources.evaluate("el => el.value = '23456'")
    consent.locator('[value=accept]').click()
    notice = page.locator('#qoj-notice')
    notice.wait_for()
    page.route('**/p/qoj?*progress=1', lambda route: route.fulfill(
        content_type='text/html', headers={'X-XMU-Progress': '1'}, body='<div id="test-refreshed"></div>'), times=1)
    page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    page.locator('#test-refreshed').wait_for(state='attached')
    assert notice.is_visible() and '请重新确认' in notice.inner_text()
    start.press('Enter')
    consent.wait_for()
    assert notice.is_hidden()
    page.keyboard.press('Escape')
    page.unroute('**/p/qoj')
    page.set_viewport_size(size)


def check_config(page):
    assert not page.locator('#configtab [role=switch][name^="config_show_affiliation"]').count()
    tabs = page.locator('#configtablist [role=tab]')
    assert tabs.all_inner_texts() == ['计分', '评测', '答疑', '显示', '身份验证', '外部系统']
    assert not page.locator('#configtab .toggle, #configtab [data-toggle=toggle]').count()
    assert page.locator('#configtab input[role=switch]').evaluate_all("""items => items.length > 0 &&
        items.every(el => el.labels.length && el.closest('.xjury-switch'))""")
    for width in [1440, 768, 320, 390]:
        page.set_viewport_size({'width': width, 'height': 844})
        for tab in tabs.all():
            tab.click()
            pane = page.locator('#' + tab.get_attribute('aria-controls'))
            assert pane.is_visible() and page.locator('#save').is_visible()
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), width
            assert pane.locator('select').evaluate_all('els => els.every(el => el.options.length > 1)')
            assert pane.locator('input:not([type=hidden]), select, output, button').evaluate_all("""items => items.every(el => {
                const r = el.getBoundingClientRect();
                return r.width > 0 && r.left >= 0 && r.right <= innerWidth + 1;
            })"""), width

        page.locator('#Display-tab').click()
        page.evaluate("window.scrollTo({top: 420, behavior: 'instant'})")
        assert page.locator('#save').evaluate("""el => {
            const r = el.getBoundingClientRect();
            return document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2) === el;
        }"""), width
        page.locator('#Judging-tab').click()
        assert page.locator('#config_memory_limit').evaluate("""el =>
            el.getBoundingClientRect().top >= document.querySelector('.xjury-config-bar').getBoundingClientRect().bottom
        """), width

    assert page.locator('.xjury-setting-value output').evaluate_all("""fields => fields.every(el => {
        const values = new FormData(el.form).getAll(el.id);
        return el.textContent.trim() && values.length === 1 && values[0] === el.nextElementSibling.value;
    })""")
    page.locator('#Clarifications-tab').click()
    group = page.locator('[data-collection=clar_answers]')
    items = group.locator('[data-collection-item]')
    total = items.count()
    group.locator('.xjury-config-add').click()
    assert items.count() == total + 1 and items.last.locator('input').evaluate('el => el === document.activeElement')
    assert items.last.locator('input').get_attribute('name') == f'config_clar_answers[{total}]'
    items.last.locator('.xjury-config-remove').click()
    assert items.count() == total
    page.locator('#Clarifications-tab').press('ArrowRight')
    toggle = page.get_by_role('switch', name='榜单显示待评测提交')
    before = toggle.is_checked()
    toggle.press('Space')
    assert toggle.is_checked() != before
    page.locator('label[for=config_show_pending]').click()
    assert toggle.is_checked() == before
    assert page.locator('#config_show_compile option').all_text_contents() == ['不显示', '仅编译出错时显示', '始终显示']


def check_color_picker(page, field):
    viewport = page.viewport_size
    field.click()
    picker = page.locator('#clr-picker.clr-open')
    picker.wait_for()
    for width, height in [(768, 820), (320, 568), (568, 310), (568, 600), (390, 844)]:
        value = field.input_value()
        page.set_viewport_size({'width': width, 'height': height})
        page.wait_for_function("""() => {
            const box = document.querySelector('#clr-picker.clr-open')?.getBoundingClientRect();
            const header = document.getElementById('menuDefault').getBoundingClientRect();
            return box && box.left >= 0 && box.right <= innerWidth && box.top >= header.bottom
                && box.bottom <= innerHeight && document.documentElement.scrollWidth <= innerWidth;
        }""")
        assert field.input_value() == value
        # 横屏切换紧凑布局后，取色标记仍应落在点击位置。
        area = picker.locator('.clr-gradient').bounding_box()
        x, y = area['x'] + area['width'] * .74, area['y'] + area['height'] * .73
        page.mouse.click(x, y)
        mark = picker.locator('.clr-marker').bounding_box()
        assert abs(mark['x'] + mark['width'] / 2 - x) < 2, width
        assert abs(mark['y'] + mark['height'] / 2 - y) < 2, height
    page.keyboard.press('Escape')
    picker.wait_for(state='hidden')
    page.set_viewport_size(viewport)


def check(page, root, username, password):
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.set_default_timeout(15000)
    missing = root + '/xmu-missing-page'
    assert page.goto(missing).status == 404
    assert page.locator('#menuDefault a[href^="/login"]').is_visible()
    assert not page.locator('.xmu-account-name, .xmu-jury-link').count()

    page.goto(root + '/login')
    page.fill('#username', username)
    page.fill('#inputPassword', password)
    page.click('button#login')

    for path in ['/jury/affiliations', '/jury/affiliations/add', '/jury/judgehosts/edit']:
        assert page.request.get(root + path).status == 404, path

    check_qoj_import(page, root)

    # 未匹配的地址和已匹配但资源不存在的页面都应保留登录菜单。
    for url in [missing, root + '/seasons?year=1900']:
        response = page.goto(url)
        assert response.status == 404 and 'no-store' in response.headers['cache-control']
        assert page.locator('.xmu-account-name').inner_text() == username
        assert page.locator('.xmu-jury-link').is_visible()
        assert not page.locator('a[href^="/login"]').count()
        assert page.locator('.xmu-error-actions a[href="/contests"]').is_visible()

    # 在 jQuery 的 ready 回调前采样，检查表格、多选框和开关的初始状态。
    page.add_init_script("""document.addEventListener('DOMContentLoaded', () => {
        window.juryUnstyled = [
            ...document.querySelectorAll('[data-jury-table]:not(.dataTable)'),
            ...($.fn.bootstrapToggle ? document.querySelectorAll('input[data-toggle="toggle"]:not(.toggle input)') : []),
            ...($.fn.select2 ? document.querySelectorAll('.xjury-content select[multiple]:not(.select2-hidden-accessible)') : [])
        ].map(el => el.id || el.tagName);
    }, {once: true})""")

    def visit(path):
        response = page.goto(root + '/jury' + path)
        assert response.ok, (path, response.status)
        assert page.evaluate('window.juryUnstyled') == [], path
        assert not page.locator('a[href^="/jury/affiliations"], #affiliation-filter, #submissions_filter_affiliation_id').count(), path
        assert not page.locator('.xmu-server-clock, #server-time').count(), path
        assert page.title() and not page.title().endswith((' · 评委后台', ' · XMU Judge')), path
        page.locator('nav.xjury-bar').wait_for()
        assert not page.locator('#keyhelp h1').count()
        if path in ['/tools', '/languages', '/config', '/judgehosts', '/import-export', '/rejudgings']:
            assert page.locator('.xjury-more-menu a[aria-current="page"]').evaluate(
                'link => link.pathname === location.pathname'), path
        if path in ['/teams', '/users', '/problems', '/contests', '/categories', '/languages',
                    '/xmu-members', '/tools', '/import-export', '/config', '/config/check', '/versions',
                    '/queuetasks', '/auditlog', '/rejudgings', '/internal-errors']:
            check_overview_title(page)
        if path in ['/contests/add', '/teams/add', '/users/add', '/problems/add']:
            assert page.locator('.xjury-content h1').evaluate('el => el.offsetWidth > 1'), path
        assert not page.locator('.xjury-links, .xjury-shell a[href="/contests"]').count(), path
        assert menu.get_by_role('link', name='比赛', exact=True).is_visible(), path
        page.evaluate('document.fonts.ready')
        check_ui(page)
        assert menu.count() == 1 and entry.get_attribute('aria-current') == 'page', path
        assert page.locator('link[href*="/loj/semantic.min.css"]').count() == 1, path
        assert not page.locator('.navbar-dark').count(), path
        assert page.evaluate('Math.max(document.body.scrollWidth, document.documentElement.scrollWidth) <= innerWidth'), path

    def centered(element):
        # 直接量表格和表单，避免外层已居中、内容仍然只占左侧几列。
        assert element.evaluate("""el => {
            const box = el.getBoundingClientRect();
            // Chromium 在无滚动条时也会按 scrollbar-gutter 预留宽度。
            const viewport = document.body.getBoundingClientRect();
            return box.left > viewport.left && Math.abs((box.left - viewport.left) - (viewport.right - box.right)) <= 2;
        }"""), page.url

    page.goto(root + '/contests')
    page.evaluate('document.fonts.ready')
    menu = page.locator('.xmu-loj-menu')
    entry = menu.get_by_role('link', name='评委后台', exact=True)
    assert menu.locator('a[href="/jury"]').count() == 1
    for width in [320, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 820})
        assert entry.is_visible() and menu.evaluate('el => el.scrollWidth <= el.clientWidth'), width
        # 文字换行时菜单本身仍可能没有溢出。
        assert menu.locator('.ui.container > a:not(.header)').evaluate_all("""links => links.every(link => {
            const text = document.createRange();
            text.selectNodeContents(link.lastChild);
            return text.getClientRects().length === 1 && link.offsetTop === links[0].offsetTop;
        })"""), width
    entry.click()
    page.wait_for_url(root + '/jury')
    assert page.title() == '评委后台'
    assert page.locator('head link[rel="icon"][href*="/images/xmu-icon.svg"]').count() == 1
    brand = page.get_by_role('link', name='XMU Judge 首页').get_by_role('img', name='XMU Judge')
    assert brand.is_visible() and brand.inner_text() == 'XMU_'
    assert page.get_by_role('heading', name='比赛').is_visible()
    assert page.locator('link[href*="/loj/semantic.min.css"]').count() == 1
    assert entry.get_attribute('aria-current') == 'page'
    assert menu.get_attribute('data-update-url').endswith('/jury/updates')
    check_schedule_layout(page)
    assert not page.locator('.xjury-tools, .xjury-links').count()
    assert page.evaluate("""() => !performance.getEntriesByType('resource')
        .some(entry => entry.name.includes('/vs/editor/editor.main.js'))""")
    bar = page.get_by_role('navigation', name='评委后台')
    links = bar.locator('.xjury-bar-links > a')
    assert links.evaluate_all("items => items.map(a => a.pathname)") == [
        '/jury', '/jury/clarifications']
    people = bar.locator('details.xjury-people-menu')
    more_nav = bar.locator('details.xjury-more-menu')
    assert more_nav.count() == 1
    assert not bar.locator('.xjury-current').count()
    assert page.get_by_role('link', name='新建比赛', exact=True).get_attribute('href').endswith('/contests/add')
    for width in [320, 390, 768, 1024, 1440, 1920]:
        page.set_viewport_size({'width': width, 'height': 820})
        centered(bar)
        assert page.evaluate('document.body.scrollWidth <= innerWidth'), width
        assert bar.evaluate('el => el.scrollWidth <= el.clientWidth'), width
        assert bar.locator('.xjury-bar-links > a, .xjury-bar-links > details > summary').evaluate_all(
            'items => items.map(item => item.innerText.trim())') == ['比赛', '答疑', '人员', '更多'], width
        assert bar.locator('.xjury-bar-links').evaluate('''nav => {
            const boxes = [...nav.children].map(el => el.getBoundingClientRect());
            return boxes.every((box, i) => box.height >= 40 && box.top < boxes[0].bottom &&
                box.right <= innerWidth && (!i || box.left >= boxes[i - 1].right - 1));
        }'''), width
    more_menu = bar.locator('.xjury-more-menu')
    assert more_menu.locator('a.item').evaluate_all("links => links.slice(0,2).map(a => a.pathname)") == [
        '/jury/submissions', '/jury/scoreboard']
    for label in ['提交', '答疑', '榜单']:
        nested = label != '答疑'
        if nested:
            more_menu.locator('summary').press('Enter')
        link = bar.get_by_role('link', name=label, exact=True)
        target = link.get_attribute('href')
        link.press('Enter')
        page.wait_for_url(root + target)
        assert more_menu.evaluate("el => el.classList.contains('is-current')") == nested
        if nested:
            more_menu.locator('summary').press('Enter')
            assert link.evaluate("el => el.classList.contains('active')")
        assert link.get_attribute('aria-current') == 'page'
        if nested:
            link.press('Escape')
        assert not page.locator('.xjury-title-tabs').count()
        assert page.locator('.xjury-content h1').first.inner_text() == label
        assert page.title() == label
    people.locator('summary').press('ArrowDown')
    assert people.locator('.item').all_inner_texts() == ['人员管理', '绑定队员', '赛季奖项']
    people.get_by_role('link', name='人员管理', exact=True).press('Enter')
    page.wait_for_url(root + '/jury/users')
    assert page.title() == '人员管理'
    assert entry.get_attribute('aria-current') == 'page'
    assert people.locator('a[href="/jury/users"]').get_attribute('aria-current') == 'page'
    add = page.locator('details.xjury-people-add')
    add.locator('summary').press('Enter')
    assert add.get_by_role('link', name='添加参赛者').get_attribute('href').endswith('/jury/teams/add')
    assert add.get_by_role('link', name='新建账号').get_attribute('href').endswith('/jury/users/add')
    assert add.get_by_role('link', name='批量导入').get_attribute('href').endswith('#teams')
    page.keyboard.press('Escape')
    heading = page.get_by_role('heading', level=1, name='人员管理', exact=True)
    assert heading.evaluate("el => el.offsetWidth <= 1 && getComputedStyle(el).position === 'absolute'")
    assert page.evaluate("""() => !performance.getEntriesByType('resource')
        .some(entry => entry.name.includes('/vs/editor/editor.main.js'))""")
    assert page.locator('[id=menuDefault]').count() == 1
    for width in [1440, 1200, 1024, 992, 768, 390, 320]:
        page.set_viewport_size({'width': width, 'height': 820})
        assert bar.evaluate('el => el.scrollWidth <= el.clientWidth'), width
    page.set_viewport_size({'width': 1920, 'height': 1080})
    visit('/tools')
    assert page.locator('.xjury-normal h1.visually-hidden').inner_text() == '运维工具'
    assert page.locator('.xjury-tools-grid a[href="/jury/problems"]').inner_text() == '题目管理'
    for width in [320, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 820})
        assert page.locator('.xjury-tools-grid li a').evaluate_all("""links => links.length > 0 &&
            links.every(a => a.offsetHeight >= 40 && a.getBoundingClientRect().right <= innerWidth)"""), width
    bar.get_by_role('link', name='比赛', exact=True).click()
    page.wait_for_url(root + '/jury')

    # 在 jQuery 的 ready 回调前检查首屏，避免先显示全部列再插入搜索框。
    page.add_init_script("""document.addEventListener('DOMContentLoaded', () => {
        window.juryListsReady = [...document.querySelectorAll('.table-wrapper')].every(box =>
            document.querySelector('#xjury-search') && box.querySelector('[data-jury-table].dataTable') &&
            !box.querySelector('.dt-search, th.xjury-extra, td.xjury-extra'));
    }, {once: true})""")
    visit('/teams?division=xmu-solo')
    assert page.url == root + '/jury/users?division=xmu-solo'
    page.get_by_role('link', name='清除个人组筛选').click()
    page.wait_for_url(root + '/jury/users')
    for path in ['/users', '/problems', '/contests', '/categories']:
        visit(path)
        assert page.evaluate('window.juryListsReady'), path
        table = page.locator('.table-wrapper .data-table').first
        if not table.count():
            continue
        table.locator('thead th').first.wait_for()
        # 长比赛名可能让表格超宽。此时检查滚动区域居中，表格能在区域内横向滚动。
        if table.evaluate('el => el.clientWidth > el.closest(".table-wrapper").clientWidth + 2'):
            centered(table.locator('xpath=ancestor::div[contains(@class, "table-wrapper")][1]'))
            assert table.evaluate("""el => {
                const box = el.closest('.table-wrapper');
                box.scrollLeft = 40;
                const moved = box.scrollLeft > 0 && ['auto', 'scroll'].includes(getComputedStyle(box).overflowX);
                box.scrollLeft = 0;
                return moved;
            }"""), path
        else:
            centered(table)
        assert table.evaluate('el => el.clientWidth >= el.closest(".table-wrapper").clientWidth - 2'), path
        headers = table.locator('thead th:visible')
        before = headers.count()
        page.locator('.xjury-columns').click()
        assert page.locator('.xjury-columns').evaluate("label => getComputedStyle(label).outlineStyle === 'none'"), path
        assert headers.count() > before, path
        page.locator('#xjury-columns').uncheck()
        assert headers.count() == before, path
        check_list(page, path)

    for kind in ['teams', 'users']:
        check_person(page, visit, kind)
    check_views(page, visit)
    visit('/contests')
    contest = page.locator('a[href^="/jury/contests/"]').evaluate_all(
        r'''links => links.map(a => a.pathname).find(path => /^\/jury\/contests\/\d+$/.test(path))''')
    if contest:
        visit(contest.removeprefix('/jury'))
        check_rejudge_dialog(page, 'contest', contest.split('/')[-1])
        problems = page.locator('.xjury-contest-problems')
        if problems.count():
            for width in [320, 390, 768, 1024]:
                page.set_viewport_size({'width': width, 'height': 730})
                assert page.evaluate('document.documentElement.scrollWidth <= document.documentElement.clientWidth'), width
                assert problems.locator('tbody tr').evaluate_all("""rows => rows.every(row =>
                    row.querySelectorAll('input[role=switch][aria-label]').length === 2 &&
                    [...row.querySelectorAll('a, input[role=switch]')].every(el =>
                        el.getBoundingClientRect().width && el.getBoundingClientRect().right <= row.getBoundingClientRect().right + 1)
                )"""), width
            remove = problems.locator('a[data-ajax-modal][href$="/delete"]').first
            if remove.count():
                # 只打开并取消，确认不会把移出本场比赛写成删除题库题目。
                page.set_viewport_size({'width': 320, 'height': 568})
                remove.press('Enter')
                dialog = page.locator('.modal.show:focus-within')
                dialog.wait_for()
                assert dialog.locator('.modal-title').inner_text().strip() == '从比赛移出题目'
                if dialog.locator('.modal-footer .btn-danger').count():
                    assert '题库中的题目会保留' in dialog.inner_text()
                    assert dialog.locator('.modal-footer .btn-danger').inner_text().strip() == '移出'
                page.keyboard.press('Escape')
                page.wait_for_function('el => el === document.activeElement', arg=remove.element_handle())
            page.set_viewport_size({'width': 1440, 'height': 900})
        overview = page.locator('.xjury-contest-overview')
        assert overview.locator('.xjury-times dt').count() >= 2
        assert overview.get_by_role('switch').count() == 2
        settings = page.locator('details.xjury-contest')
        assert not settings.get_attribute('open')
        settings.locator(':scope > summary').press('Space')
        assert page.locator('.xjury-contest-overview, details.xjury-contest').get_by_role('switch').count() == 5
        assert page.locator('.xjury-contest-overview input[role="switch"], details.xjury-contest input[role="switch"]').evaluate_all(
            'inputs => inputs.every(el => el.form.method === "post" && el.name === "value" && el.ariaLabel)')
        intervals = settings.locator('.xjury-intervals')
        if intervals.count():
            assert intervals.evaluate('table => !!table.closest(".table-responsive")')
            assert not intervals.locator('input:not([type=hidden]):not([aria-label])').count()
            assert not intervals.locator('.remove-interval-button:not(.btn-outline-danger[aria-label])').count()
        languages = settings.locator('.xjury-language-list')
        if languages.count():
            languages.locator('summary').press('Enter')
            assert languages.get_by_role('link').count() > 4
        for width in [1440, 992, 768, 390, 320]:
            page.set_viewport_size({'width': width, 'height': 844})
            assert overview.evaluate('el => el.scrollWidth <= el.clientWidth + 1'), width
        page.set_viewport_size({'width': 1440, 'height': 900})

    visit('/problems')
    problem = page.locator('a[href^="/jury/problems/"]').evaluate_all(
        r'''links => links.map(a => a.pathname).find(path => /^\/jury\/problems\/\d+$/.test(path))''')
    if problem:
        assert page.locator(f'a[href="{problem}"]').count() == 1
        assert not page.locator('.data-table a[href$="/export"]').count()
        visit(problem.removeprefix('/jury'))
        assert page.locator(f'a[href="{problem}/export"]').count() == 1
        assert page.locator(f'a[href="{problem}/statement"]').count() <= 1
        check_rejudge_dialog(page, 'problem', problem.split('/')[-1])
        check_related_rows(page, 2)
        attachments = page.locator('.xjury-attachments')
        assert attachments.count() == 1
        assert attachments.locator('h2#attachment-title').count() == 1
        assert page.locator('.xjury-content a[href$="/testcases"]').count() == 1
        if attachments.locator('input[type=file]').count():
            assert attachments.get_by_label('选择附件', exact=True).count() == 1
            assert attachments.locator('button[type=submit]').is_visible()
        else:
            assert not attachments.locator('[data-ajax-modal]').count()
        assert attachments.locator('li, .xjury-empty').count() > 0
        assert attachments.locator('li a').evaluate_all(
            'links => links.every(a => a.ariaLabel?.includes(a.closest("li").querySelector("bdi").textContent))')
        for width in [320, 768, 1440]:
            page.set_viewport_size({'width': width, 'height': 900})
            assert attachments.evaluate("""el => el.scrollWidth <= el.clientWidth + 1 &&
                [...el.querySelectorAll("li")].every(row =>
                    row.querySelector("a").offsetTop === row.querySelector("a:last-child").offsetTop)""")
        if page.locator(f'a[href="{problem}/edit"]').count():
            visit(problem.removeprefix('/jury') + '/edit')
            assert not page.locator('#xmu-verify').count()
            panel = page.locator('details.xjury-import:has(#problem_upload_archive)')
            panel.locator('summary').press('Enter')
            assert panel.locator('#problem_upload_archive').is_visible()
            assert 'submissions/accepted/' in panel.inner_text()
            assert 'submissions/wrong_answer/' in panel.inner_text()
        visit(problem.removeprefix('/jury') + '/testcases')
        assert page.locator('.xjury-crumb + h1').count() == 1
        delete = page.locator('button[data-xmu-delete-testcase]').first
        if page.locator('table.testcases input[name^="sample"]').count():
            assert delete.count()
            check_testcases(page)
            # 使用本页的片段标识代替删除地址，两种选择均不会访问写入接口。
            delete.evaluate("button => button.dataset.xmuDeleteTestcase = '#confirmed-testcase'")
            original = page.url
            dialogs = []
            def confirm(dialog):
                dialogs.append(dialog.message)
                if len(dialogs) == 1:
                    dialog.dismiss()
                else:
                    dialog.accept()
            page.on('dialog', confirm)
            delete.click()
            assert len(dialogs) == 1 and page.url == original
            delete.press('Enter')
            page.wait_for_url(original + '#confirmed-testcase')
            assert len(dialogs) == 2
            page.remove_listener('dialog', confirm)

    visit('/contests/add')
    centered(page.locator('form.xjury-form'))
    assert page.locator('#contest_teamCategories option').all_inner_texts() == ['请选择组别', '个人组', '团队组']
    add = page.locator('[data-add]')
    add.press('Enter')
    row = page.locator('[data-collection-holder] tr')
    assert row.count() == 1
    assert row.locator(':is(select, input):focus').count() == 1
    assert row.locator('[data-delete]').get_attribute('aria-label') == '移出本场比赛'
    assert row.locator('select[aria-label="提交"] option').all_inner_texts() == ['是', '否']
    assert row.locator('select[aria-label="提前停止评测"] option').first.inner_text() == '默认'
    # 题目和开关应保持可读，超出宽度时仅让表格滚动。
    for width in [320, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 480})
        assert row.evaluate('''row => {
            const selects = [...row.querySelectorAll('select:not([multiple])')];
            return selects.length >= 3 && selects[0].clientWidth >= 160 &&
                selects.every(s => s.clientWidth >= 60 && s.scrollWidth <= s.clientWidth + 1) &&
                document.documentElement.scrollWidth <= innerWidth;
        }'''), width
        assert page.evaluate('''() => {
            window.scrollTo(0, 100);
            return scrollY > 0 && document.body.scrollTop === 0;
        }'''), width
    page.set_viewport_size({'width': 1440, 'height': 844})
    add.press('Enter')
    assert row.last.locator(':is(select, input):focus').count() == 1
    row.first.locator('[data-delete]').press('Enter')
    assert row.count() == 1 and row.locator(':is(select, input):focus').count() == 1
    row.locator('[data-delete]').press('Enter')
    assert add.evaluate('el => el === document.activeElement')
    assert not row.count()
    assert page.locator('#contest_xmuRated').is_visible()
    visit('/teams/add')
    centered(page.locator('form.xjury-form'))
    assert page.locator('#team_category option').all_inner_texts() == ['请选择组别', '个人组', '团队组']
    assert not page.locator('form.xjury-form [name="team[affiliation]"]').count()
    assert '学校或机构' not in page.locator('form.xjury-form').inner_text()
    page.select_option('#team_addUserForTeam', 'dont-add-user')
    assert not page.locator('#team_newUsername').is_visible()
    page.select_option('#team_addUserForTeam', 'create-new-user')
    assert page.locator('#team_newUsername').is_visible()

    for path in ['/users/add', '/problems/add', '/categories/add', '/languages/add']:
        visit(path)
        centered(page.locator('.xjury-page form').first)

    visit('/auditlog')
    log = page.locator('.xjury-log')
    if log.count():
        action = log.locator('tbody tr').first.locator('td').last
        action.evaluate("td => td.append('test'.repeat(50))")
        for width in [320, 390, 768, 1280]:
            page.set_viewport_size({'width': width, 'height': 800})
            assert log.evaluate('el => el.scrollWidth <= el.parentElement.clientWidth + 1'), width
            assert action.evaluate('el => el.scrollWidth <= el.clientWidth + 1')
            if width < 768:
                assert action.evaluate('td => td.clientWidth > td.closest("tr").clientWidth * .9')
        for pager in page.locator('.xjury-pager').all():
            assert pager.locator('[aria-current=page]').count() == 1
            assert pager.locator('.xjury-page-number').count() <= 6

    visit('/problems/add')
    for field in ['#problem_name', '#problem_timelimit']:
        assert page.locator(field).evaluate('el => !el.value && el.validity.valueMissing')
    assert page.locator('#problem_timelimit').get_attribute('inputmode') == 'decimal'
    page.set_viewport_size({'width': 320, 'height': 568})
    languages = page.locator('#problem_languages')
    for width in [1280, 320, 768, 390, 320]:
        page.set_viewport_size({'width': width, 'height': 568})
        assert languages.evaluate('''el => {
            const picker = el.nextElementSibling;
            const search = picker.querySelector('.select2-search__field');
            const box = picker.getBoundingClientRect();
            const rect = search.getBoundingClientRect();
            return rect.width > 0 && rect.left >= box.left && rect.right <= box.right;
        }'''), width
    assert languages.evaluate('''el => {
        el.add(new Option('长语言名称'.repeat(12), 'preview', true, true));
        $(el).trigger('change');
        const picker = el.nextElementSibling;
        const item = picker.querySelector('.select2-selection__choice');
        const search = picker.querySelector('.select2-search__field');
        return item.scrollWidth <= item.clientWidth + 1 && document.documentElement.scrollWidth <= innerWidth
            && search.getAttribute('aria-labelledby') === el.labels[0].id;
    }''')
    # 仅调用浏览器校验，收起的必填字段应能定位和修正。
    page.locator('#problem_name').fill('测试题')
    page.locator('#problem_timelimit').fill('1')
    types = page.locator('#problem_types')
    page.locator('.xjury-form details > summary').press('Enter')
    types.select_option([])
    page.locator('.xjury-form details').evaluate('d => d.open = false')
    assert not types.evaluate('el => el.form.reportValidity()')
    assert page.locator('.xjury-form details[open] .select2-search__field:focus[aria-invalid=true]').count() == 1
    assert page.locator('#problem_types_required').is_visible()
    types.select_option(index=0)
    assert page.locator('#problem_types_required').is_hidden()
    assert types.evaluate('el => el.validity.valid')
    page.set_viewport_size({'width': 768, 'height': 1024})
    visit('/scoreboard')
    if page.locator('.desktop-scoreboard:visible').count():
        visit('/analysis')
        assert page.locator('.xjury-content .xjury-analysis #graph_languages').count() == 1
        assert page.locator('[data-bs-title="受挫指数"]').count() == 1
        page.wait_for_function("""() => {
            const labels = [...document.querySelectorAll('#graph_submissions .nv-axislabel')].map(el => el.textContent);
            return labels.includes('提交次数') && labels.some(label => label.startsWith('比赛用时'));
        }""")
        for width in [320, 768, 1280]:
            page.set_viewport_size({'width': width, 'height': 844})
            assert page.evaluate('Math.max(document.body.scrollWidth, document.documentElement.scrollWidth) <= innerWidth'), width
        visit('/analysis/languages')
        stats = page.locator('.xjury-language-stats')
        if stats.count():
            assert not stats.locator('> tbody > tr.text-muted button').count()
            controls = stats.locator('button[aria-controls]')
            if controls.count():
                button = controls.first
                detail = page.locator('#' + button.get_attribute('aria-controls'))
                assert detail.is_hidden()
                button.press('Enter')
                page.locator('#' + button.get_attribute('aria-controls') + '.show').wait_for()
                assert detail.locator('dd a').evaluate_all('links => new Set(links.map(a => a.href)).size === links.length')
                assert detail.locator('table tbody tr').count() == button.evaluate("b => Number(b.closest('tr').cells[1].textContent)")
                team = detail.locator('th[scope=row] a').first
                team.evaluate("a => a.append('LongTeamName'.repeat(6))")
                for width in [320, 390, 768, 1280]:
                    page.set_viewport_size({'width': width, 'height': 844})
                    assert stats.evaluate('el => el.parentElement.getBoundingClientRect().right <= innerWidth'), width
                    assert team.evaluate('a => a.scrollWidth <= a.clientWidth + 1'), width
                button.press('Space')
                detail.wait_for(state='hidden')
        page.set_viewport_size({'width': 768, 'height': 1024})
        visit('/scoreboard')
    # 模拟定时刷新替换宽榜单，不能把评委带回左上角。
    if page.locator('.desktop-scoreboard:visible').count():
        assert page.evaluate('''() => {
            const target = document.querySelector('[data-ajax-refresh-target]');
            const area = target.querySelector('.desktop-scoreboard').closest('.table-responsive-xl');
            area.style.maxHeight = '50px';
            area.querySelector('table').style.minWidth = '1500px';
            area.scrollTo(170, 27);
            window[target.dataset.ajaxRefreshBefore]();
            const next = area.cloneNode(true);
            area.replaceWith(next);
            window[target.dataset.ajaxRefreshAfter]();
            const kept = next.scrollLeft === 170 && next.scrollTop === Math.min(27, next.scrollHeight - next.clientHeight);
            next.style.removeProperty('max-height');
            next.querySelector('table').style.removeProperty('min-width');
            next.scrollTo(0, 0);
            return kept;
        }''')
    assert page.locator('.desktop-scoreboard:visible').evaluate_all("""tables => tables.every(table => {
        const first = table.querySelector('tr[data-team-id]');
        const header = table.querySelector('.scoreheader th');
        return !first || !header || header.getBoundingClientRect().bottom <= first.getBoundingClientRect().top + 1;
    })""")
    page.set_viewport_size({'width': 390, 'height': 844})
    bar.get_by_role('link', name='比赛', exact=True).click()
    page.wait_for_url(root + '/jury')
    # 等首页首轮告警更新完成，再操作评测机入口。
    page.evaluate("""() => new Promise(resolve => $(() => {
        if ($.active) $(document).one('ajaxStop', () => resolve());
        else resolve();
    }))""")
    page.evaluate('updateMenuJudgehosts([])')
    assert page.locator('#menu_judgehosts').is_hidden()
    page.evaluate("updateMenuJudgehosts([{hostname:'preview', polltime:1}])")
    assert page.locator('#num-alerts-judgehosts').inner_text() == '1'
    page.locator('#menu_judgehosts').press('Enter')
    page.wait_for_url(root + '/jury/judgehosts')
    check_overview_title(page)
    bulk = page.locator('.xjury-list-actions .xjury-host-actions')
    trigger = bulk.locator('summary')
    assert trigger.is_visible() and not bulk.evaluate('el => el.open')
    trigger.press('ArrowDown')
    assert bulk.get_by_role('link').first.evaluate('a => document.activeElement === a')
    assert bulk.locator('a.item').evaluate_all("""links => links.length === 2 &&
        new URL(links[0].href).searchParams.get('include_hidden') === '0' &&
        !new URL(links[1].href).searchParams.has('include_hidden')""")
    commands = bulk.locator('button[type=submit]')
    assert commands.evaluate_all("""buttons => buttons.length >= 2 &&
        buttons.every(b => b.form.method === 'post' && b.offsetWidth) &&
        buttons[0].formAction.endsWith('/judgehosts/enable-all') &&
        buttons[1].formAction.endsWith('/judgehosts/disable-all')""")
    for width in [320, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 680})
        assert bulk.locator('.menu').evaluate("""panel => {
            const rect = panel.getBoundingClientRect();
            return rect.left >= 0 && rect.right <= innerWidth && rect.bottom <= innerHeight;
        }"""), width
    page.keyboard.press('Escape')
    assert trigger.evaluate('el => !el.parentElement.open && document.activeElement === el')
    hosts = page.locator('[data-ajax-refresh-target] [data-jury-table]')
    if hosts.count():
        page.set_viewport_size({'width': 320, 'height': 680})
        # matchMedia 会在视口变化后异步切换列。先等窄屏列就绪，再量表宽。
        hosts.locator('thead .xjury-wide-field').first.wait_for(state='detached')
        assert hosts.evaluate('t => t.offsetWidth <= t.closest(".table-wrapper").clientWidth + 1')
        assert hosts.locator('thead .xjury-wide-field').count() == 0
        page.locator('#xjury-columns').check()
        assert hosts.locator('thead .xjury-wide-field').count() == 2
        assert hosts.locator('thead .xjury-extra').count() == 4
        assert hosts.locator('tbody tr').evaluate_all(r"""rows => rows.every(row => {
            const loads = row.querySelectorAll('.xjury-host-load');
            return loads.length === 4 && [...loads].every(el => /^\d+%$/.test(el.innerText.trim())) &&
                loads[0].querySelector('progress').value === parseInt(loads[0].innerText);
        })""")
        page.locator('#xjury-columns').uncheck()
    page.set_viewport_size({'width': 390, 'height': 844})
    contest_switcher = None
    for path in ['/contests', '/problems', '/teams', '/users', '/contests/add', '/teams/add', '/users/add', '/problems/add',
                 '/submissions', '/clarifications', '/xmu-members', '/config', '/config/check',
                 '/languages', '/import-export', '/versions', '/queuetasks', '/auditlog', '/rejudgings', '/internal-errors', '/scoreboard']:
        visit(path)
        if path in ['/contests/add', '/teams/add', '/users/add', '/problems/add']:
            page.locator('form.xjury-form details').evaluate_all('items => items.forEach(el => el.open = true)')
            for width in [320, 390, 768]:
                page.set_viewport_size({'width': width, 'height': 844})
                assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), (path, width)
                assert page.locator('.xjury-form details :is(input, select, textarea):visible').evaluate_all('''fields =>
                    fields.every(field => field.getBoundingClientRect().right <= innerWidth)'''), (path, width)
            page.set_viewport_size({'width': 390, 'height': 844})
        if path == '/config':
            check_config(page)
        if path == '/config/check':
            check = page.locator('.xjury-check').first
            assert check.locator('summary .xjury-check-result').is_visible()
            opened = check.evaluate('el => el.open')
            check.locator('summary').press('Enter')
            assert check.evaluate('el => el.open') != opened
        if path == '/xmu-members':
            check_members(page, root)
            check_awards(page, root)
        if path == '/languages':
            check_languages(page, visit)
        if path == '/versions':
            assert page.locator('.xjury-versions, .xjury-empty').count()
            assert page.locator('.xjury-versions').evaluate_all("""sections => sections.every(el =>
                el.querySelector('header h2') && el.querySelector('header a[href]') &&
                el.querySelectorAll('pre').length === el.querySelectorAll('.xjury-version').length)""")
            output = page.locator('.xjury-versions pre').first
            if output.count():
                assert output.evaluate("""el => {
                    const content = el.textContent;
                    el.textContent = 'version-'.repeat(100);
                    el.scrollLeft = 60;
                    const fits = el.scrollLeft > 0 && document.documentElement.scrollWidth <= innerWidth;
                    el.textContent = content;
                    return fits;
                }""")
        if path == '/contests':
            contest_switcher = page.locator('.xjury-current[data-current-contest]').count()
        if path in ['/submissions', '/import-export', '/rejudgings']:
            assert page.locator('.xjury-current[data-current-contest]').count() == contest_switcher, path
        if path == '/import-export':
            check_import_export(page)
        if path == '/rejudgings':
            assert not set(page.locator('thead th').all_inner_texts()).intersection(
                {'reason', 'repetitions', 'startuser', 'finishuser', 'starttime', 'finishtime'})
            check_rejudging(page, visit)
        if path == '/contests/add':
            assert '非公开比赛' in page.locator('#contest_teams_help').inner_text()
            add = page.locator('[data-add]')
            assert add.evaluate('el => el.getBoundingClientRect().right <= innerWidth')
            add.click()
            row = page.locator('[data-collection-holder] tr')
            assert row.first.is_visible()
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
            check_color_picker(page, row.locator('[data-color-picker]').first)
            row.locator('[data-delete]').click()
            assert not row.count()
    visit('/executables')
    check_overview_title(page)
    assert page.locator('#xjury-search').is_visible()
    assert page.locator('.xjury-content h2').all_inner_texts() == ['使用中', '未使用']
    visit('/languages/add')
    add = page.get_by_role('button', name='添加扩展名')
    add.press('Enter')
    assert page.locator('#language_extensions input').last.evaluate('el => el === document.activeElement')
    page.get_by_role('button', name='移除扩展名').last.press('Enter')
    assert add.evaluate('el => el === document.activeElement')
    for path, action in [('/categories/add', '保存分组'),
                         ('/languages/add', '保存语言'), ('/rejudgings/add', '发起重判'), ('/executables/add', '上传脚本')]:
        visit(path)
        form = page.locator('form.xjury-form')
        assert form.get_by_role('button', name=action, exact=True).is_visible(), path
        if path == '/rejudgings/add':
            check_rejudge_scope(page)
        form.locator('details').evaluate_all('items => items.forEach(el => el.open = true)')
        for width in [320, 768]:
            page.set_viewport_size({'width': width, 'height': 820})
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), (path, width)
    menu.get_by_role('link', name='比赛', exact=True).press('Enter')
    page.wait_for_url(root + '/contests')
    assert not errors, errors


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--port', type=int, default=3188)
    parser.add_argument('--user', default='admin')
    args = parser.parse_args()
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        check(browser.new_page(locale='zh-CN'), f'http://127.0.0.1:{args.port}', args.user, getpass('管理员密码 '))
        browser.close()
    print('评委工作台、后台导航、列表与表单居中、表格列切换、表单联动及平板和手机布局检查通过。')
