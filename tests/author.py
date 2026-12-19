"""使用本机预览的办赛账号和已有草稿检查日历、出题面板和测试点。不提交表单。"""
import argparse
from datetime import date, timedelta
from getpass import getpass

from playwright.sync_api import expect, sync_playwright


def check_statement(page):
    desc = page.locator('#xmu-p-desc')
    raw = page.locator('#xmu-p-stmt')
    split_mode = page.locator('[data-loj-stmt-mode=split]')
    raw_mode = page.locator('[data-loj-stmt-mode=raw]')
    desc.fill('第一稿')
    raw_mode.click()
    assert raw.input_value() == '第一稿' and raw.evaluate('el => el.required')
    split_mode.click()
    desc.fill('第二稿')
    page.locator('#xmu-p-input').fill('一行')
    raw_mode.click()
    assert raw.input_value() == '第二稿\n\n## 输入格式\n\n一行'
    raw.fill('第三稿\n\n## 输出格式\n\n一行')
    split_mode.click()
    assert desc.input_value() == '第三稿' and desc.evaluate('el => el.required')
    assert page.locator('#xmu-p-input').input_value() == ''
    assert page.locator('#xmu-p-output').input_value() == '一行'
    for text in ['第一段\n\n## 输入格式\n\n甲\n\n## 输入格式\n\n乙', '    代码\n\n~~~\n\n## 输入格式\n\n~~~\n']:
        raw_mode.click()
        raw.fill(text)
        split_mode.click()
        assert desc.input_value() == text
        raw_mode.click()
        assert raw.input_value() == text
    split_mode.click()


def check_editor_focus(page):
    for width, height in [(320, 518), (667, 320)]:
        page.set_viewport_size({'width': width, 'height': height})
        page.locator('#submit_button').focus()
        for key, name in [('Shift+Tab', 'limit_and_hint'), ('Shift+Tab', 'example'), ('Tab', 'limit_and_hint')]:
            page.keyboard.press(key)
            row = page.locator(f'.xmu-markdown-field:focus-within:has(> textarea[name="{name}"])')
            page.evaluate('() => new Promise(requestAnimationFrame)')
            expect(row).to_be_in_viewport(ratio=0.99)
            assert row.evaluate("""el => el.getBoundingClientRect().top >=
                document.querySelector('#menuDefault').getBoundingClientRect().bottom""")


def check_problem_editor(page, root):
    page.goto(root + '/p')
    menu = page.locator('.xmu-new-problem')
    assert menu.count() == 1
    menu.locator('summary').press('Enter')
    menu.locator('a[href="/team/p/new"]').press('Enter')
    page.wait_for_url(root + '/team/p/new')
    expect(page.locator('#problem_edit_form .monaco-editor')).to_have_count(5)
    page.locator('label[for=description-text]').click()
    page.keyboard.insert_text('增强编辑器中的描述')
    assert page.evaluate("monaco.editor.getModels().some(m => m.getValue() === '增强编辑器中的描述')")

    # 保留 Monaco 的缩进快捷键，按 Ctrl+M 切换到键盘导航模式。
    page.keyboard.press('Control+m')
    check_editor_focus(page)

    # 只在浏览器中模拟预览。验证响应倒序到达时不会显示旧稿，并阻止任何实际保存。
    page.route('**/team/p/new', lambda route: route.continue_() if route.request.method == 'GET' else route.abort())
    page.route('**/vs/loader.js*', lambda route: route.abort())
    page.reload()
    check_editor_focus(page)
    page.evaluate("""() => {
        window.responses = [];
        window.fetch = () => new Promise(resolve => responses.push((html, status = 200) =>
            resolve(new Response(html, {status}))));
    }""")
    edit = page.get_by_role('tab', name='编辑')
    preview = page.get_by_role('tab', name='预览')
    text = page.locator('textarea[name=description]')
    output = page.locator('[data-preview=description]')
    text.fill('第一稿')
    edit.press('ArrowRight')
    preview.press('ArrowLeft')
    text.fill('第二稿')
    preview.click()
    page.evaluate("responses[1]('<p>第二稿</p>')")
    expect(output).to_have_text('第二稿')
    page.evaluate("responses[0]('<p>第一稿</p>')")
    assert output.inner_text() == '第二稿'
    assert page.locator('#preview section:visible').count() == 1
    page.locator('#submit_button').click()
    assert page.locator('#title:focus').is_visible()
    assert text.input_value() == '第二稿'
    page.locator('#title').fill('T' * 120)
    preview.click()
    page.evaluate("responses[2]('', 503)")
    page.get_by_role('button', name='重试预览题目描述').click()
    page.evaluate("responses[3]('<pre>' + 'x'.repeat(500) + '</pre>')")
    output.locator('pre').wait_for()
    for width in [320, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 768})
        assert page.evaluate("document.body.scrollWidth <= innerWidth && document.documentElement.scrollWidth <= innerWidth")
        assert output.evaluate('el => el.scrollWidth <= el.clientWidth + 1')
    page.goto(root + '/team/p/new?mode=zip')
    assert page.get_by_label('题包（ZIP，最大 8 MB）', exact=True).count() == 1


def check_problem_order(page):
    picker = page.locator('.xmu-problem-picker')
    if not picker.count():
        return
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
    for width in [320, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 820})
        assert picker.evaluate('el => el.scrollWidth <= el.clientWidth && document.documentElement.scrollWidth <= innerWidth')
        rows.first.locator('[data-dir="1"]').press('Enter')
        assert values() == [original[1], original[0], *original[2:]]
        rows.nth(1).locator('[data-dir="-1"]').press('Space')
        assert values() == original
    rows.last.locator('[data-dir="0"]').press('Enter')
    assert values() == original[:-1]
    search.fill('#' + original[-1] + '.')
    search.press('ArrowDown')
    assert search.get_attribute('aria-activedescendant') == 'xmu-pick-' + original[-1]
    search.press('Enter')
    assert values() == original
    assert picker.get_by_role('listbox').is_hidden()


def check(page, root, username, password, draft):
    page.set_default_timeout(8000)
    page.goto(root + '/login')
    page.fill('#username', username)
    page.fill('#inputPassword', password)
    page.click('button#login')
    contest = f'{root}/team/manage/contests/{draft}'
    page.goto(contest + '/edit')
    check_problem_order(page)
    remove = page.get_by_role('button', name='删除草稿')
    assert remove.evaluate('el => el.form.action') == contest + '/delete'
    assert page.locator('#submit_button').evaluate('el => el.form.action') == contest + '/edit'
    assert page.locator('button[name=is_public]').evaluate('el => el.form.action') == contest + '/edit'
    assert remove.evaluate("el => el.form.querySelector('input[name=_token]').value.length > 0")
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

    page.goto(contest + '/problems/new?mode=zip')
    tabs = page.get_by_role('tablist', name='添加题目方式')
    tabs.get_by_role('tab', selected=True).press('ArrowLeft')
    assert page.locator('[data-xmu-panel-tab=online]:focus').is_visible()
    check_statement(page)
    for width in [320, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 820})
        for mode in ['online', 'zip', 'online']:
            tab = page.locator(f'[data-xmu-panel-tab="{mode}"]')
            tab.click()
            assert tab.get_attribute('aria-selected') == 'true'
            assert page.locator('[data-xmu-panel]:visible').count() == 1
            assert page.locator(f'[data-xmu-panel="{mode}"]').is_visible()
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
            assert page.locator('.xmu-author-tabs').evaluate('el => el.scrollWidth <= el.clientWidth + 1')
            assert tab.evaluate('el => el.tabIndex === 0 && !document.getElementById(el.getAttribute("aria-controls")).hidden')
        page.locator('[data-xmu-add-case]').click()
        rows = page.locator('[data-xmu-case-row]')
        assert rows.count() == 2
        sample = rows.last.get_by_role('checkbox', name='样例')
        assert not sample.is_checked()
        assert rows.last.get_by_role('textbox', name='输入').evaluate('el => el === document.activeElement')
        assert rows.last.get_by_role('textbox', name='输出').is_visible()
        assert rows.last.get_by_role('button', name='删除测试点 #2').is_visible()
        rows.last.locator('.checkbox label').click()
        assert sample.is_checked()
        rows.first.locator('[data-xmu-remove-case]').click()
        assert rows.count() == 1 and sample.get_attribute('value') == '0'
        assert not rows.first.locator('[data-xmu-remove-case]').is_visible()
        assert rows.first.get_attribute('aria-label') == '测试点 #1'
        assert rows.first.get_by_role('textbox', name='输入').evaluate('el => el === document.activeElement')

    check_problem_editor(page, root)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('user')
    parser.add_argument('draft', type=int)
    parser.add_argument('--port', type=int, default=3188)
    args = parser.parse_args()
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        check(browser.new_page(locale='zh-CN'), f'http://127.0.0.1:{args.port}', args.user, getpass('办赛账号密码 '), args.draft)
        browser.close()
    print('办赛日历、题面切换、测试点增删、题库编辑器回退和预览检查通过。')
