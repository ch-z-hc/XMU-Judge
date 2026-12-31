"""在专用预览站使用模拟 AI 检查出题、验题与重新导入。需单独运行本地验题进程。"""
import argparse
from getpass import getpass
from io import BytesIO
import json
import re
from urllib.parse import urlsplit
from zipfile import ZipFile

from playwright.sync_api import expect, sync_playwright

from trial_fixture import mock_worker, preview_database, wait_for_build


def isolated(root):
    target = urlsplit(root)
    if target.scheme != 'http' or target.hostname != '127.0.0.1' or target.port in (None, 80, 443, 3188, 8080):
        raise ValueError('请使用本机隔离实例。')


def open_source(page, role='solution', index=0):
    # 展开后才加载代码编辑器。资源不可用时同一入口显示原生输入框。
    block = page.locator(f'[data-source="{role}"]').nth(index)
    if not block.evaluate('el => el.open'):
        block.locator('summary').press('Enter')
    expect(block.locator('[data-language]')).to_be_visible()
    return block


def check_list_mark(page, root, pid, state, *, hidden):
    results = page.request.get(root + f'/p?q=%23{pid}', headers={'X-Requested-With': 'XMLHttpRequest'})
    assert results.ok and 'no-store' in results.headers['cache-control']
    marks = page.evaluate("""([html, pid]) => {
        const doc = new DOMParser().parseFromString(html, 'text/html')
        const selector = `[data-xmu-prob-row="${pid}"] [data-build-check]`
        return Array.from(doc.querySelectorAll(selector), mark =>
            [mark.dataset.buildPid, mark.dataset.state, mark.hasAttribute('hidden')])
    }""", [results.text(), pid])
    assert marks == [[str(pid), state, hidden]], marks


def confirm_run(page, expected=200):
    endpoint = page.url + '/assist'
    page.click('#trial-run')
    dialog = page.locator('#assist-confirm')
    expect(dialog).to_be_visible()
    expect(dialog.locator('#assist-disclosure')).to_contain_text('OpenAI')
    expect(dialog.locator('#assist-generate, select, input[type=checkbox]')).to_have_count(0)
    with page.expect_response(lambda r: r.request.method == 'POST' and r.url == endpoint) as response:
        dialog.locator('[value=run]').click()
    assert response.value.status == expected and 'no-store' in response.value.headers['cache-control']
    return response.value.json()


def check_private_submission(page, root, pid):
    sql = preview_database(root)
    show = f'{root}/p/{pid}'
    records = f'{root}/team/p/{pid}/private-submissions'
    state = f"""SELECT version, state, SHA2(draft,256), SHA2(report,256) FROM xmu_problem_build WHERE probid={pid};
                SELECT COUNT(*) FROM submission WHERE probid={pid}"""
    before = sql(state)
    page.goto(show)
    page.get_by_role('link', name='提交记录', exact=True).click()
    assert page.url == records
    expect(page.locator('.xmu-submission-list')).to_contain_text('暂无提交')
    for uploaded, verdict in [(False, 'accepted'), (True, 'wrong_answer')]:
        page.goto(show)
        page.locator('a[href="#submit_code"]').click()
        form = page.locator('#submit_code')
        expect(form).to_have_attribute('action', f'/team/p/{pid}/private-submit')
        page.select_option('#xmu-language-select', 'py3')
        if uploaded:
            form.locator('[data-source=file]').click()
            page.set_input_files('#answer', {'name': 'main.py', 'mimeType': 'text/plain', 'buffer': b'print(-1)'})
        else:
            form.locator('.monaco-editor').click()
            page.keyboard.insert_text('print(sum(map(int, input().split())))')
        form.locator('[type=submit]').click()
        page.wait_for_url(re.compile(re.escape(records) + r'/\d+$'))
        expect(page.locator('.xmu-submission-heading .status.' + verdict)).to_be_visible(timeout=30000)
        assert page.title().startswith('提交 #P')
        assert page.request.get(page.url + '?status_only=1').json()['state'] == 'done'
        expect(page.locator('.xmu-case')).to_have_count(4)
        assert not page.locator('.xmu-case [download]').count()
    detail = page.url
    page.get_by_role('link', name='提交记录', exact=True).click()
    expect(page.locator('.xmu-submission-records tbody tr')).to_have_count(2)
    assert sql(state) == before and sql(f'SELECT COUNT(*) FROM xmu_private_submission WHERE probid={pid}') == '2'
    return detail


def check_attachments(page, root, pid, sql):
    # 个人导入不会带入附件。只给本次待删除的合成题添加两个附件，覆盖长文件名。
    count = sql(f"""INSERT INTO problem_attachment (probid, name, type, mime_type)
               VALUES ({pid}, CONCAT(REPEAT('a', 230), '.txt'), 'txt', 'text/plain'),
                      ({pid}, CONCAT(REPEAT('附件', 36), '.txt'), 'txt', 'text/plain');
               INSERT INTO problem_attachment_content (attachmentid, content)
                   SELECT attachmentid, 'fixture' FROM problem_attachment WHERE probid={pid};
               SELECT ROW_COUNT()""")
    assert count == '2'
    page.goto(f'{root}/p/{pid}')
    menu = page.locator('.xmu-problem-attachments')
    expect(menu.locator('a')).to_have_count(2)
    button = menu.locator('summary')
    viewport = page.viewport_size
    for width in (320, 768, 1366):
        page.set_viewport_size({'width': width, 'height': 730})
        button.scroll_into_view_if_needed()
        button.press('Enter')
        panel = menu.locator('.menu')
        expect(panel).to_be_in_viewport(ratio=0.99)
        assert panel.evaluate("""el => {
            const {left, right} = el.getBoundingClientRect();
            return left >= 7 && right <= document.body.clientWidth - 7 &&
                el.scrollWidth <= el.clientWidth + 1 && document.documentElement.scrollWidth <= innerWidth;
        }"""), width
        page.keyboard.press('Tab')
        expect(menu.locator('a').first).to_be_focused()
        page.keyboard.press('Escape')
        expect(button).to_be_focused()
    for link in menu.locator('a').all():
        button.press('Enter')
        with page.expect_download() as download:
            link.press('Enter')
        assert download.value.suggested_filename == link.text_content().strip()
        assert download.value.path().read_bytes() == b'fixture'
    page.set_viewport_size(viewport)


def check_delete(page, root, pid):
    sql = preview_database(root)
    check_attachments(page, root, pid, sql)
    delete = page.get_by_role('button', name='删除题目', exact=True)
    dialog = page.locator('#delete-problem')
    target = f'{root}/team/p/{pid}/delete'
    fields = dialog.locator('form').evaluate('f => Object.fromEntries(new FormData(f))')
    assert fields['mode'] == 'delete'
    expect(dialog.locator('#delete-impact')).to_contain_text('无法恢复')
    for form in [fields, fields | {'_token': 'invalid', 'confirm': 'yes'}]:
        assert page.request.post(target, form=form, max_redirects=0).status == 403
    for mode in ['', 'remove']:
        assert page.request.post(target, form=fields | dict(mode=mode, confirm='yes'), max_redirects=0).status == 409
    sent = []
    page.on('request', lambda request: sent.append(request.url) if request.url == target else None)
    for key in ['Escape', 'Enter']:
        delete.press('Enter')
        expect(dialog.get_by_role('button', name='取消')).to_be_focused()
        assert dialog.evaluate('el => el.scrollWidth <= el.clientWidth && el.offsetWidth <= innerWidth')
        page.keyboard.press(key)
        expect(delete).to_be_focused()
    assert not sent and sql(f'SELECT COUNT(*) FROM xmu_private_submission WHERE probid={pid}') == '2'
    delete.click()
    with page.expect_navigation(url=root + '/p'):
        dialog.get_by_role('button', name='确认删除').click()
    assert sent == [target]
    assert sql(f"""SELECT COUNT(*) FROM problem WHERE probid={pid};
                   SELECT COUNT(*) FROM xmu_private_submission WHERE probid={pid}""").splitlines() == ['0', '0']


def check_replacement(page, root, pid, official):
    isolated(root)
    target = f'{root}/team/p/{pid}'
    detail = check_private_submission(page, root, pid)

    def upload(value):
        data = BytesIO()
        with ZipFile(data, 'w') as archive:
            archive.writestr('data/secret/sample1.in', value)
            archive.writestr('data/secret/sample1.ans', '7\n')
        return {'name': 'data.zip', 'mimeType': 'application/zip', 'buffer': data.getvalue()}

    def download():
        result = page.request.get(f'{root}/p/{pid}/testdata/download')
        assert result.ok
        with ZipFile(BytesIO(result.body())) as archive:
            return {name: archive.read(name) for name in archive.namelist()}

    page.goto(target + '/manage')
    assert page.url == target + '/edit'
    check_list_mark(page, root, pid, 'verified', hidden=False)
    original = download()
    assert len(original) == 2 * (official + 1)
    assert not page.locator('input[type=file]').count()
    form = page.locator('#problem_edit_form')
    token = form.locator('[name=_token]').input_value()
    # 缓存的旧版管理页不能借保存限制覆盖数据。
    old = page.request.post(target + '/manage', multipart={
        '_token': token, 'time_limit': '777', 'memory_limit': '64', 'testdata': upload('3 4\n'),
    }, max_redirects=0)
    assert old.status == 405 and download() == original
    trial = page.context.new_page()
    trial.goto(target + '/trial')
    expect(trial.locator('#trial-state')).to_have_text('验题通过')
    trial.click('#trial-change')
    page.fill('#time_limit', '1501')
    form.locator('#submit_button').click()
    expect(page.locator('.xmu-problem-meta')).to_contain_text('1501 ms')
    assert download() == original
    expect(page.locator('.xmu-problem-heading .xmu-build-state')).to_have_text('需重新验题')
    assert '旧版' in page.request.get(detail).text()
    check_list_mark(page, root, pid, 'stale', hidden=True)
    assert confirm_run(trial, 409)['stale']
    expect(trial.locator('#trial-error')).to_contain_text('已更改')
    expect(trial.locator('#trial-state')).to_have_text('需重新验题')
    expect(trial.locator('#trial-run')).to_be_disabled()
    expect(trial.locator('#trial-release')).to_be_hidden()
    assert not trial.locator('#trial-download').get_attribute('href')
    trial.close()
    page.get_by_role('link', name='测试数据', exact=True).click()
    url = target + '/testdata'
    page.wait_for_url(url)
    page.locator('.xmu-data-upload summary').click()
    fields = {name: page.locator(f'#form_upload [name={name}]').input_value() for name in ['revision', '_token']}
    direct = page.request.post(url, multipart={**fields, 'testdata_zip': upload('3 4\n')}, max_redirects=0)
    assert direct.ok and '确认替换' in direct.text() and download() == original
    preview = page.request.post(url, multipart={**fields, 'testdata_zip': upload('3 4\n'), 'action': 'preview'})
    assert preview.ok and preview.json()['samples'] == 0
    changed = page.request.post(url, multipart={**fields, 'testdata_zip': upload('2 5\n'),
                                                 'confirmation': preview.json()['confirmation']}, max_redirects=0)
    assert changed.ok and '重新选择数据包' in changed.text() and download() == original
    page.locator('#upload_file').set_input_files(upload('3 4\n'))
    page.set_viewport_size({'width': 320, 'height': 650})
    dialog = page.locator('#upload-confirm')
    page.locator('#form_upload [type=submit]').press('Enter')
    expect(dialog.locator('[value=cancel]')).to_be_focused()
    assert dialog.locator('tbody td').all_text_contents() == ['1', '0', str(official), '1']
    assert dialog.get_by_role('link', name='下载原数据').get_attribute('href') == f'/p/{pid}/testdata/download'
    assert dialog.evaluate('el => el.scrollWidth <= el.clientWidth && el.offsetWidth <= innerWidth')
    page.keyboard.press('Escape')
    assert download() == original
    page.locator('#form_upload [type=submit]').press('Enter')
    with page.expect_navigation():
        dialog.locator('[value=apply]').click()
    assert download() == {'1.in': b'3 4\n', '1.ans': b'7\n'}
    stale = page.request.post(url, multipart={**fields, 'testdata_zip': upload('2 5\n'), 'action': 'preview'})
    assert stale.status == 422
    page.goto(f'{root}/p/{pid}')
    assert not page.locator('.xmu-sample-title').count()
    expect(page.locator('.xmu-build-state')).to_have_text('需重新验题')
    page.goto(target + '/trial')
    expect(page.locator('#trial-report-title')).to_have_text('上次验题')
    expect(page.locator('#trial-report')).to_have_attribute('data-state', 'stale')
    expect(page.locator('#trial-release')).to_be_hidden()
    check_delete(page, root, pid)


def check(page, root, user, password, work=None):
    isolated(root)
    replies = iter([{'error': 'timeout'}])
    with mock_worker(root, lambda _: next(replies, {})) as calls:
        return check_build(page, root, user, password, work, calls)


def check_build(page, root, user, password, work, calls):
    page.set_default_timeout(12000)
    page.goto(root + '/login')
    page.fill('#username', user)
    page.fill('#inputPassword', password)
    page.click('#login')
    page.goto(root + '/p')
    page.locator('.xmu-new-problem summary').press('Enter')
    page.locator('.xmu-new-problem a[href="/team/p/new"]').press('Enter')
    page.wait_for_url(root + '/team/p/new')
    expect(page.locator('#problem_edit_form .monaco-editor')).to_have_count(4)
    expect(page.locator('#public-samples')).to_be_visible()
    assert not page.locator('#sample-notes, [name=example], [name=link_samples], #samples .statement-notice').count()
    page.fill('#title', '整数求和')
    page.fill('#time_limit', '1300')
    page.fill('#memory_limit', '384')
    page.evaluate('fields => monaco.editor.getModels().forEach((m,i) => m.setValue(fields[i]))',
                  ['给定两个整数，求它们的和。子任务 1 占 30% 分数。', '输入两个整数。', '输出它们的和。',
                   '每个整数不超过 100。'])
    page.fill('[name="sample_input[]"]', '1 2')
    # 提交失败后不再打字，离开时也应保留刚才的输入。
    page.get_by_role('button', name='保存并进入验题').click()
    expect(page.locator('#problem_edit_form[data-unsaved]')).to_be_visible()
    expect(page.locator('[name="sample_output[]"]')).to_be_focused()
    prompts = []

    def stay(dialog):
        prompts.append(dialog.type)
        dialog.dismiss()

    page.once('dialog', stay)
    page.get_by_role('link', name='返回题库', exact=True).click()
    assert prompts == ['beforeunload']
    expect(page.locator('#title')).to_have_value('整数求和')
    expect(page.locator('#problem_edit_form .monaco-editor')).to_have_count(4)
    page.fill('[name="sample_output[]"]', '3')
    page.click('#preview_tab')
    expect(page.locator('[data-preview-body]')).to_contain_text('样例输出')
    assert page.locator('[data-preview-body] pre').all_text_contents() == ['1 2\n', '3\n']
    assert not page.locator('#pv-lint, [data-lint-url]').count()
    page.get_by_role('button', name='保存并进入验题').click()
    page.wait_for_url(re.compile('/team/p/[0-9]+/trial$'))
    url = page.url
    pid = int(url.split('/')[-2])
    check_list_mark(page, root, pid, '', hidden=True)
    assert not page.locator('#trial-keep').count()
    assert page.locator('#trial').get_attribute('data-linked') == '1'
    expect(page.locator('.trial-samples')).to_contain_text('1 2')
    samples = page.locator('#trial-toggle-samples')
    expect(samples).to_have_attribute('aria-expanded', 'false')
    expect(page.locator('#trial-preview')).to_be_hidden()
    samples.press('Enter')
    expect(samples).to_have_attribute('aria-expanded', 'true')
    sample_in = page.locator('#trial-preview [name="sample_input[]"]')
    sample_out = page.locator('#trial-preview [name="sample_output[]"]')
    expect(sample_in).to_have_value('1 2\n')
    expect(sample_out).to_have_value('3\n')
    sample_in.fill('3 4')
    expect(page.locator('#trial-run')).to_be_disabled()
    page.once('dialog', stay)
    page.get_by_role('link', name='编辑题面').click()
    assert prompts == ['beforeunload', 'beforeunload']
    page.click('#trial-cancel-samples')
    expect(sample_in).to_have_value('1 2\n')
    expect(samples).to_be_focused()
    samples.press('Space')
    expect(page.locator('#trial-preview')).to_be_hidden()
    assert not page.locator('#trial a[href*="#samples"]').count()
    page.get_by_role('link', name='编辑题面').click()
    expect(page.locator('#public-samples')).to_be_visible()
    expect(page.locator('[name="sample_input[]"]')).to_have_value('1 2\n')
    expect(page.locator('[name="sample_output[]"]')).to_have_value('3\n')
    assert page.input_value('#time_limit') == '1300' and page.input_value('#memory_limit') == '384'
    assert not page.locator('#sample-notes, [name=example], [name=link_samples], #samples .statement-notice').count()
    page.get_by_role('button', name='保存并返回验题').click()
    page.wait_for_url(url)
    expect(page.locator('#trial-issues summary')).to_contain_text('题面检查')
    page.locator('#trial-issues summary').click()
    expect(page.locator('#trial-issues li').first).to_be_visible()
    expect(page.locator('#trial .monaco-editor')).to_have_count(0)
    token = page.locator('#trial').get_attribute('data-token')
    assert page.request.post(url, form={'action': 'run', '_token': 'bad'}).status == 403
    denied = page.request.post(url, form={'action': 'run', '_token': token})
    assert denied.status == 422 and 'AI' in denied.json()['error']
    sample_form = {
        'action': 'samples', '_token': token, 'count': '1', 'confirm': 'yes', 'version': '0',
        'fingerprint': page.locator('#trial').get_attribute('data-fingerprint'),
        'revision': page.locator('#trial-samples').get_attribute('data-revision'),
        'impact': page.locator('#trial').get_attribute('data-impact'),
        'sample_input[]': '9 9', 'sample_output[]': '18',
    }
    for key, value in [('_token', 'bad'), ('confirm', ''), ('count', '0'), ('version', '1'),
                       ('revision', 'bad'), ('impact', 'bad'), ('fingerprint', 'bad')]:
        result = page.request.post(url, form={**sample_form, key: value})
        assert result.status == (403 if key == '_token' else 422), (key, result.status)
    assert page.request.get(url + '?download=0', max_redirects=0).status == 302

    def fold(selector, opened):
        block = page.locator(selector)
        if block.evaluate('el => el.open') != opened:
            block.locator('summary').press('Enter')
        expect(block).to_have_js_property('open', opened)

    # 编辑器挂载前原生输入框会短暂可见，仅在主动中断加载时用它。
    fallback_mode = False

    def code(role, text, index=0):
        block = open_source(page, role, index)
        block.locator('[data-language]').select_option('py3')
        if fallback_mode:
            block.locator('.trial-fallback').fill(text)
            return
        editor = block.locator('.monaco-editor')
        editor.click()
        page.keyboard.press('Control+a')
        page.keyboard.insert_text(text)
        page.keyboard.press('Tab')
        assert not editor.evaluate('el => el.contains(document.activeElement)')

    correct = 'a,b=map(int,input().split())\nprint(a+b)'

    def companion(index, expected):
        block = page.locator('[data-source=trial]').nth(index)
        code('trial', correct if expected == 'ac' else 'print(-1)', index)
        block.locator('[data-expected]').select_option(expected)

    def sum_tools(seed):
        page.click('[data-add=validator]')
        code('validator', 'import sys\nsys.exit(0 if len(sys.stdin.read().split()) == 2 else 1)')
        code('generator', 'import sys\nprint(*sys.argv[1:])')
        page.fill('#trial-seeds', seed)
        for i, expected in enumerate(['wa', 'ac']):
            page.click('[data-add=trial]')
            companion(i, expected)

    def run(state):
        count = len(calls)
        task = confirm_run(page)
        if work:
            work()
        assert wait_for_build(page, url, task['id'])['state'] == state
        expect(page.locator('#trial-message')).to_have_attribute('data-state', state, timeout=12000)
        if state == 'failed' and page.request.get(url + '/assist').json()['state'] == 'ready':
            editor = page.get_by_role('button', name='编辑原稿')
            expect(editor).to_be_visible()
            expect(page.locator('#trial-run')).to_be_hidden()
            editor.click()
            expect(page.locator('#trial-fields')).to_be_visible()
        assert len(calls) == count + 1

    def layout():
        for width in (320, 390, 768, 1440):
            page.set_viewport_size({'width': width, 'height': 760})
            page.wait_for_function("""() => [...document.querySelectorAll('#trial .monaco-editor')].filter(el => el.offsetWidth).every(el => {
                const box = el.closest('.trial-code').getBoundingClientRect()
                const area = el.getBoundingClientRect()
                return Math.abs(area.width - box.width) <= 3 && area.top >= box.top + 6 && area.bottom <= box.bottom - 6
            })""")
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
            assert page.locator('#trial-toggle-samples').evaluate("""button => {
                const label = document.createRange()
                label.selectNodeContents(button.firstChild)
                return label.getClientRects().length === 1 && button.scrollWidth <= button.clientWidth + 1
            }"""), width
            assert page.locator('#trial-inputs').evaluate("""inputs =>
                inputs.getBoundingClientRect().top > document.querySelector('#trial-samples').getBoundingClientRect().bottom
            """), width
            assert page.locator('.trial-usage:visible').evaluate_all("""groups => groups.every(group => {
                const boxes = [...group.children].map(item => item.getBoundingClientRect())
                return boxes.every((box, i) => !i || boxes[i-1].right < box.left || boxes[i-1].bottom < box.top)
            })"""), width
            assert page.locator('.trial-pair:visible, #trial-preview .statement-pair:visible').evaluate_all("""pairs => pairs.every(pair => {
                const [a,b] = [...pair.querySelectorAll('textarea')].map(el => el.getBoundingClientRect())
                return a.right < b.left && b.right <= pair.getBoundingClientRect().right + 1
            })""")
            save_samples = page.locator('#trial-save-samples')
            if save_samples.is_visible():
                assert save_samples.evaluate("""button => {
                    button.scrollIntoView({block: 'end', behavior: 'instant'})
                    const bounds = button.getBoundingClientRect()
                    return button.contains(document.elementFromPoint(bounds.x + bounds.width / 2, bounds.bottom - 2))
                }""")

    solution = open_source(page).locator('.trial-code')
    fold('#trial-inputs', True)
    layout()
    expect(solution.locator('.margin-view-overlays .line-numbers').first).to_be_visible()
    expect(page.locator('#trial .trial-hint, #trial-fields textarea[placeholder]')).to_have_count(0)
    expect(page.locator('#trial-inputs')).to_have_js_property('open', True)
    expect(page.locator('#trial-manual .trial-pair')).to_have_count(1)
    expect(page.locator('#trial-manual input[type=checkbox]')).to_have_count(0)
    expect(page.locator('#trial-data-warning')).to_be_hidden()
    expect(page.locator('#trial-seeds')).to_be_hidden()
    expect(page.locator('#trial-program-files')).to_have_count(0)
    expect(page.locator('#trial-save, #trial-assist')).to_have_count(0)
    expect(page.locator('#trial-toolkit, a[href*="/trial/toolkit"]')).to_have_count(0)
    expect(page.locator('#trial-run')).to_have_text('AI 补全并验题')
    page.click('#trial-run')
    expect(page.locator('#assist-confirm [value=cancel]')).to_be_focused()
    page.keyboard.press('Escape')
    expect(page.locator('#trial-run')).to_be_focused()
    assert not calls and page.request.get(url + '?status=1').json()['state'] == 'new'
    code('solution', 'print(sum(map(int, input().split())))')
    expect(page.locator('#trial-run')).to_have_text('开始验题')
    expect(page.locator('#trial-error')).to_be_hidden()
    fold('[data-source=generator]', True)
    expect(page.locator('#trial-manual')).to_be_visible()
    expect(page.locator('[data-source=generator] #trial-seeds')).to_be_visible()
    page.locator('[data-source="generator"] [type=file]').set_input_files({
        'name': 'gen.py', 'mimeType': 'text/plain', 'buffer': b'import sys\nn = int(sys.argv[1])\nprint(n,n)',
    })
    expect(page.locator('[data-source="generator"] [data-language]')).to_have_value('py3')
    page.fill('#trial-seeds', '5\n11\n15')
    expect(page.locator('[data-source=generator] [data-code-state]')).to_have_text('3 个正式点')
    expect(page.locator('#trial-data-summary')).to_contain_text('1 组样例、3 个正式点')
    page.click('[data-add=validator]')
    code('validator', 'import sys\na=list(map(int,sys.stdin.read().split()))\nsys.exit(0 if len(a)==2 and max(a)<=100 else 1)')
    page.click('[data-add=trial]')
    code('trial', 'print(sum(map(int, input().split())))')
    page.click('[data-add=trial]')
    companion(1, 'ac')
    source = 'monaco.editor.getModels().map(model => model.getValue())'
    before = page.evaluate(source)
    manual_input = page.locator('#trial-manual textarea').first
    manual_input.fill('20 1')
    page.click('#trial-add-sample')
    expect(sample_in.nth(1)).to_be_focused()
    long_input = '7' + ' ' * 180 + '2'
    sample_in.nth(1).fill(long_input)
    page.click('#trial-save-samples')
    expect(page.locator('#trial-sample-error')).to_contain_text('样例 2')
    expect(sample_out.nth(1)).to_be_focused()
    sample_out.nth(1).fill('9')
    layout()
    page.locator('#trial-samples').evaluate("""form => {
        for (const name of ['title', 'description', 'time_limit', 'memory_limit', 'draft']) {
            const extra = document.createElement('input')
            extra.type = 'hidden'
            extra.name = name
            extra.value = '12345'
            form.append(extra)
        }
    }""")
    page.click('#trial-save-samples')
    expect(page.locator('#trial-run')).to_be_enabled()
    expect(sample_in.nth(1)).to_have_value(long_input + '\n')
    expect(page.locator('#trial-data-summary')).to_contain_text('2 组样例、4 个正式点')
    assert page.url == url and page.evaluate(source) == before
    expect(manual_input).to_have_value('20 1')
    expect(page.locator('#trial-seeds')).to_have_value('5\n11\n15')
    assert page.request.post(url, form=sample_form).status == 422
    page.get_by_role('button', name='移除样例 2').click()
    page.click('#trial-save-samples')
    expect(page.locator('#trial-sample-confirm')).to_be_visible()
    page.keyboard.press('Escape')
    page.click('#trial-cancel-samples')
    expect(sample_in.nth(1)).to_have_value(long_input + '\n')
    page.get_by_role('button', name='移除样例 2').click()
    page.click('#trial-save-samples')
    page.click('#trial-sample-confirm [value=save]')
    expect(page.locator('#trial-run')).to_be_enabled()
    expect(sample_in).to_have_value('1 2\n')
    expect(page.locator('#trial-report #trial-release')).to_have_count(1)
    assert page.url == url and page.evaluate(source) == before
    expect(manual_input).to_have_value('20 1')
    manual_input.fill('')
    expect(page.locator('#trial-data-summary')).to_contain_text('1 组样例、3 个正式点')
    # 起始回包丢失，首次补查仍返回旧状态。只可继续查询，不可重发。
    attempts = []

    def drop_success(route):
        attempts.append(route.request.method)
        if len(attempts) == 1:
            assert route.fetch().ok
            route.abort()
        else:
            route.fulfill(json={'state': 'none'})

    other = page.context.new_page()
    other.route('**/vs/loader.js*', lambda route: route.abort())
    other.goto(url)
    local = open_source(other).locator('.trial-fallback')
    local.fill('print(42)')
    page.route(url + '/assist', drop_success, times=2)
    page.click('#trial-run')
    page.click('#assist-confirm [value=run]')
    expect(page.locator('#assist-progress')).to_have_attribute('data-state', 'failed', timeout=20000)
    assert attempts == ['POST', 'GET']
    expect(page.locator('#trial-program-files, #trial a[href*="programs=1"]')).to_have_count(0)
    assert 'id="trial-fields"' in page.request.get(url + '?programs=1').text()
    status = page.request.get(url + '?status=1').json()
    assert status['version'] == 1 and status['state'] == 'draft' and len(calls) == 1
    assert confirm_run(other, 409)['stale']
    expect(other.locator('#trial-error')).to_contain_text('草稿')
    expect(other.locator('#trial-state')).to_be_hidden()
    expect(other.locator('#trial-run')).to_be_disabled()
    expect(local).to_have_value('print(42)')
    other.close()
    page.reload()
    job = json.loads(page.locator('#trial-job').text_content())
    assert job['draft']['seeds'] == '5\n11\n15'
    previous = page.request.post(url, form={'action': 'save', '_token': token, 'version': '1',
                                           'draft': json.dumps(job['draft'])})
    assert previous.ok and previous.json()['version'] == 2
    assert confirm_run(page, 409)['stale'] and len(calls) == 1
    expect(page.locator('#trial-run')).to_be_disabled()
    expect(page.locator('#trial-state')).to_be_hidden()
    page.goto(f'{root}/team/p/{pid}/edit')
    page.fill('#time_limit', '1357')
    page.click('#submit_button')
    expect(page.locator('.xmu-problem-meta')).to_contain_text('1357 ms')
    expect(page.locator('.xmu-problem-meta')).to_contain_text('384 MiB')
    response = page.goto(url)
    assert page.evaluate("""html => new DOMParser().parseFromString(html, 'text/html')
        .querySelector('#trial-state').hidden""", response.text())
    expect(page.locator('#trial-message')).to_have_text('题目已更改，请核对草稿。')
    expect(page.locator('#trial-state')).to_be_hidden()
    expect(page.locator('#trial-run')).to_be_enabled()
    expect(page.locator('#trial [data-source]')).to_have_count(5)
    expect(page.locator('.trial-heading')).to_contain_text('整数求和')
    expect(page.locator('#trial')).to_have_attribute('data-timelimit', '1357')
    fold('[data-source=generator]', True)
    assert page.locator('#trial-seeds').input_value() == '5\n11\n15'
    page.fill('#trial-seeds', '5\n\n999\n15')
    fold('[data-source=generator]', False)
    run('failed')
    expect(page.locator('#trial-state')).to_have_text('验题未通过')
    expect(page.locator('#trial-verdict')).to_contain_text('校验器')
    expect(page.locator('#trial-release')).to_be_hidden()
    expect(page.locator('#trial-change')).to_have_text('修改生成参数')
    page.click('#trial-change')
    expect(page.locator('#trial-seeds')).to_be_focused()
    page.keyboard.insert_text('11')
    assert page.input_value('#trial-seeds') == '5\n\n11\n15'
    run('failed')
    expect(page.locator('#trial-summary')).to_contain_text('全部通过（未命中 WA）')
    expect(page.locator('#trial-summary')).to_contain_text('题面检查')
    expect(page.locator('#trial-apply')).to_be_hidden()
    # 正解在长表末尾答错时，表格定位到首个异常点。切换筛选保留已展开的详情。
    companion(1, 'wa')
    code('trial', 'a,b = map(int,input().split())\nprint(a+b if a!=15 else a)')
    expected = page.locator('[data-source=trial] [data-expected]').first
    expected.select_option('ac')
    page.fill('#trial-seeds', '\n'.join(map(str, range(1, 16))))
    run('failed')
    only_errors = page.get_by_role('checkbox', name='只看异常点')
    expect(only_errors).to_be_visible()
    failed = page.locator('#trial-table').get_by_role('button', name='正式点 15', exact=True)
    expect(failed).to_have_attribute('aria-expanded', 'true')
    assert failed.evaluate("""button => {
        const box = button.getBoundingClientRect()
        const header = button.closest('table').querySelector('th').getBoundingClientRect()
        return box.top >= header.bottom && box.bottom <= button.closest('.trial-scroll').getBoundingClientRect().bottom
    }""")
    expect(page.locator('#trial-table .trial-row-fail')).to_have_count(1)
    only_errors.press('Space')
    expect(page.locator('#trial-table tbody tr:visible')).to_have_count(2)
    expect(failed).to_be_visible()
    expect(page.locator('#trial-table .trial-detail:visible')).to_contain_text('实际输出')
    only_errors.press('Space')
    expect(page.locator('#trial-table tbody tr:visible')).to_have_count(17)
    expect(failed).to_have_attribute('aria-expanded', 'true')
    page.fill('#trial-seeds', '5\n\n11\n15')
    expected.select_option('wa')
    code('trial', 'a,b = map(int,input().split())\nprint(a+b if a!=b else a)')
    companion(1, 'ac')
    run('ready')
    expect(page.locator('#trial-state')).to_have_text('草稿通过')
    check_list_mark(page, root, pid, 'ready', hidden=True)
    expect(only_errors).to_be_hidden()
    expect(page.locator('#trial-report #trial-release')).to_be_visible()
    expect(page.locator('.trial-actions #trial-release')).to_have_count(0)
    expect(page.locator('#trial-table .trial-row-fail')).to_have_count(0)
    expect(page.locator('#trial-table tbody')).to_have_count(4)
    expect(page.locator('#trial-points')).to_have_js_property('open', False)
    page.locator('#trial-summary').get_by_role('button', name='正式点 1', exact=True).press('Enter')
    expect(page.locator('#trial-points')).to_have_js_property('open', True)
    expect(page.locator('#trial-table')).to_contain_text('实际输出')
    assert page.locator('#trial-table tbody tr:visible pre').all_text_contents() == ['5 5\n', '10\n', '5\n']
    expect(page.locator('#trial-table')).to_contain_text('第 1 项，预期 10，实际 5')
    page.click('#trial-change')
    page.set_viewport_size({'width': 320, 'height': 650})
    assert page.locator('.trial-actions').evaluate('el => el.offsetHeight < 110')
    page.set_viewport_size({'width': 1440, 'height': 760})
    samples.click()
    sample_in.fill('3 4')
    expect(page.locator('#trial-state')).to_have_text('需重新验题')
    expect(page.locator('#trial-report-title')).to_have_text('上次验题')
    expect(page.locator('#trial-report')).to_have_attribute('data-state', 'stale')
    expect(page.locator('#trial-release')).to_be_hidden()
    assert not page.locator('#trial-download').get_attribute('href')
    page.click('#trial-cancel-samples')
    expect(page.locator('#trial-state')).to_have_text('草稿通过')
    page.locator('#trial-back-report').press('Enter')
    expect(page.locator('#trial-report')).to_be_focused()
    expect(page.locator('#trial-release')).to_be_visible()
    page.click('#trial-change')
    fold('[data-source=generator]', True)
    page.focus('#trial-seeds')
    page.keyboard.press('End')
    page.keyboard.insert_text('0')
    expect(page.locator('#trial-release')).to_be_hidden()
    expect(page.locator('#trial-report-title')).to_have_text('上次验题')
    expect(page.locator('#trial-report')).to_be_hidden()
    page.keyboard.press('Control+z')
    layout()
    page.locator('#trial-back-report').press('Enter')
    expect(page.locator('#trial-release')).to_be_visible()
    expect(page.locator('#trial-table tbody tr:visible pre').first).to_be_visible()
    for width in [320, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 760})
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), width
        if width <= 390:
            assert page.locator('#trial-summary .trial-check-metrics > span:first-child').first.evaluate("""metric => {
                const name = metric.closest('li').querySelector('strong');
                const range = document.createRange();
                range.selectNodeContents(metric);
                return Math.abs(range.getBoundingClientRect().left - name.getBoundingClientRect().left) <= 1;
            }"""), width
    status = page.request.get(url + '?status=1')
    assert 'draft' not in status.json() and 'no-store' in status.headers['cache-control']
    expect(page.locator('#trial-release a')).to_have_text('下载验题包')
    expect(page.get_by_role('link', name='出题文件')).to_have_count(0)
    assert page.request.get(url + '/toolkit?version=1', max_redirects=0).status == 404
    result = page.request.get(root + page.locator('#trial-download').get_attribute('href'))
    assert result.ok and 'no-store' in result.headers['cache-control']
    with ZipFile(BytesIO(result.body())) as package:
        assert package.testzip() is None and len(package.namelist()) == 11
        assert package.read('data/sample/0001.ans') == b'3\n'
        assert package.read('data/sample/0001.in') == b'1 2\n'
        assert package.read('problem_statement/problem.html').count(b'<pre>1 2\n</pre>') == 1
        assert b'1.357' in package.read('domjudge-problem.ini') and b'384' in package.read('problem.yaml')
        assert package.read('data/secret/0002.ans') == b'10\n'
        assert not any(name.endswith(('.py', '.cpp')) for name in package.namelist())
    old = str(status.json()['version'])
    assert page.request.post(url, form={'action': 'apply', '_token': token, 'version': old}).status == 422
    page.click('#trial-apply')
    expect(page.locator('#trial-confirm')).to_contain_text('新增 3 个正式点，公开样例共 1 组')
    expect(page.locator('#trial-confirm')).not_to_contain_text('替换')
    expect(page.locator('#trial-confirm button[value=cancel]')).to_be_focused()
    page.keyboard.press('Escape')
    assert page.request.get(url + '?status=1').json()['state'] == 'ready'
    page.click('#trial-apply')
    with page.expect_navigation():
        page.click('#trial-confirm button[value=apply]')
    expect(page.locator('#trial-message')).to_have_attribute('data-state', 'applied')
    expect(page.locator('#trial-message')).to_have_text('数据已应用')
    expect(page.locator('#trial-state')).to_have_text('验题通过')
    # 普通校验错误保留结果，无法核实版本时则暂停旧页操作。
    page.click('#trial-change')
    page.route(url + '/assist', lambda route: route.fulfill(status=422, headers={'Cache-Control': 'no-store'},
                                                            json={'error': '暂时无法验题。'}), times=2)
    confirm_run(page, 422)
    expect(page.locator('#trial-error')).to_have_text('暂时无法验题。')
    expect(page.locator('#trial-state')).to_have_text('验题通过')
    page.click('#trial-back-report')
    expect(page.locator('#trial-release')).to_be_visible()
    page.click('#trial-change')
    expect(page.locator('#trial-run')).to_be_enabled()
    page.route(url + '?status=1', lambda route: route.abort(), times=1)
    confirm_run(page, 422)
    expect(page.locator('#trial-message')).to_contain_text('刷新')
    expect(page.locator('#trial-run')).to_be_disabled()
    expect(page.locator('#trial-release')).to_be_hidden()
    states = page.request.get(f'{root}/team/p/build-states?ids={pid}')
    assert states.ok and 'no-store' in states.headers['cache-control']
    assert states.json()[str(pid)][:2] == ['applied', '验题通过']
    assert len(states.json()[str(pid)]) == 3
    assert page.request.get(root + '/team/p/build-states?ids=' + ','.join(['1'] * 51)).status == 400
    assert page.input_value('#trial-keep') == 'none'
    assert page.request.get(url + '?download=' + old, max_redirects=0).status == 302
    expect(page.locator(f'a[href="/p/{pid}"]')).to_have_count(1)
    page.get_by_role('link', name='返回题目', exact=True).click()
    expect(page.locator('.xmu-build-state')).to_have_text('验题通过')
    expect(page.get_by_role('link', name='验题', exact=True)).to_be_visible()
    assert page.locator('a[href$="/trial"]').count() == 1
    expect(page.locator('.xmu-author-tools a.basic.primary[href$="/trial"]')).to_have_count(1)
    expect(page.locator('.xmu-problem-actions').get_by_role('link', name='提交记录')).to_have_count(1)
    expect(page.locator('.xmu-author-tools details')).to_have_count(0)
    expect(page.get_by_role('button', name='删除题目')).to_be_visible()
    page.goto(root + f'/p?q=%23{pid}')
    assert page.locator('.xmu-problemset-page th').all_inner_texts()[-3:] == ['验题', '通过', '提交']
    row = page.locator(f'[data-xmu-prob-row="{pid}"]')
    expect(row.locator('.xmu-problem-link')).not_to_contain_text('验题通过')
    badge = row.locator('td:nth-last-child(3) [data-build-check]')
    expect(badge).to_have_accessible_name('验题通过')
    expect(badge.locator('.checkmark.icon')).to_be_visible()
    check_list_mark(page, root, pid, 'applied', hidden=False)
    # 恢复旧的浏览器快照时只刷新标识，不能覆盖搜索框或导致整页重新加载。
    badge.evaluate("""el => {
        el.dataset.state = 'stale';
        el.hidden = true;
        window.dispatchEvent(new PageTransitionEvent('pageshow', {persisted: true}));
    }""")
    expect(badge.locator('.checkmark.icon')).to_be_visible()
    expect(badge).to_have_attribute('data-state', 'applied')
    expect(page.locator('.xmu-problem-tools input[type=search]')).to_have_value(f'#{pid}')
    # 仅对本次合成题移除新版证据，复现已应用的旧报告和浏览器缓存中的绿勾。
    saved = page.request.get(url + '?status=1').json()
    assert saved['verification'] == {'state': 'applied', 'missing': []}
    request = saved['lastRequest']
    assert re.fullmatch('[0-9a-f]{32}', request)
    cached = page.context.new_page()
    cached.goto(url)
    expect(cached.locator('#trial-state')).to_have_text('验题通过')
    sql = preview_database(root)
    assert sql(f"""UPDATE xmu_problem_build SET report=JSON_REMOVE(report, '$.qualification')
                   WHERE probid={pid} AND state='applied' AND JSON_VALUE(draft, '$.lastRequest')='{request}';
                   SELECT ROW_COUNT()""") == '1'
    page.evaluate("window.dispatchEvent(new PageTransitionEvent('pageshow', {persisted: true}))")
    expect(badge).to_have_attribute('data-state', 'unverified')
    expect(badge).to_be_hidden()
    check_list_mark(page, root, pid, 'unverified', hidden=True)
    cached.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(cached.locator('#trial-state')).to_have_text('待复检')
    cached.close()
    page.goto(f'{root}/p/{pid}')
    expect(page.locator('.xmu-build-state')).to_have_text('待复检')
    legacy = page.goto(url)
    assert page.evaluate("""html => new DOMParser().parseFromString(html, 'text/html')
        .querySelector('#trial-state').dataset.state""", legacy.text()) == 'unverified'
    expect(page.locator('#trial-state')).to_have_text('待复检')
    expect(page.locator('#trial-missing')).to_contain_text('本轮 AI 检查')
    expect(page.locator('#trial-run')).to_be_visible()
    expect(page.locator('#trial-apply')).to_be_hidden()
    expect(page.locator('#trial-download')).to_be_visible()
    count = len(calls)
    page.click('#trial-run')
    page.keyboard.press('Escape')
    assert len(calls) == count and page.request.get(url + '?status=1').json()['version'] == saved['version']
    page.goto(root + '/team/p/new?mode=zip')
    page.locator('.ui.form input[type=file]').set_input_files({
        'name': 'problem.zip', 'mimeType': 'application/zip', 'buffer': result.body(),
    })
    page.get_by_role('button', name='导入题面和数据').click()
    page.wait_for_url(re.compile('/p/[0-9]+$'))
    assert page.url != root + f'/p/{pid}'
    page.locator('a[href$="/trial"]').click()
    expect(page.locator('#trial-keep option:checked')).to_contain_text('3 个正式点')
    page.click('#trial-run')
    expect(page.locator('#assist-confirm [name=generate], #assist-checker-mode')).to_have_count(0)
    page.keyboard.press('Escape')
    expect(page.locator('.trial-samples')).to_contain_text('1 2')
    # 有正式点时只展开标程。单纯查看辅助项不应产生未保存的草稿。
    expect(page.locator('#trial-fields details[open]')).to_have_count(0)
    expect(page.locator('#trial .monaco-editor')).to_have_count(0)
    expect(page.locator('#trial-manual .trial-pair')).to_have_count(0)
    expect(page.locator('#trial-data-summary')).to_be_hidden()
    fold('#trial-inputs', True)
    expect(page.locator('#trial-manual .trial-pair')).to_have_count(1)
    fold('#trial-inputs', False)
    expect(page.locator('#trial-message')).not_to_contain_text('未保存')
    page.select_option('#trial-keep', 'none')
    expect(page.locator('#trial-data-warning')).to_be_hidden()
    page.select_option('#trial-keep', 'all')
    expect(page.locator('#trial-message')).not_to_contain_text('未保存')
    # 资源中断时，原生输入框可独立保存和验题。
    fallback_mode = True
    page.route('**/vs/loader.js*', lambda route: route.abort(), times=1)
    page.reload()
    fallback = open_source(page).locator('.trial-fallback')
    fallback.fill('print(sum(map(int, input().split())))')
    page.locator('[data-source=solution] [data-language]').select_option('py3')
    # 生成器命中已导入的原正式点，保留其答案，不重复计数。
    sum_tools('5 5')
    fallback_mode = False
    url = page.url
    run('ready')
    check_replacement(page, root, int(url.split('/')[-2]), 3)

    # 在手机视口混用公开样例、手填正式点和生成器，检查每个纠错入口都指向原字段。
    page.set_viewport_size({'width': 320, 'height': 650})
    page.goto(root + '/team/p/new')
    expect(page.locator('#problem_edit_form .monaco-editor')).to_have_count(4)
    page.fill('#title', '多组样例定位')
    page.evaluate("monaco.editor.getModels()[0].setValue('给定两个整数，求它们的和。')")
    for i in range(1, 9):
        if i > 1:
            page.click('[data-sample-add]')
        page.locator('[name="sample_input[]"]').last.fill(f'{i} 2')
        page.locator('[name="sample_output[]"]').last.fill(str(i + 2) if i < 8 else '7')
    page.click('#submit_button')
    page.wait_for_url(re.compile('/team/p/[0-9]+/trial$'))
    url = page.url
    code('solution', 'print(sum(map(int, input().split())))')
    fold('#trial-inputs', True)
    page.locator('.trial-pair textarea').first.fill('10 2')
    sum_tools('15 2')
    run('failed')
    verdict = page.locator('#trial-verdict').inner_text()
    assert '样例 8' in verdict and verdict.count('预期') == verdict.count('实际') == 1
    page.click('#trial-edit-sample')
    last = page.locator('[name="sample_output[]"]').nth(7)
    expect(last).to_be_focused()
    expect(last).to_be_in_viewport(ratio=1)
    page.keyboard.insert_text('10')
    page.click('#trial-save-samples')
    expect(page.locator('#trial-report-title')).to_have_text('上次验题')
    expect(page.locator('#trial-report')).to_have_attribute('data-state', 'stale')
    expect(page.locator('#trial-run')).to_be_enabled()
    expect(last).to_have_value('10\n')
    assert page.url == url
    fold('#trial-inputs', True)
    page.click('[data-add=manual]')
    manual = page.locator('.trial-pair textarea')
    manual.nth(2).fill('1 2')
    manual.nth(3).fill('8')
    expect(page.locator('#trial-manual-count')).to_have_text('2 组')
    fold('#trial-inputs', False)
    code('generator', "print('15 2')")
    page.fill('#trial-seeds', '15 2')
    run('failed')
    page.click('#trial-change')
    expect(manual.nth(2)).to_be_focused()
    page.keyboard.insert_text('12 2')
    expect(page.locator('#trial-seeds')).to_have_value('15 2')
    expect(page.locator('#trial-seeds')).to_be_visible()
    fold('#trial-inputs', False)
    run('failed')
    expect(page.locator('#trial-verdict')).to_contain_text('正式点 2')
    page.click('#trial-change')
    expect(manual.nth(3)).to_be_focused()
    expect(manual.nth(3)).to_be_in_viewport(ratio=1)
    page.keyboard.insert_text('14')
    run('ready')

    # 模拟旧版保存的混合草稿，确保手填点的顺序、公开范围和应用后的重跑结果不变。
    page.reload()
    job = json.loads(page.locator('#trial-job').text_content())
    cases = job['draft']['manual']
    assert [case['sample'] for case in cases] == [False, False]
    cases.insert(1, {'input': '11 2', 'output': '13', 'sample': True})
    response = page.request.post(url, form={
        'action': 'save', '_token': page.locator('#trial').get_attribute('data-token'),
        'version': str(job['version']), 'draft': json.dumps(job['draft']),
    })
    assert response.ok
    page.reload()
    fold('#trial-inputs', True)
    expect(page.locator('#trial-manual [data-name]')).to_have_text([
        '手填数据 1', '手填数据 2（公开样例草稿）', '手填数据 3',
    ])
    expect(page.locator('#trial-manual input[type=checkbox]')).to_have_count(0)
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
    page.click('[data-add=manual]')
    manual.nth(6).fill('13 2')
    cases.append({'input': '13 2', 'output': '', 'sample': False})
    expect(page.locator('#trial-data-summary')).to_contain_text('9 组样例、4 个正式点')
    run('ready')
    page.reload()
    assert json.loads(page.locator('#trial-job').text_content())['draft']['manual'] == cases
    page.click('#trial-apply')
    expect(page.locator('#trial-confirm')).to_contain_text('新增 4 个正式点，公开样例共 9 组')
    with page.expect_navigation():
        page.click('#trial-confirm button[value=apply]')
    expect(page.locator('#trial-message')).to_have_attribute('data-state', 'applied')
    assert json.loads(page.locator('#trial-job').text_content())['draft']['manual'] == [
        case for case in cases if not case['sample']
    ]
    page.click('#trial-change')
    expect(page.locator('#trial-toggle-samples')).to_contain_text('9 组')
    run('ready')
    expect(page.locator('#trial-points-summary')).to_contain_text('9 组样例、4 个正式点')
    # 已有正式点时仍需说明替换范围并可备份，取消不改变原数据。
    page.click('#trial-change')
    fold('#trial-inputs', True)
    page.click('[data-add=manual]')
    page.locator('#trial-manual .trial-pair').last.locator('textarea').first.fill('21 2')
    run('ready')
    page.click('#trial-apply')
    modal = page.locator('#trial-confirm')
    expect(modal).to_contain_text('将替换全部旧数据')
    expect(modal.get_by_role('link', name='下载原数据')).to_be_visible()
    assert modal.locator('tbody td').all_text_contents() == ['9', '9', '4', '5']
    expect(modal.locator('[value=cancel]')).to_be_focused()
    page.keyboard.press('Escape')
    page.reload()
    expect(page.locator('#trial')).to_have_attribute('data-tests', '4')
    expect(page.locator('#trial-apply')).to_be_visible()
    return pid


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True)
    parser.add_argument('--username', required=True)
    args = parser.parse_args()
    target = args.isolated_url.rstrip('/')
    isolated(target)
    pwd = getpass('隔离实例密码 ')
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        check(browser.new_context(locale='zh-CN').new_page(), target, args.username, pwd)
        browser.close()
    print('私有题创建、题面检查、草稿、校验、对拍、替换与题包重新导入通过。')
