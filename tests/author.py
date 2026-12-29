"""使用本机预览的办赛账号和已有草稿检查日历、配题和题库编辑器。不保存比赛或题目。"""
import argparse
from datetime import date, timedelta
from getpass import getpass
from io import BytesIO
from zipfile import ZipFile

from playwright.sync_api import expect, sync_playwright


def check_contest_add(page, root, draft):
    contest = f'{root}/team/manage/contests/{draft}'
    online = f'{root}/team/p/new?contest={draft}'
    links = page.locator('[data-contest-add]')
    add = links.get_by_role('link', name='新建题目')
    upload = links.get_by_role('link', name='导入题面和数据')
    # 日历已修改。取消离开时应保留全部设置。
    start = page.locator('#contest-date').input_value()
    add.press('Enter')
    expect(page.locator('#continue-draft')).to_be_visible()
    page.keyboard.press('Escape')
    assert page.url == contest + '/edit' and page.locator('#contest-date').input_value() == start
    page.once('dialog', lambda dialog: dialog.accept())
    assert page.goto(contest + '/edit').ok
    assert page.locator('input[name=saved_problems]').evaluate(
        "el => el.value === new FormData(el.form).getAll('problems[]').join(',')")
    check = page.locator('.xmu-contest-check')
    assert check.get_by_role('table', include_hidden=True).count() == 1
    assert '本场评测机验题' in check.locator('.xmu-slot-heading').text_content()
    assert not check.locator('table').count()

    for width in [320, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 820})
        assert add.is_visible() and upload.is_visible()
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
    add.press('Enter')
    page.wait_for_url(online)
    assert page.locator('#problem_edit_form').evaluate('el => el.action') == online
    assert page.get_by_role('button', name='保存并进入验题').is_visible()
    assert page.locator('input[name=samples_form]').count() == 1
    assert not page.locator('input[name=shortname], input[name=color], [data-xmu-case-row]').count()
    page.get_by_role('link', name='返回比赛草稿').press('Enter')
    page.wait_for_url(contest + '/edit')
    upload.press('Enter')
    page.wait_for_url(contest + '/problems/new?mode=zip')
    assert page.locator('input[type=file]').evaluate('el => el.form.action') == contest + '/import'
    assert not page.locator('input[name=shortname], input[name=color]').count()
    for width in [320, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 820})
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
    for suffix in ['', '?mode=online']:
        assert page.goto(contest + '/problems/new' + suffix).ok
        assert page.url == online


def check_editor_focus(page):
    for width, height in [(320, 518), (667, 320)]:
        page.set_viewport_size({'width': width, 'height': height})
        page.locator('#preview_tab').focus()
        for index, key in enumerate(['Shift+Tab', 'Shift+Tab', 'Tab']):
            page.keyboard.press(key)
            if index == 1:
                expect(page.locator('#public-samples:focus-within')).to_be_visible()
                continue
            row = page.locator('.xmu-markdown-field:focus-within:has(> textarea[name=limit_and_hint])')
            page.evaluate('() => new Promise(requestAnimationFrame)')
            expect(row).to_be_in_viewport(ratio=0.99)
            assert row.evaluate("""el => {
                const rect = el.getBoundingClientRect();
                return rect.top >= document.querySelector('#menuDefault').getBoundingClientRect().bottom &&
                    rect.bottom <= document.querySelector('.xmu-author-actions').getBoundingClientRect().top;
            }""")


def check_problem_editor(page, root):
    # 允许预览，拦截实际建题请求。
    page.route('**/team/p/new*', lambda route: route.continue_() if route.request.method == 'GET' else route.abort())
    page.goto(root + '/p')
    menu = page.locator('.xmu-new-problem')
    assert menu.count() == 1
    menu.locator('summary').press('Enter')
    menu.locator('a[href="/team/p/new"]').press('Enter')
    page.wait_for_url(root + '/team/p/new')
    editors = page.locator('#problem_edit_form .monaco-editor')
    expect(editors).to_have_count(4)
    assert not page.locator('#sample-notes, [name=example], [name=link_samples]').count()
    expect(page.locator('#public-samples textarea')).to_have_count(2)
    submit = page.locator('#submit_button')
    assert submit.inner_text().strip() == '保存并进入验题'
    assert submit.evaluate("el => new FormData(el.form, el).get('next')") == 'trial'
    assert page.get_by_role('button', name='只保存').evaluate("el => !new FormData(el.form, el).has('next')")
    assert not page.locator('#pv-lint, [data-lint-url]').count()
    page.locator('#preview_tab').press('Enter')
    expect(page.locator('#pv-status')).to_have_text('暂无题面内容')
    page.locator('#edit_tab').press('Enter')
    for width in [320, 390, 768, 1366]:
        page.set_viewport_size({'width': width, 'height': 768})
        assert page.evaluate("document.body.scrollWidth <= innerWidth && document.documentElement.scrollWidth <= innerWidth")
        expect(submit).to_be_in_viewport(ratio=0.99)
        assert page.evaluate("""() => {
            const rect = id => document.getElementById(id).getBoundingClientRect();
            return rect('preview_tab').bottom > rect('submit_button').top &&
                rect('preview_tab').top < rect('submit_button').bottom &&
                (innerWidth < 768 || rect('input_format').top === rect('output_format').top);
        }""")

    # 公开样例与数据范围之间可以直接用键盘切换。
    check_editor_focus(page)
    page.set_viewport_size({'width': 1366, 'height': 768})
    page.locator('label[for=description-text]').click()
    page.keyboard.insert_text('长题面\n' * 100)

    def check_height(expanded):
        # Monaco 在下一帧调整高度。直接等待布局完成，避免重复求值字符串触发页面的 CSP。
        assert page.locator('#description').evaluate("""async (el, expanded) => {
            const end = performance.now() + 4000;
            do {
                await new Promise(requestAnimationFrame);
                if (expanded ? el.clientHeight > 200 && el.clientHeight < innerHeight / 2 : el.clientHeight < 100) return true;
            } while (performance.now() < end);
            return false;
        }""", expanded)

    check_height(True)
    page.keyboard.press('Control+a')
    page.keyboard.insert_text('求矩形面积 $a b$')
    check_height(False)
    page.keyboard.press('Tab')
    assert page.locator('#input_format:focus-within').is_visible()

    # 同一份表单预览公式与样例。缺半组时显示服务端定位信息，修正后保留原文和空格。
    title = page.locator('#title')
    title.fill('矩形 <b>面积</b>')
    page.evaluate("location.hash = 'samples'")
    pairs = page.locator('[data-sample-pair]')
    first = pairs.first.get_by_role('textbox', name='样例 1 输入')
    expect(first).to_be_focused()
    first.fill('\n2  3')
    page.locator('[data-sample-add]').press('Enter')
    expect(pairs).to_have_count(2)
    expect(pairs.last.get_by_role('textbox', name='样例 2 输入')).to_be_focused()
    pairs.last.locator('[data-sample-remove]').press('Enter')
    expect(pairs).to_have_count(1)
    expect(first).to_be_focused()
    edit = page.locator('#edit_tab')
    preview = page.locator('#preview_tab')
    output = page.locator('[data-preview-body]')
    with page.expect_response('**/team/p/preview-markdown') as response:
        preview.press('Enter')
    assert response.value.status == 422
    expect(page.locator('.xmu-preview-failure')).to_contain_text('样例 1')
    assert not page.locator('#pv-retry').is_visible()
    edit.press('Enter')
    assert first.input_value() == '\n2  3'
    pairs.first.get_by_role('textbox', name='样例 1 输出').fill('6')
    preview.press('Enter')
    expect(output.locator('.katex')).to_have_count(1)
    assert output.locator('pre').all_text_contents() == ['\n2  3\n', '6\n']
    assert page.locator('#pv-title').inner_text() == title.input_value()
    assert not page.locator('#pv-title b').count()
    dialogs = []

    def cancel_leave(dialog):
        dialogs.append(dialog.type)
        dialog.dismiss()

    page.once('dialog', cancel_leave)
    page.get_by_role('link', name='返回题库').press('Enter')
    assert dialogs == ['beforeunload'] and output.is_visible()

    # Monaco 加载失败时仍能键盘编辑。模拟预览乱序、断网与重试。
    page.route('**/vs/loader.js*', lambda route: route.abort())
    page.once('dialog', lambda dialog: dialog.accept())
    page.reload()
    check_editor_focus(page)
    page.evaluate("""() => {
        window.previews = [];
        window.fetch = (url, {method, signal, body}) => new Promise(resolve => {
            const path = new URL(url, location.href).pathname;
            if (method !== 'POST' || path !== '/team/p/preview-markdown' || !(body instanceof FormData) ||
                body.get('preview_form') !== '1' || body.get('samples_form') !== '1' ||
                body.get('_token') !== document.querySelector('#problem_edit_form').dataset.previewToken) {
                throw new Error('非预期的题面请求');
            }
            previews.push({
                signal,
                text: body.get('description'),
                send(value, status = 200) {
                    resolve(new Response(value, {status}));
                }
            });
        });
    }""")
    text = page.locator('textarea[name=description]')
    title.fill('')
    text.fill('第一稿')
    preview.press('Enter')
    edit.press('Enter')
    text.fill('第二稿')
    preview.click()
    assert page.evaluate("""previews.length === 2 &&
        previews[0].text === '第一稿' && previews[0].signal.aborted &&
        previews[1].text === '第二稿' && !previews[1].signal.aborted""")
    page.evaluate("() => { previews[1].send('<p>第二稿</p>'); }")
    expect(output).to_have_text('第二稿')
    page.evaluate("""async () => {
        previews[0].send('<p>第一稿</p>');
        await new Promise(requestAnimationFrame);
    }""")
    assert output.inner_text() == '第二稿'
    submit.click()
    expect(title).to_be_focused()
    assert text.input_value() == '第二稿'
    title.fill('T' * 120)
    preview.click()
    page.evaluate("() => { previews[2].send('', 503); }")
    page.get_by_role('button', name='重试').click()
    assert page.evaluate("previews.length === 4 && previews[3].text === '第二稿'")
    page.evaluate("previews[3].send('<pre>' + 'x'.repeat(500) + '</pre>')")
    output.locator('pre').wait_for()
    for width in [320, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 768})
        assert page.evaluate("document.body.scrollWidth <= innerWidth && document.documentElement.scrollWidth <= innerWidth")
        assert output.evaluate('el => el.scrollWidth <= el.clientWidth + 1')
    page.once('dialog', lambda dialog: dialog.accept())
    page.goto(root + '/team/p/new?mode=zip')
    assert page.get_by_label('DOMjudge 通过制题包（ZIP，最大 8 MB）', exact=True).count() == 1


def check_picker_batches(page):
    # 用当前页面的控件和脚本构造长题单，不依赖隔离库的题量，也不改动草稿表单。
    page.locator('#search_problems').evaluate("""source => {
        const original = source.form;
        const form = document.createElement('form');
        form.className = original.className;
        form.onsubmit = event => event.preventDefault();
        form.append(original.elements.namedItem('saved_problems').cloneNode(true), source.parentElement.cloneNode(true));
        form.querySelector('ol').replaceChildren();
        form.querySelector('.xmu-problem-picker').classList.add('sorting', 'has-items');
        const select = form.querySelector('select');
        form.querySelector('label').htmlFor = select.id;
        select.replaceChildren(...Array.from({length: 123}, (_, i) =>
            new Option('#' + (i + 1) + '. ' + (i === 122 ? 'End 末题（私有）' : '模拟题目'), String(i + 1))));
        form.elements.namedItem('saved_problems').value = '1,2';
        select.options[0].dataset.label = 'A';
        select.options[1].dataset.label = 'Q1';
        const box = form.querySelector('[role=listbox]');
        let inserted = 0;
        const observer = new MutationObserver(changes => {
            for (const change of changes) inserted += change.addedNodes.length;
            box.dataset.inserted = inserted;
        });
        observer.observe(box, {childList: true});
        window.restorePicker = () => {
            observer.disconnect();
            form.replaceWith(original);
            delete window.restorePicker;
        };
        original.replaceWith(form);
        initProblemOrder(select);
    }""")
    try:
        query = page.locator('#xmu-pick-query')
        results = page.locator('#xmu-pick-results')
        options = results.locator('[role=option]')
        query.click()
        first = options.count()
        assert 1 < first < 123
        query.click()
        assert int(results.get_attribute('data-inserted')) == first
        query.press('ArrowUp')
        assert query.get_attribute('aria-activedescendant') == 'xmu-pick-123'
        query.press('ArrowDown')
        assert query.get_attribute('aria-activedescendant') == 'xmu-pick-1'
        query.press('Escape')
        assert results.is_hidden() and not query.get_attribute('aria-activedescendant')
        query.click()
        results.evaluate('el => el.scrollTop = el.scrollHeight')
        expect(options.nth(first)).to_be_attached()
        for _ in range(first + 1):
            query.press('ArrowDown')
        assert query.get_attribute('aria-activedescendant') == 'xmu-pick-' + str(first + 1)
        query.fill('无此题目')
        expect(page.locator('.xmu-pick-search [role=status]')).to_be_visible()
        query.fill('end 末题')
        assert options.count() == 1 and '私有' in options.inner_text()
        query.press('Enter')
        assert page.locator('#search_problems').evaluate('el => new FormData(el.form).getAll(el.name)') == ['123']
        query.fill('#123.')
        assert not options.count()
        page.locator('.xmu-problem-picker [data-dir="0"]').press('Enter')
        assert query.evaluate('el => el === document.activeElement')
        expect(options).to_have_count(1)
        # 顺序未变时沿用手工题号，追加时顺延。换序后显示系统重新分配的题号。
        for pid in (1, 2, 3):
            query.fill(f'#{pid}.')
            query.press('Enter')
        rows = page.locator('.xmu-problem-picker ol li')
        assert rows.evaluate_all('rows => rows.map(row => row.dataset.label)') == ['A', 'Q1', 'Q2']
        rows.first.locator('[data-dir="1"]').press('Enter')
        assert rows.evaluate_all('rows => rows.map(row => row.dataset.label)') == ['A', 'B', 'C']
        rows.nth(1).locator('[data-dir="-1"]').press('Enter')
        assert rows.evaluate_all('rows => rows.map(row => row.dataset.label)') == ['A', 'Q1', 'Q2']
    finally:
        page.evaluate('window.restorePicker()')


def check_problem_order(page):
    picker = page.locator('.xmu-problem-picker')
    if not picker.locator('#search_problems').count():
        return
    check_picker_batches(page)
    rows = picker.locator('ol li')
    search = picker.get_by_role('combobox')

    def values():
        shown = rows.evaluate_all('rows => rows.map(row => row.dataset.value)')
        assert shown == page.locator('#search_problems').evaluate(
            'el => new FormData(el.form).getAll(el.name)')
        return shown

    original = values()
    if len(original) < 2:
        return
    page.locator('#toggle-order').click()
    for width in [320, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 820})
        assert picker.evaluate('el => el.scrollWidth <= el.clientWidth && document.documentElement.scrollWidth <= innerWidth')
        rows.first.locator('[data-dir="1"]').press('Enter')
        assert values() == [original[1], original[0], *original[2:]]
        rows.nth(1).locator('[data-dir="-1"]').press('Space')
        assert values() == original
    rows.last.locator('[data-dir="0"]').press('Enter')
    assert values() == original[:-1]
    page.set_viewport_size({'width': 320, 'height': 536})
    search.evaluate("el => el.scrollIntoView({block: 'end'})")
    search.click()
    assert picker.get_by_role('listbox').evaluate("""el => {
        const rect = el.getBoundingClientRect();
        return rect.top >= document.getElementById('menuDefault').getBoundingClientRect().bottom &&
            rect.bottom <= innerHeight && rect.height > 24;
    }""")
    search.fill('#' + original[-1] + '.')
    search.press('ArrowDown')
    assert search.get_attribute('aria-activedescendant') == 'xmu-pick-' + original[-1]
    search.press('Enter')
    assert values() == original
    assert picker.get_by_role('listbox').is_hidden()
    page.set_viewport_size({'width': 1440, 'height': 820})


def check_build_recovery(page, root):
    assert page.goto(root + '/p').ok
    badge = page.locator('[data-build-pid]').first
    if not badge.count():
        return
    pid = badge.get_attribute('data-build-pid')
    requests = []

    def states(route):
        requests.append(route.request)
        if len(requests) == 1:
            route.fulfill(status=503, body='')
        else:
            route.fulfill(json={pid: ['verified', '已通过', '验题通过']})

    path = '**/team/p/build-states?*'
    page.route(path, states)
    try:
        badge.evaluate("""el => {
            el.dataset.state = 'queued';
            document.dispatchEvent(new Event('visibilitychange'));
        }""")
        expect(badge).to_have_attribute('data-state', 'verified', timeout=8000)
        expect(badge).to_be_visible()
        assert len(requests) >= 2
    finally:
        page.unroute(path, states)


def check_testdata(page, root, problem_id):
    data_path = f'/p/{problem_id}/testdata'
    page.set_viewport_size({'width': 320, 'height': 844})
    assert page.goto(root + '/team' + data_path).ok
    assert page.title() == f'测试数据 #{problem_id}'
    assert page.get_by_role('link', name='下载全部').get_attribute('href') == data_path + '/download'
    full = page.request.get(root + data_path + '/download')
    assert full.ok and full.headers['content-type'].startswith('application/zip')
    with ZipFile(BytesIO(full.body())) as files:
        assert files.testzip() is None
        links = page.locator('a[download][href*="/download/"][aria-label]')
        assert len(files.namelist()) == links.count() > 0
        rows = page.get_by_role('table', name='测试数据').locator('tbody tr')
        assert rows.count() * 2 == links.count()
        assert rows.evaluate_all("""rows => rows.every(row => row.querySelectorAll('a[download]').length === 2)""")
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
        for link in (links.first, links.last):
            resp = page.request.get(root + link.get_attribute('href'))
            name = link.get_attribute('aria-label').removeprefix('下载 ')
            assert resp.ok and resp.body() == files.read(name)


def check(page, root, username, password, draft, problem=None):
    page.set_default_timeout(8000)
    page.goto(root + '/login')
    page.fill('#username', username)
    page.fill('#inputPassword', password)
    page.click('button#login')
    contest = f'{root}/team/manage/contests/{draft}'
    page.goto(contest + '/edit')
    check_problem_order(page)
    page.locator('#delete-draft').click()
    remove = page.locator('#remove-draft')
    expect(remove).to_be_visible()
    assert remove.evaluate('el => el.action') == contest + '/delete'
    assert '保留题库题目' in page.locator('#discard-draft').inner_text()
    assert remove.locator('input[name=_token]').input_value() and remove.locator('[name=draft_version]').input_value()
    page.keyboard.press('Escape')
    assert page.locator('#submit_button').evaluate('el => el.form.action') == contest + '/edit'
    if page.locator('#review-publish').count():
        assert page.locator('button[name=is_public]').evaluate('el => el.form.action') == contest + '/enable'
    page.locator('#toggle-schedule').click()
    calendar = page.locator('button[aria-controls="contest-calendar"]')
    calendar.click()
    start = page.locator('#contest-date')
    expected = date.fromisoformat(start.input_value()) + timedelta(days=1)
    page.keyboard.press('ArrowRight')
    page.keyboard.press('Enter')
    assert start.input_value() == expected.isoformat()
    calendar.click()
    page.keyboard.press('Escape')
    assert not page.locator('#contest-calendar').is_visible()
    for day, key, target in [('2028-01-31', 'PageDown', '2028-02-29'),
                             ('2029-03-31', 'PageUp', '2029-02-28'),
                             ('2029-12-14', 'PageDown', '2030-01-14'),
                             ('2100-12-31', 'ArrowRight', '2100-12-31')]:
        start.fill(day)
        calendar.click()
        expect(page.locator('#contest-days :focus')).to_have_attribute('data-date', day)
        page.keyboard.press(key)
        expect(page.locator('#contest-days :focus')).to_have_attribute('data-date', target)
        page.keyboard.press('Escape')
    start.fill('9999-12-31')
    assert not start.evaluate('input => input.validity.valid')
    start.fill(expected.isoformat())

    check_contest_add(page, root, draft)

    if problem is not None:
        check_testdata(page, root, problem)
    check_build_recovery(page, root)
    check_problem_editor(page, root)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('user')
    parser.add_argument('draft', type=int)
    parser.add_argument('--problem', type=int, help='有管理权限且已上传测试数据的示例题号')
    parser.add_argument('--port', type=int, default=3188)
    args = parser.parse_args()
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        check(browser.new_page(locale='zh-CN'), f'http://127.0.0.1:{args.port}', args.user, getpass('办赛账号密码 '), args.draft, args.problem)
        browser.close()
    print('办赛日历、配题、题包导入入口、题库编辑器回退和预览检查通过。')
