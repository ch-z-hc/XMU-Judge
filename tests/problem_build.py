"""仅在本机隔离实例创建私有题，检查出题、试判与重新导入。需单独运行试判进程。"""
import argparse
from getpass import getpass
from io import BytesIO
import re
from urllib.parse import urlsplit
from zipfile import ZipFile

from playwright.sync_api import expect, sync_playwright


def isolated(root):
    target = urlsplit(root)
    if target.scheme != 'http' or target.hostname != '127.0.0.1' or target.port in (None, 80, 443, 3188, 8080):
        raise ValueError('请使用本机隔离实例。')


def check(page, root, user, password, work=None):
    isolated(root)
    page.set_default_timeout(12000)
    page.goto(root + '/login')
    page.fill('#username', user)
    page.fill('#inputPassword', password)
    page.click('#login')
    page.goto(root + '/p')
    page.locator('.xmu-new-problem summary').press('Enter')
    page.locator('.xmu-new-problem a[href="/team/p/new"]').press('Enter')
    page.wait_for_url(root + '/team/p/new')
    expect(page.locator('#problem_edit_form .monaco-editor')).to_have_count(5)
    page.fill('#title', '整数求和')
    page.evaluate('fields => monaco.editor.getModels().forEach((m,i) => m.setValue(fields[i]))',
                  ['给定两个整数，求它们的和。子任务 1 占 30% 分数。', '输入两个整数。', '输出它们的和。',
                   '输入 1 2，输出 3。', '每个整数不超过 100。'])
    assert not page.locator('#pv-lint, [data-lint-url]').count()
    page.get_by_role('button', name='创建并试判').click()
    page.wait_for_url(re.compile('/team/p/[0-9]+/trial$'))
    url = page.url
    pid = int(url.split('/')[-2])
    assert not page.locator('#trial-keep').count()
    expect(page.locator('#trial-issues summary')).to_contain_text('题面检查')
    page.locator('#trial-issues summary').click()
    expect(page.locator('#trial-issues li').first).to_be_visible()
    expect(page.locator('#trial .monaco-editor')).to_have_count(2)
    token = page.locator('#trial').get_attribute('data-token')
    assert page.request.post(url, form={'action': 'run', '_token': 'bad'}).status == 403
    assert page.request.get(url + '?download=0', max_redirects=0).status == 302

    def code(role, text):
        block = page.locator(f'[data-source="{role}"]')
        block.locator('[data-language]').select_option('py3')
        editor = block.locator('.monaco-editor')
        editor.click()
        page.keyboard.press('Control+a')
        page.keyboard.insert_text(text)
        page.keyboard.press('Tab')
        assert not editor.evaluate('el => el.contains(document.activeElement)')

    def run(state):
        with page.expect_response(lambda r: r.request.method == 'POST' and r.url == url) as response:
            page.click('#trial-run')
        assert response.value.ok and 'no-store' in response.value.headers['cache-control']
        if work:
            work()
        expect(page.locator('#trial-message')).to_have_attribute('data-state', state, timeout=90000)

    def layout():
        for width in (320, 390, 768, 1440):
            page.set_viewport_size({'width': width, 'height': 760})
            page.wait_for_function("""() => [...document.querySelectorAll('#trial .monaco-editor')].every(
                el => Math.abs(el.offsetWidth - el.closest('.trial-code').offsetWidth) <= 3)""")
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')

    layout()
    code('solution', 'print(sum(map(int, input().split())))')
    page.locator('[data-source="generator"] [type=file]').set_input_files({
        'name': 'gen.py', 'mimeType': 'text/plain', 'buffer': b'import sys\nn = int(sys.argv[1])\nprint(n,n)',
    })
    expect(page.locator('[data-source="generator"] [data-language]')).to_have_value('py3')
    page.fill('#trial-seeds', '5\n11\n15')
    page.click('[data-add=manual]')
    page.locator('.trial-pair textarea').first.fill('1 2')
    page.locator('.trial-pair input').check()
    page.click('[data-add=validator]')
    code('validator', 'assert max(map(int, input().split())) <= 100')
    page.click('[data-add=trial]')
    code('trial', 'print(sum(map(int, input().split())))')
    layout()
    page.click('#trial-save')
    expect(page.locator('#trial-message')).to_contain_text('已保存')
    previous = page.request.post(url, form={'action': 'save', '_token': token, 'version': '0'})
    assert previous.status == 422 and '另一页' in previous.json()['error']
    page.reload()
    expect(page.locator('#trial .monaco-editor')).to_have_count(4)
    assert page.locator('#trial-seeds').input_value() == '5\n11\n15'
    page.fill('#trial-seeds', '999')
    run('failed')
    expect(page.locator('#trial-message')).to_contain_text('校验器')
    expect(page.locator('#trial-release')).to_be_hidden()
    page.fill('#trial-seeds', '5\n11\n15')
    run('failed')
    expect(page.locator('#trial-issues')).to_contain_text('未在任何正式点')
    expect(page.locator('#trial-apply')).to_be_hidden()
    code('trial', 'a,b = map(int,input().split())\nprint(a+b if a!=b else a)')
    run('ready')
    expect(page.locator('#trial-table tbody tr:visible')).to_have_count(4)
    page.get_by_role('button', name='正式点 1', exact=True).press('Enter')
    expect(page.locator('#trial-table')).to_contain_text('实际输出')
    assert page.locator('#trial-table tbody tr:visible pre').all_text_contents() == ['5 5\n', '10\n', '5\n']
    layout()
    status = page.request.get(url + '?status=1')
    assert 'draft' not in status.json() and 'no-store' in status.headers['cache-control']
    result = page.request.get(root + page.locator('#trial-download').get_attribute('href'))
    assert result.ok and 'no-store' in result.headers['cache-control']
    with ZipFile(BytesIO(result.body())) as package:
        assert package.testzip() is None and len(package.namelist()) == 11
        assert package.read('data/sample/0001.ans') == b'3\n'
        assert package.read('data/secret/0002.ans') == b'10\n'
        assert not any(name.endswith(('.py', '.cpp')) for name in package.namelist())
    old = str(status.json()['version'])
    assert page.request.post(url, form={'action': 'apply', '_token': token, 'version': old}).status == 422
    page.click('#trial-apply')
    expect(page.locator('#trial-confirm button[value=cancel]')).to_be_focused()
    page.keyboard.press('Escape')
    assert page.request.get(url + '?status=1').json()['state'] == 'ready'
    page.click('#trial-apply')
    with page.expect_navigation():
        page.click('#trial-confirm button[value=apply]')
    expect(page.locator('#trial-message')).to_have_attribute('data-state', 'applied')
    assert page.request.get(url + '?download=' + old, max_redirects=0).status == 302
    page.goto(root + f'/p/{pid}')
    assert page.locator('a[href$="/trial"]').count() == 1
    page.goto(root + '/team/p/new?mode=zip')
    page.locator('.ui.form input[type=file]').set_input_files({
        'name': 'problem.zip', 'mimeType': 'application/zip', 'buffer': result.body(),
    })
    page.get_by_role('button', name='导入题包').click()
    page.wait_for_url(re.compile('/p/[0-9]+$'))
    assert page.url != root + f'/p/{pid}'
    page.locator('a[href$="/trial"]').click()
    expect(page.locator('#trial-keep option:checked')).to_contain_text('4 个测试点')
    # 资源中断时，原生输入框可独立保存和试判。
    page.route('**/vs/loader.js*', lambda route: route.abort(), times=1)
    page.reload()
    fallback = page.locator('[data-source=solution] .trial-fallback')
    fallback.fill('print(sum(map(int, input().split())))')
    page.locator('[data-source=solution] [data-language]').select_option('py3')
    url = page.url
    run('ready')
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
        check(browser.new_page(locale='zh-CN'), target, args.username, pwd)
        browser.close()
    print('私有题创建、题面检查、草稿、校验、对拍、替换与题包重新导入通过。')
