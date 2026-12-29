"""检查隔离实例的题库提交表单。仅登录请求可写入，所有模拟提交都在浏览器内拦截。"""
import argparse
from email import policy
from email.parser import BytesParser
from getpass import getpass

from playwright.sync_api import expect, sync_playwright


def fields(request):
    # 读取 Chromium 实际发送的 multipart 字节，包含 CRLF 转换和文件载荷。
    assert request.headers.get('x-requested-with') == 'XMLHttpRequest'
    header = 'Content-Type: ' + request.headers['content-type'] + '\r\n\r\n'
    message = BytesParser(policy=policy.default).parsebytes(header.encode() + request.post_data_buffer)
    parts = list(message.iter_parts())
    data = {part.get_param('name', header='content-disposition'): part.get_payload(decode=True) for part in parts}
    assert len(data) == len(parts) and data.get('_token')
    del data['_token']
    return data


def layout(page, form):
    expect(form.locator('button[type=submit]')).to_have_text('提交')
    for width in [320, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 820})
        assert form.evaluate("""async form => {
            await new Promise(requestAnimationFrame);
            const controls = form.querySelectorAll(
                '.xmu-submit-method, .xmu-submit-actions, select, .xmu-fixed-choice, #xmu-entry-field, #editor, #xmu-submit-code, #answer, .xmu-file-choice, .xmu-file-choice bdi'
            );
            return document.documentElement.scrollWidth <= innerWidth && form.scrollWidth <= form.clientWidth + 1 &&
                [...controls].every(e => !e.offsetWidth || (e.getBoundingClientRect().left >= 0 &&
                    e.getBoundingClientRect().right <= innerWidth && (e.tagName === 'TEXTAREA' || e.scrollWidth <= e.clientWidth + 1)));
        }"""), width


def check_languages(page, language, entry, monaco):
    options = language.evaluate("""el => Array.from(el.options || [el], o =>
        [o.value, o.dataset.mode, o.dataset.requireEntry === '1'])""")
    if len(options) == 1:
        assert language.get_attribute('type') == 'hidden'
        assert page.locator('#submit_code .xmu-fixed-choice').is_visible()
    elif page.evaluate("matchMedia('(pointer: fine) and (forced-colors: none)').matches && CSS.supports('appearance: base-select')"):
        assert language.evaluate("e => getComputedStyle(e).appearance === 'base-select'")
        initial = language.input_value()
        language.press('Space')
        page.keyboard.press('End')
        assert language.locator('option:focus').get_attribute('value') == options[-1][0]
        page.keyboard.press('Escape')
        assert language.input_value() == initial and language.evaluate("el => !el.matches(':open') && el === document.activeElement")
    plain = next((value for value, _, required in options if not required), None)
    entries = [value for value, _, required in options if required]
    required_lang = 'kt' if 'kt' in entries else next(iter(entries), None)
    for value, mode, required in options:
        if len(options) > 1:
            language.select_option(value)
        assert entry.is_visible() == entry.is_enabled() == required
        assert entry.evaluate('e => e.required') == required
        if monaco:
            assert page.evaluate('editor.getModel().getModeId()') == mode, value
    return len(options), plain, required_lang


def check(page, root, user, password, pid):
    page.set_default_timeout(12000)
    problem = root + '/p/' + str(pid)
    result = root + '/mock-submit-result'
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    endpoint = loader = reply = None
    delayed = []
    submissions = 0
    logging_in = True

    def intercept(route):
        nonlocal submissions
        request = route.request
        if logging_in and request.method == 'POST' and request.url == root + '/login':
            return route.continue_()
        if request.url == loader:
            return route.abort()
        if request.method == 'GET' and request.url.startswith(root + '/'):
            if request.url == result:
                if reply == 'interrupt':
                    return route.abort('aborted')
                # 题库和真实详情页共用导航样式。模拟页也需要同一份跨文档过渡设置。
                return route.fulfill(content_type='text/html', body="""<!doctype html>
                    <meta charset="utf-8"><title>模拟提交详情</title>
                    <link rel="stylesheet" href="/css/custom/xmu-navigation.css">""")
            return route.continue_()
        if request.method != 'POST' or request.url != endpoint:
            errors.append('非预期请求 ' + request.method)
            return route.abort()
        submissions += 1
        if reply == 'offline':
            return route.abort()
        if reply == 'delay':
            return delayed.append(route)
        if reply in ('ok', 'interrupt'):
            return route.fulfill(json={'url': result})
        return route.fulfill(status=422, json={'error': '模拟校验错误'})

    page.context.route('**/*', intercept)
    page.goto(root + '/login')
    page.fill('#username', user)
    page.fill('#inputPassword', password)
    page.click('button#login')
    page.wait_for_url(lambda url: url != root + '/login')
    logging_in = False
    # 极长题号和计数时只滚动列表，不挤扁题名或截掉最后一列。
    page.goto(root + '/p?q=%23' + str(pid))
    page.set_viewport_size({'width': 320, 'height': 820})
    assert page.locator('.xmu-problem-table-wrap').evaluate("""box => {
        const row = box.querySelector('[data-xmu-prob-row]');
        row.querySelector('b').textContent = '1234567890';
        row.querySelector('a').textContent = 'Problem'.repeat(10);
        row.querySelectorAll('td:nth-last-child(-n+2)').forEach(cell => cell.textContent = '1234567890');
        box.scrollLeft = box.scrollWidth;
        return box.scrollLeft > 0 && row.querySelector('td.left').clientWidth >= 80 &&
            row.lastElementChild.getBoundingClientRect().right <= box.getBoundingClientRect().right + 1 &&
            document.documentElement.scrollWidth <= innerWidth;
    }""")
    page.set_viewport_size({'width': 1280, 'height': 820})
    form = page.locator('#submit_code')
    language = form.locator('[name=language]')
    entry = form.locator('[name=entry_point]')
    upload = form.locator('[name=answer]')
    text = form.locator('[name=code]')
    send = form.locator('button[type=submit]')
    error = form.locator('#xmu-submit-error')
    receipt = form.locator('[data-xmu-submit-result] a')
    meter = form.locator('#xmu-source-size')
    editor = form.locator('#editor .monaco-editor')

    def choose_language(value):
        if language.input_value() != value:
            language.select_option(value)

    def choose_file(data):
        upload.set_input_files({'name': 'sample.txt', 'mimeType': 'text/plain', 'buffer': data})

    def size(value, over=False):
        assert meter.inner_text().replace(',', '') == f'{value} / {limit} KiB'
        assert meter.evaluate("el => el.classList.contains('over-limit')") == over
        assert error.is_hidden()

    def rejected(message):
        before = submissions
        send.click()
        expect(error).to_contain_text(message)
        assert send.is_enabled() and submissions == before

    def submit(outcome, **values):
        nonlocal reply
        reply = outcome
        before = submissions
        with page.expect_request(endpoint) as pending:
            send.click()
        if outcome == 'ok':
            page.wait_for_url(result)
        elif outcome in ('delay', 'interrupt'):
            if outcome == 'delay':
                assert send.is_disabled() and receipt.is_hidden()
                # 首屏图片可能晚于交互加载完毕。首次 pageshow 和重复选中当前方式都不算修改。
                code_mode.press('Enter')
                page.evaluate("window.dispatchEvent(new PageTransitionEvent('pageshow'))")
                page.evaluate("new Promise(resolve => requestAnimationFrame(() => resolve(true)))")
                expect(send).to_have_attribute('data-xmu-sending', 'pending')
                assert send.is_disabled()
                write('下一次修改')
                delayed.pop().fulfill(json={'detailUrl': result})
                expect(send).to_be_enabled()
            else:
                expect(send).to_have_attribute('data-xmu-sending', 'accepted')
                assert send.is_disabled()
            expect(receipt).to_be_visible()
            assert receipt.get_attribute('href') == result and receipt.get_attribute('target') == '_blank'
            assert error.is_hidden() and page.url.split('#')[0] == problem
            assert not send.evaluate("e => e.classList.contains('loading')")
        else:
            expect(error).to_contain_text('重试' if outcome == 'offline' else '模拟校验错误')
            expect(send).to_be_enabled()
        assert submissions == before + 1
        assert fields(pending.value) == values

    def open_problem():
        page.goto(problem)
        page.locator('a[href="#submit_code"]').click()
        return form.evaluate('f => f.action')

    def back_from_result():
        # load 可能早于首次绘制，立刻后退会中止 Chromium 的跨文档过渡。
        expect(page).to_have_title('模拟提交详情')
        assert page.evaluate("""async () => {
            await new Promise(requestAnimationFrame);
            await document.activeViewTransition?.finished;
            return !!document.querySelector('link[rel=stylesheet]')?.sheet;
        }""")
        page.go_back()

    for monaco in (True, False):
        if monaco:
            endpoint = open_problem()
            editor.wait_for()
        else:
            loader = form.evaluate('f => new URL(f.dataset.loader, location.href).href')
            with page.expect_event('requestfailed', lambda request: request.url == loader):
                endpoint = open_problem()
            text.wait_for()
        assert endpoint.startswith(root + '/') and form.get_attribute('method') == 'post'
        language_count, plain, required_lang = check_languages(page, language, entry, monaco)

        write = (lambda source: page.evaluate('s => editor.setValue(s)', source)) if monaco else text.fill

        limit = int(form.get_attribute('data-limit'))
        sample = '题🙂\nX\r\n'
        wire = sample.replace('\r\n', '\n').replace('\n', '\r\n').encode()
        capacity = limit * 1024
        exact = sample + 'x' * (capacity - len(wire))
        file_bytes = sample.encode().ljust(capacity, b'x')
        base = plain or required_lang
        choose_language(base)
        base_fields = {'language': base.encode()}
        if not plain:
            entry.fill('MainKt')
            base_fields['entry_point'] = b'MainKt'
        size('0 B')
        rejected('输入代码')
        write('   \n')
        rejected('输入代码')
        write(sample)
        size(f'{len(wire)} B')
        if required_lang:
            choose_language(required_lang)
            entry.fill('')
            if required_lang == 'kt':
                assert entry.get_attribute('placeholder') == 'MainKt'
            send.click()
            assert entry.evaluate('e => e.validity.valueMissing && e === document.activeElement')
            entry.fill('   ')
            rejected('程序入口')
            entry.fill('MainKt')
            assert error.is_hidden()
        layout(page, form)
        write(exact + 'x')
        size(f'{capacity + 1} B', over=True)
        rejected('超过')
        write(exact)
        size(f'{limit} KiB')

        file_mode = form.locator('[data-source=file]')
        code_mode = form.locator('[data-source=code]')
        file_mode.press('Enter')
        assert upload.is_enabled() and text.is_disabled() and editor.is_hidden()
        size('0 B')
        rejected('源文件')
        filename = '测试文件' * 12 + '.cpp'
        upload.set_input_files({'name': filename, 'mimeType': 'text/plain', 'buffer': b'123'})
        choice = form.locator('.xmu-file-choice')
        assert choice.locator('bdi').inner_text() == filename
        size('3 B')
        layout(page, form)
        choice.get_by_role('button', name='清空选择').press('Enter')
        assert upload.evaluate('el => el === document.activeElement && !el.files.length')
        assert choice.locator('button').is_hidden()
        size('0 B')
        choose_file(b'')
        size('0 B')
        rejected('源文件')
        choose_file(file_bytes + b'x')
        size(f'{capacity + 1} B', over=True)
        rejected('超过')
        choose_file(file_bytes)
        size(f'{limit} KiB')
        layout(page, form)

        # 往返切换后两份内容都要保留，提交时只传当前来源。
        choose_language(base)
        code_mode.press('Space')
        assert upload.is_disabled() and text.is_enabled() and editor.is_visible() == monaco
        size(f'{limit} KiB')
        submit('reject', code=wire.ljust(capacity, b'x'), **base_fields)
        file_mode.click()
        assert file_mode.get_attribute('aria-pressed') == 'true'
        size(f'{limit} KiB')
        submit('reject', answer=file_bytes, **base_fields)
        code_mode.click()
        assert code_mode.get_attribute('aria-pressed') == 'true'

        write(sample)
        chosen = required_lang or plain
        choose_language(chosen)
        values = {'language': chosen.encode(), 'code': wire}
        if required_lang:
            entry.fill('MainKt')
            values['entry_point'] = b'MainKt'
        submit('offline', **values)
        page.set_viewport_size({'width': 390, 'height': 820})
        # 发送后继续编辑时保留新内容。详情导航中断时保留链接，改稿前不能重复发送。
        submit('delay', **values)
        assert (page.evaluate('editor.getValue()') if monaco else text.input_value()) == '下一次修改'
        write('')
        rejected('输入代码')
        expect(form.locator('[data-xmu-submit-result]')).to_contain_text('上次提交')
        write(sample)
        with page.expect_event('requestfailed', lambda request: request.url == result):
            submit('interrupt', **values)
        code_mode.click()
        assert send.is_disabled()
        write('再次编辑')
        assert send.is_enabled()
        write(sample)
        submit('ok', **values)

        # 浏览器可能在 pageshow 后才恢复所选语言，入口字段和语法高亮应保持同步。
        back_from_result()
        expect(send).to_be_enabled()
        expect(language).to_have_value(chosen)
        assert not send.get_attribute('data-xmu-sending')
        expect(form).to_be_in_viewport()
        expect(text).to_have_value(sample.replace('\r\n', '\n'))
        size(f'{len(wire)} B')
        assert not page.evaluate("""() => ['题🙂', 'MainKt'].some(value => JSON.stringify(history.state).includes(value))""")
        assert form.evaluate("""el => {
            const saved = history.state.xmuSubmit;
            return !!el.dataset.owner && saved.owner === el.dataset.owner &&
                saved.language === el.querySelector('[name=language]').value;
        }""")
        if required_lang:
            expect(entry).to_be_visible()
            assert entry.is_enabled() and entry.evaluate('e => e.required')
            expect(entry).to_have_value('MainKt')
        if monaco:
            editor.wait_for()
            assert page.evaluate('editor.getValue()') == text.input_value()
            assert page.evaluate('editor.getModel().getModeId()') == language.evaluate(
                "el => (el.selectedOptions?.[0] ?? el).dataset.mode")
        else:
            assert text.is_visible() and editor.is_hidden()

        file_mode.click()
        choose_file(b'abc')
        size('3 B')
        page.goto(result)
        back_from_result()
        expect(file_mode).to_have_attribute('aria-pressed', 'true')
        expect(text).to_be_disabled()
        assert upload.evaluate('input => !input.files.length')
        expect(choice.locator('button')).to_be_hidden()
        size('0 B')
        code_mode.click()
        expect(text).to_have_value(sample.replace('\r\n', '\n'))
        # 模拟登录状态或账号变化，旧内容不应恢复给另一位使用者。
        if monaco:
            form.evaluate("el => el.dataset.owner = 'different'")
        page.goto(result)
        if not monaco:
            page.evaluate("localStorage.setItem('xmu.loginState', 'in:' + Date.now())")
        back_from_result()
        expect(text).to_have_value('')
        expect(entry).to_have_value('')
        size('0 B')
    assert not errors, errors
    assert submissions == 12
    print(f'已检查 {language_count} 种语言，限制 {limit} KiB。' + ('必填入口检查通过。' if required_lang else '本实例未提供必填入口语言。'))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--port', required=True, type=int, help='本机隔离测试服务端口')
    parser.add_argument('--user', default='admin')
    parser.add_argument('--problem', type=int, default=1, help='允许当前账号提交的题号')
    args = parser.parse_args()
    if not 1024 <= args.port <= 65535 or args.port in (3188, 8080) or args.problem < 1:
        parser.error('请指定独立的本机测试端口和有效题号。')
    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        tab = browser.new_page(locale='zh-CN', service_workers='block')
        check(tab, f'http://127.0.0.1:{args.port}', args.user, getpass('测试账号密码 '), args.problem)
        browser.close()
    print('题库编辑器、文本框回退、上传、大小校验、失败重试与浏览器返回检查通过。')
