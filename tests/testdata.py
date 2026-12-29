"""仅在本机隔离实例新建私有题，检查散文件追加、样例同步和删除。"""
import argparse
from getpass import getpass
from io import BytesIO
from pathlib import Path
import re
from tempfile import TemporaryDirectory
from zipfile import ZipFile

from playwright.sync_api import expect, sync_playwright

from author import check_testdata
from email_accounts import login
from problem_build import isolated


def upload(name, content):
    return {'name': name, 'mimeType': 'text/plain', 'buffer': content}


def check(page, root, username, password):
    isolated(root)
    page.set_default_timeout(10000)
    login(page, root, username, password)
    page.goto(root + '/team/p/new')
    expect(page.locator('#problem_edit_form .monaco-editor')).to_have_count(4)
    page.fill('#title', '测试数据增删')
    page.evaluate('text => monaco.editor.getModels()[0].setValue(text)',
                  '## 计算 $2n$ 和 `n+n`\n\n## 说明\n\n给定一个整数，输出它的两倍。')
    page.fill('[name="sample_input[]"]', '1')
    page.fill('[name="sample_output[]"]', '2')
    page.get_by_role('button', name='只保存').click()
    page.wait_for_url(re.compile(re.escape(root) + r'/p/\d+$'))
    expect(page.locator('.xmu-problem-heading h1')).to_contain_text('私有')
    show = page.url
    pid = int(show.split('/')[-1])
    url = f'{root}/team/p/{pid}/testdata'
    download = show + '/testdata/download'
    page.locator(f'a[href="/team/p/{pid}/testdata"]').click()
    page.wait_for_url(url)

    def files():
        response = page.request.get(download)
        assert response.ok
        with ZipFile(BytesIO(response.body())) as data:
            return {name: data.read(name) for name in data.namelist()}

    def fields():
        return {key: page.input_value(f'#form_upload [name={key}]') for key in ('revision', '_token')}

    def preview(batch, public=False):
        picker = page.locator('#upload_file')
        if not picker.is_visible():
            page.locator('.xmu-data-upload summary').click()
        picker.set_input_files(batch)
        if public:
            page.locator('#data-kind label').filter(has_text='公开样例').click()
        page.locator('#form_upload [type=submit]').press('Enter')

    def append(batch, samples, tests, public=False):
        preview(batch, public)
        dialog = page.locator('#upload-confirm')
        expect(dialog.locator('[value=cancel]')).to_be_focused()
        expect(dialog.locator('[data-new-samples]')).to_have_text(str(samples))
        expect(dialog.locator('[data-new-tests]')).to_have_text(str(tests))
        with page.expect_navigation():
            dialog.locator('[value=apply]').click()
        assert page.url == url

    before = files()
    assert before == {'sample1.in': b'1\n', 'sample1.ans': b'2\n'}
    # 浏览器返回时追加类型重置为正式点，不能同时保留之前选为公开样例的磁盘文件。
    with TemporaryDirectory() as folder:
        selected = Path(folder, 'sample.in')
        selected.write_bytes(b'1')
        picker = page.locator('#upload_file')
        if not picker.is_visible():
            page.locator('.xmu-data-upload summary').click()
        picker.set_input_files(selected)
        page.locator('#data-kind label').filter(has_text='公开样例').click()
        page.goto(show)
        page.go_back()
        assert not picker.input_value()
        expect(page.locator('#data-kind')).to_be_hidden()

    expect(page.locator('#data-format')).to_contain_text('每批最多 32 MiB，每题累计最多 256 MiB')
    page.locator('#upload_file').evaluate("""picker => {
        const files = new DataTransfer();
        const block = new Blob([new Uint8Array(8 * 1024 * 1024)]);
        for (let i = 0; i < 4; ++i) files.items.add(new File([block], i + '.in'));
        files.items.add(new File(['1'], '0.ans'));
        picker.files = files.files;
        picker.dispatchEvent(new Event('change'));
    }""")
    expect(page.locator('#upload-error')).to_contain_text('一次上传不能超过 32 MiB')
    page.locator('#upload_file').set_input_files(upload('files.zip', b''))
    expect(page.locator('#data-format')).to_contain_text('替换全部数据，解压后最多 32 MiB')
    secret = [upload('10.out', b'20\r\n'), upload('2.in', b'2'), upload('2.ans', b'4'), upload('10.in', b'10\r\n')]
    original = fields()
    # 核对期间不能清空文件，否则确认框显示的文件与服务端已核对的内容不一致。
    pending = []
    page.route(url, pending.append, times=1)
    with page.expect_request(url):
        preview(secret)
    clear = page.locator('#form_upload .xmu-file-choice button')
    assert clear.is_visible() and clear.is_disabled()
    pending.pop().continue_()
    expect(page.locator('#upload-confirm [data-appended-files]')).to_have_text('2.in、10.in')
    page.keyboard.press('Escape')
    expect(clear).to_be_enabled()
    assert files() == before
    preview([secret[1]])
    expect(page.locator('#upload-error')).to_be_visible()
    assert files() == before
    batch = {**original, 'data_kind': 'secret', 'file_count': '2',
             'testdata_files[0]': secret[1], 'testdata_files[1]': secret[2]}
    for bad in [
        {'testdata_files[1]': upload('3.out', b'4')},
        {'file_count': '3', 'testdata_files[2]': upload('2.out', b'4')},
        {'file_count': '3', 'testdata_files[2]': upload('extra.zip', b'')},
        {'file_count': '4'},
        {'data_kind': 'sample', 'testdata_files[0]': upload('2.in', b'1')},
    ]:
        response = page.request.post(url, multipart={**batch, **bad, 'action': 'preview'})
        assert response.status == 422 and response.json()['error']
    for changed in [{'data_kind': 'sample'}, {'testdata_files[1]': upload('2.ans', b'5')}]:
        result = page.request.post(url, multipart={**batch, 'action': 'preview'}).json()
        assert result['mode'] == 'append' and result['samples'] == result['tests'] == 1
        response = page.request.post(url, multipart={**batch, **changed, 'confirmation': result['confirmation']},
                                     max_redirects=0)
        assert response.status == 200 and files() == before

    # 先按自然序追加正式点，再追加公开样例。保留原始换行和原有样例。
    append(secret, 1, 2)
    append([upload('4.in', b'\n4\n'), upload('4.out', b'8\n')], 2, 2, public=True)
    expected = {**before, '1.in': b'2', '1.ans': b'4', '2.in': b'10\r\n', '2.ans': b'20\r\n',
                'sample2.in': b'\n4\n', 'sample2.ans': b'8\n'}
    assert files() == expected
    page.goto(show)
    assert page.locator('main h2 .katex').count() == 1
    assert page.locator('main h2 code').all_text_contents() == ['n+n']
    assert page.get_by_role('heading', name='说明', exact=True).is_visible()
    assert page.locator('.xmu-statement-body pre').all_text_contents() == ['1\n', '2\n', '\n4\n', '8\n']
    samples = page.get_by_role('link', name='下载样例')
    with page.expect_download() as downloaded:
        samples.press('Enter')
    with ZipFile(downloaded.value.path()) as data:
        assert {name: data.read(name) for name in data.namelist()} == {
            '1.in': b'1\n', '1.ans': b'2\n', '2.in': b'\n4\n', '2.ans': b'8\n'}
    check_testdata(page, root, pid)

    deletion = {**fields(), 'action': 'delete', 'ranks[]': '1', 'delete_count': '1', 'confirmed': '1'}
    for guard, message in [({'confirmed': '0'}, '勾选测试点'), (original, '已变化'), ({'delete_count': '2'}, '不完整'),
                           ({'ranks[]': '999'}, '重新选择要删除')]:
        response = page.request.post(url, form={**deletion, **guard}, max_redirects=0)
        assert response.status == 200 and message in response.text() and files() == expected

    dialog = page.locator('#delete-confirm')
    submitted = []

    def track(req):
        if req.method == 'POST' and req.url == url:
            submitted.append(req.url)

    def select(selector):
        page.locator(selector).check()
        page.locator('#delete-selected').press('Enter')
        expect(dialog.locator('[value=cancel]')).to_be_focused()

    page.on('request', track)
    middle = '[name="ranks[]"][value="2"]'
    select(middle)
    expect(dialog.locator('#delete-ranks')).to_contain_text('#2')
    page.keyboard.press('Escape')
    expect(dialog).to_be_hidden()
    select(middle)
    dialog.locator('[value=cancel]').click()
    expect(dialog).to_be_hidden()
    assert not submitted and files() == expected

    def remove(selector):
        select(selector)
        with page.expect_navigation():
            dialog.locator('[name=confirmed][value="1"]').click()
        assert page.url == url

    remove(middle)
    assert files() == {**before, '1.in': b'10\r\n', '1.ans': b'20\r\n', 'sample2.in': b'\n4\n', 'sample2.ans': b'8\n'}
    assert page.request.get(download + '/2/in').body() == b'10\r\n'
    remove('#select-all')
    page.remove_listener('request', track)
    assert len(submitted) == 2
    expect(page.locator('main')).to_contain_text('暂无测试数据')
    assert page.request.get(download).status == 404
    page.goto(show)
    assert not page.locator('.xmu-statement-body pre').count()
    expect(samples).to_have_count(0)
    expect(page.locator('.xmu-statement-body')).to_contain_text('输出它的两倍')

    # 没有样例时，展开、收起或清空新增的空行不应锁住验题。
    page.locator(f'a[href="/team/p/{pid}/trial"]').first.click()
    toggle = page.locator('#trial-toggle-samples')
    actions = page.locator('#trial-sample-actions')
    toggle.press('Enter')
    field = page.locator('#trial-preview [name="sample_input[]"]')
    expect(field).to_be_focused()
    expect(toggle).to_contain_text('0 组')
    expect(actions).to_be_hidden()
    field.fill('1')
    expect(toggle).to_contain_text('1 组')
    expect(actions).to_be_visible()
    field.fill('')
    toggle.press('Space')
    expect(toggle).to_contain_text('0 组')
    expect(actions).to_be_hidden()
    expect(page.locator('#trial-message')).not_to_contain_text('未保存')

    # 删除前一组再编辑下一组时，要按原组保留没有修改的一侧，包括无末尾换行和 CRLF。
    page.goto(url)
    append([upload('1.in', b'1'), upload('1.ans', b'2'), upload('2.in', b'2'), upload('2.ans', b'4'),
            upload('3.in', b'3'), upload('3.ans', b'6\r\n')], 3, 0, public=True)
    page.goto(f'{root}/team/p/{pid}/edit')
    page.once('dialog', lambda dialog: dialog.accept())
    page.locator('[data-sample-remove]').first.press('Enter')
    # 旧标签页不发送原组序号。改一侧后遇到标题校验失败，也须把两组对应到原文件。
    origins = page.locator('[name="sample_origin[]"]')
    assert origins.evaluate_all('els => els.map(el => el.value)') == ['1', '2']
    origins.evaluate_all('els => els.forEach(el => el.remove())')
    page.locator('[name="sample_output[]"]').first.fill('5')
    page.fill('#title', '<标题>')
    with page.expect_navigation():
        page.locator('#submit_button').click()
    expect(page.locator('#problem_edit_form')).to_have_attribute('data-unsaved', '')
    assert origins.evaluate_all('els => els.map(el => el.value)') == ['1', '2']
    page.fill('#title', '测试数据增删')
    page.locator('#submit_button').click()
    page.wait_for_url(show)
    assert files() == {'sample1.in': b'2', 'sample1.ans': b'5\n', 'sample2.in': b'3', 'sample2.ans': b'6\r\n'}
    page.locator(f'a[href="/team/p/{pid}/trial"]').first.click()
    toggle.press('Enter')
    page.locator('#trial-preview [data-sample-remove]').first.press('Enter')
    field.fill('4')
    page.locator('#trial-save-samples').click()
    page.locator('#trial-sample-confirm [value=save]').press('Enter')
    expect(toggle).to_have_text(re.compile(r'1 组'))
    expect(actions).to_be_hidden()
    assert files() == {'sample1.in': b'4\n', 'sample1.ans': b'6\r\n'}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True)
    parser.add_argument('--username', required=True)
    args = parser.parse_args()
    target = args.isolated_url.rstrip('/')
    isolated(target)
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        check(browser.new_page(locale='zh-CN'), target, args.username, getpass('隔离实例密码 '))
        browser.close()
    print('散文件配对、追加、样例同步、取消删除、版本核对和删除通过。')
