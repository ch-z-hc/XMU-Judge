"""在专用预览站用合成题验证真实模型检查、核对修改、采纳和常规试判。"""
import argparse
from getpass import getpass
import json
import os
import re
from secrets import token_hex

from playwright.sync_api import expect, sync_playwright

from trial_comparators import preview_database


def check(page, root, user, password):
    if os.environ.get('XMU_ASSIST_TEST_MODEL') != '1':
        raise RuntimeError('调用真实模型需显式设置 XMU_ASSIST_TEST_MODEL=1。')
    sql = preview_database(root)
    page.set_default_timeout(12000)
    page.goto(root + '/login')
    page.fill('#username', user)
    page.fill('#inputPassword', password)
    page.click('#login')
    page.goto(root + '/team/p/new')
    expect(page.locator('#problem_edit_form .monaco-editor')).to_have_count(4)
    title = '整数的两倍 ' + token_hex(8)
    page.fill('#title', title)
    page.evaluate('fields => monaco.editor.getModels().forEach((m, i) => m.setValue(fields[i]))', [
        '给定一个整数 $n$，求它的两倍。', '一行一个整数 $n$。',
        '输出一个整数，表示 $2n$。', r'对于所有输入，$1 \le n \le 100$。',
    ])
    page.fill('[name="sample_input[]"]', '4')
    page.fill('[name="sample_output[]"]', '8')
    page.get_by_role('button', name='只保存').click()
    page.wait_for_url(re.compile(re.escape(root) + r'/p/\d+$'))
    pid = int(page.url.rsplit('/', 1)[1])
    url = f'{root}/team/p/{pid}/trial'
    endpoint = url + '/assist'
    if sql(f"""SELECT COUNT(*) FROM problem p JOIN xmu_problem_author a USING (probid)
               JOIN userrole ur USING (userid) JOIN role r USING (roleid)
               WHERE p.probid={pid} AND HEX(p.name)='{title.encode().hex().upper()}' AND r.role='admin';
               SELECT COUNT(*),SUM(t.sample AND HEX(c.input) IN ('34','340A','340D0A')
                                   AND HEX(c.output) IN ('38','380A','380D0A'))
               FROM testcase t JOIN testcase_content c USING (testcaseid) WHERE t.probid={pid};
               SELECT COUNT(*) FROM xmu_problem_build WHERE probid={pid};
               SELECT COUNT(*) FROM xmu_problem_assist WHERE probid={pid};
               SELECT COUNT(*) FROM submission WHERE probid={pid}""").split() != ['1', '1', '1', '0', '0', '0']:
        raise RuntimeError('仅允许检查本轮管理员新建的合成题。')

    def snapshot():
        return sql(f"""SELECT t.testcaseid,t.ranknumber,t.sample,t.deleted,MD5(c.input),MD5(c.output)
                       FROM testcase t JOIN testcase_content c USING (testcaseid)
                       WHERE t.probid={pid} ORDER BY t.ranknumber;
                       SELECT COUNT(*) FROM submission WHERE probid={pid}""")

    def status(path):
        response = page.request.get(path, max_redirects=0)
        assert response.ok and 'no-store' in response.headers['cache-control']
        return response.json()

    before = snapshot()
    statement = f'SELECT MD5(content) FROM problem_statement_content WHERE probid={pid}'
    original = sql(statement)
    count = f'SELECT COUNT(*) FROM xmu_problem_assist WHERE probid={pid}'
    page.goto(url)
    button = page.locator('#trial-assist')
    panel = page.locator('#assist-panel')
    dialog = page.locator('#assist-confirm')
    expect(button).to_be_visible()
    expect(panel).to_be_hidden()
    expect(panel).to_have_attribute('data-url', f'/team/p/{pid}/trial/assist')
    block = page.locator('[data-source="solution"]')
    block.locator('[data-language]').select_option('py3')
    block.locator('.monaco-editor').click()
    page.keyboard.press('Control+a')
    page.keyboard.insert_text('print(0)')
    page.keyboard.press('Tab')
    inputs = page.locator('#trial-inputs')
    if not inputs.evaluate('el => el.open'):
        inputs.locator('summary').click()
    pair = page.locator('#trial-manual .trial-pair').first.locator('textarea')
    pair.first.fill('9')
    pair.last.fill('18')

    def posted(response):
        return response.url == endpoint and response.request.method == 'POST'

    # 即使取消逻辑出现回归，也不能在点击确认前发起模型请求。
    premature = []

    def guard(route):
        if route.request.method == 'POST':
            premature.append(True)
            route.abort()
        else:
            route.continue_()

    page.route(endpoint, guard)
    try:
        button.click()
        expect(dialog).to_be_visible()
        dialog.locator('[value=cancel]').click()
        expect(dialog).to_be_hidden()
        expect(panel).to_be_hidden()
        assert status(endpoint)['state'] == 'none' and sql(count) == '0'
        button.click()
        expect(dialog).to_be_visible()
        assert not premature
    finally:
        page.unroute(endpoint, guard)
    with page.expect_response(posted, timeout=25000) as started:
        dialog.locator('[value=run]').click()
    assert started.value.ok and 'no-store' in started.value.headers['cache-control']
    task = started.value.json()['id']
    expect(panel).to_be_visible()
    progress = page.locator('#assist-progress')
    expect(progress).to_have_attribute('data-state', re.compile('^(passed|ready|failed)$'), timeout=360000)
    job = status(endpoint)
    assert job['id'] == task and job['state'] == 'ready' and not job['stale']
    review = job['review']
    assert review['passed'] and review['trialPassed'] and review['changes'] and review['approval'] and 'candidate' not in review
    expect(progress).to_have_attribute('data-state', 'passed')
    accept = page.locator('#assist-accept')
    expect(accept).to_be_hidden()
    expect(page.locator('#trial-run')).to_be_hidden()
    page.click('#assist-fold')
    expect(panel).to_be_hidden()
    expect(page.locator('#trial-run')).to_be_visible()
    button.click()
    expect(panel).to_be_visible()
    diffs = page.locator('#assist-diffs article')
    expect(diffs).to_have_count(len(review['changes']))
    expect(diffs.first).to_be_visible()
    assert diffs.evaluate_all("""items => items.every(item => {
        const fields = item.querySelectorAll('pre')
        return fields.length === 2 && item.querySelector('mark') &&
               fields[0].textContent !== fields[1].textContent
    })""")
    expect(accept).to_be_enabled()
    pair.first.fill('10')
    expect(page.locator('#assist-notice')).to_contain_text('当前输入')
    expect(accept).to_be_disabled()
    assert snapshot() == before and original and sql(statement) == original
    assert sql(count) == '1' and status(url + '?status=1')['state'] == 'new'
    pair.first.fill('9')
    expect(accept).to_be_enabled()
    # 发起时尚未保存试判稿。重新打开仍可恢复本轮原始输入，但不会自动保存或采纳。
    page.once('dialog', lambda dialog: dialog.accept())
    page.reload()
    restore = page.locator('#assist-restore')
    expect(restore).to_be_visible()
    expect(accept).to_be_hidden()
    restore.click()
    expect(pair.first).to_have_value('9')
    expect(pair.last).to_have_value('18')
    expect(block.locator('[data-language]')).to_have_value('py3')
    expect(accept).to_be_enabled()
    for approval in ['', '0' * 64]:
        rejected = page.request.post(endpoint, form={
            '_token': panel.get_attribute('data-token'), 'action': 'accept', 'id': task, 'confirm': 'yes',
            'draft': json.dumps(job['original']), 'approval': approval,
        })
        assert rejected.status == 422 and status(endpoint)['review']['approval'] == review['approval']
    assert status(url + '?status=1')['state'] == 'new' and sql(statement) == original
    with page.expect_navigation(url=url, timeout=30000), page.expect_response(posted) as adopted:
        accept.click()
    assert adopted.value.ok
    expect(panel).to_be_hidden()
    assert status(endpoint)['state'] == 'none' and sql(count) == '0'
    expect(page.locator('#trial-message')).to_have_attribute('data-state', 'ready', timeout=120000)
    build = status(url + '?status=1')
    assert build['lastRequest'] == task and build['state'] == 'ready' and build['report']['passed']
    rows = build['report']['rows']
    assert any(row['sample'] for row in rows) and any(not row['sample'] for row in rows)
    assert all(row['results'][0]['verdict'] == 'AC' for row in rows)
    assert snapshot() == before


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True)
    parser.add_argument('--username', required=True)
    args = parser.parse_args()
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        check(browser.new_page(locale='zh-CN'), args.isolated_url.rstrip('/'), args.username, getpass('隔离实例密码 '))
        browser.close()
