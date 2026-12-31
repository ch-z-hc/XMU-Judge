"""在专用预览站验证检查、采纳和验题。默认使用本地模拟模型，仅 XMU_ASSIST_TEST_MODEL=1 使用外部模型。"""
import argparse
from getpass import getpass
from io import BytesIO
import json
import os
import re
from secrets import token_hex
from zipfile import ZipFile

from playwright.sync_api import expect, sync_playwright

from problem_build import open_source
from trial_fixture import mock_worker, preview_database, wait_for_build


def check_retry(page, url, job):
    reason = '建议未通过隐藏数据检查，请重新验题。'
    review = dict(policy=job['review']['policy'], pauseReason=reason, trialPassed=False, changes=[], questions=[],
                  comparison={'mode': 'uncertain', 'reason': reason})
    response = dict(state='ready', id=job['id'], version=job['version'], review=review)
    sent = []

    def intercept(route):
        if route.request.method == 'POST':
            sent.append(route.request.post_data_buffer)
            route.fulfill(status=409, json={'error': '题目已更新'})
        else:
            route.fulfill(json=response)

    page.route(url + '/assist', intercept)
    page.goto(url)
    retry = page.locator('#assist-restart')
    modal = page.locator('#assist-confirm')
    run = modal.locator('[value=run]')
    expect(page.locator('#assist-comparison')).to_contain_text('判题规则待确认')
    expect(retry).to_be_hidden()
    review['canRetry'] = True
    response['stale'] = True
    page.dispatch_event('#trial', 'trial-samples-saved')
    expect(page.locator('#assist-progress')).to_have_text('检查已失效')
    expect(retry).to_be_hidden()
    response['stale'] = False
    page.dispatch_event('#trial', 'trial-samples-saved')
    expect(retry).to_have_text('重新验题')
    expect(page.locator('#assist-result')).to_have_text(reason)
    expect(page.locator('#assist-comparison')).to_be_hidden()
    expect(page.locator('#assist-accept')).to_be_hidden()
    retry.click()
    expect(page.locator('#assist-confirm-title')).to_have_text('AI 检查并验题？')
    expect(page.locator('#assist-feedback')).to_be_hidden()
    expect(page.locator('#assist-replace')).to_be_hidden()
    modal.locator('[value=cancel]').click()
    expect(modal).to_be_hidden()
    assert not sent

    def confirm_once(seeds):
        run.dblclick()
        expect(page.locator('#assist-progress')).to_have_text('题目已更新')
        assert len(sent) == 1
        body = sent.pop()
        assert set(re.findall(rb'name="([^"]+)"', body)) == {
            b'_token', b'action', b'confirm', b'draft', b'fingerprint', b'version', b'request_id'}
        assert b'name="action"\r\n\r\nstart\r\n' in body and b'name="confirm"\r\n\r\nyes\r\n' in body
        assert json.loads(re.search(rb'name="draft"\r\n\r\n([^\r]+)', body)[1])['seeds'] == seeds

    retry.click()
    confirm_once(job['original']['seeds'])
    page.reload()
    page.click('#assist-fold')
    seeds = page.locator('#trial-seeds')
    seeds.evaluate("el => el.closest('details').open = true")
    seeds.fill('17')
    page.click('#assist-fold')
    expect(page.locator('#assist-notice')).to_contain_text('有未保存的修改')
    expect(retry).to_be_hidden()
    page.click('#assist-fold')
    page.click('#trial-run')
    expect(modal).to_be_visible()
    seeds.evaluate("el => { el.value = '18'; el.dispatchEvent(new Event('input', {bubbles:true})); }")
    run.click()
    expect(page.locator('#trial-error')).to_have_text('内容已变化，未发送。请核对后重试。')
    assert not sent
    page.click('#trial-run')
    confirm_once('18')


def check_review_states(page, url, job):
    # 所有检查请求均由浏览器拦截。
    submitted = []
    original = dict(job['original'], solution={'lang': 'py3', 'code': 'print(1)'})
    change = {'path': 'solution', 'label': '标程', 'before': 'print(0)', 'after': 'print(2 * int(input()))',
              'reason': '按定义计算。', 'prose': False}
    point = {'path': 'manual.0', 'label': '新增手填数据 1', 'before': '', 'after': '输入\n3\n预期输出\n6',
             'reason': '三的两倍为六。', 'prose': False}
    review = dict(job['review'], changes=[change, point], statement=False, questions=[], canRevise=False,
                  passed=False, trialPassed=True, evidence='self_consistent_only', confirmations=['answers'],
                  checks=[], lint=[], pauseReason='', approval='test')

    def intercept(route):
        if route.request.method == 'POST':
            submitted.append(route.request.post_data_buffer)
            route.fulfill(status=409, json={'error': '题目已更新，请刷新后重新检查。', 'stale': True})
        else:
            route.fulfill(json=dict(job, review=review, original=original))

    page.route(url + '/assist', intercept)
    page.set_viewport_size({'width': 320, 'height': 650})
    page.goto(url)
    progress = page.locator('#assist-progress')
    accept = page.locator('#assist-accept')
    confirmed = page.locator('#assist-confirmed')
    expect(progress).to_have_attribute('data-state', 'warning')
    expect(progress).to_contain_text('答案待核对')
    expect(progress).to_be_in_viewport(ratio=1)
    expect(page.locator('#assist-diffs h3').first).to_have_text(point['label'])
    expect(page.locator('#assist-diffs article').first.locator('pre')).to_have_text(point['after'])
    page.click('#assist-restore')
    expect(confirmed).to_be_visible()
    expect(accept).to_be_disabled()
    for width in [320, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 800})
        assert page.locator('#assist-panel').evaluate('el => el.scrollWidth <= el.clientWidth + 1')
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
    confirmed.press('Space')
    expect(accept).to_be_enabled()
    page.click('#assist-fold')
    expect(page.locator('#assist-body')).to_be_hidden()
    page.click('#assist-fold')
    expect(confirmed).not_to_be_checked()
    expect(accept).to_be_disabled()
    confirmed.check()
    page.locator('#assist-changes > summary').click()
    expect(accept).to_be_hidden()
    page.locator('#assist-changes > summary').click()
    expect(confirmed).not_to_be_checked()
    confirmed.check()
    accept.click()
    expect(progress).to_contain_text('题目已更新')
    expect(accept).to_be_hidden()
    expect(page.locator('#assist-restart')).to_contain_text('新标签页')
    expect(page.locator('#trial-manual textarea').first).to_have_value('9')
    assert len(submitted) == 1 and b'name="confirmed"\r\n\r\nyes\r\n' in submitted[0]

    review.update(passed=True, changes=[change], evidence='original', canEdit=False, lint=['题面有提醒'], confirmations=[])
    page.once('dialog', lambda dialog: dialog.accept())
    page.reload()
    expect(progress).to_contain_text('只读题面')
    expect(progress).to_have_attribute('data-state', 'warning')
    expect(page.locator('#assist-diffs article')).to_be_visible()
    page.click('#assist-restore')
    expect(accept).to_be_enabled()
    page.locator('#assist-changes > summary').press('Enter')
    expect(accept).to_be_hidden()

    def update(**fields):
        review.update(fields)
        page.dispatch_event('#trial', 'trial-samples-saved')

    update(canEdit=True, lint=[])
    expect(progress).to_have_attribute('data-state', 'review')
    expect(page.locator('#assist-diffs article')).to_be_visible()
    expect(confirmed).to_be_hidden()
    expect(accept).to_be_enabled()
    expect(page.locator('#assist-notice')).to_contain_text('采纳后自动验题')

    statement = dict(change, path='description', label='题目描述', before='求两倍。', after='求这个数的两倍。', prose=True)
    update(statement=True, changes=[statement, change], confirmations=['statement'])
    expect(page.locator('#assist-notice')).to_contain_text('立即保存题面，并用草稿重新验题')
    expect(accept).to_have_text('采纳题面和草稿')
    expect(accept).to_be_disabled()
    confirmed.check()
    expect(accept).to_be_enabled()

    tools = [dict(change, path='validator', label='输入校验器'), dict(change, path='generator', label='生成器')]
    update(passed=False, evidence='reference', statement=False, changes=tools + [change],
           confirmations=['validator', 'generator', 'reference'])
    expect(page.locator('#assist-verify-label')).to_contain_text('原有正解的独立性')
    expect(progress).to_contain_text('已与原有正解对拍，独立性待核对')
    expect(page.locator('#assist-diffs')).not_to_contain_text('编译失败')
    expect(page.locator('#assist-diffs article p')).to_have_text([change['reason']] * 3)
    expect(confirmed).not_to_be_checked()
    expect(accept).to_be_disabled()
    confirmed.check()
    expect(accept).to_be_enabled()
    expect(page.locator('#assist-notice')).to_contain_text('正式数据不变')

    update(changes=[], approval=None, confirmations=['reference'])
    expect(progress).to_contain_text('请修改原稿后重新验题')
    expect(page.locator('#assist-fold')).to_have_text('编辑原稿')
    expect(accept).to_be_hidden()

    question = {'section': '题目描述', 'question': '是否允许负数？',
                'options': [{'label': '允许', 'wording': '输入可以为负数。', 'impact': '覆盖负数。'}]}
    update(canEdit=False, changes=[change], questions=[question], confirmations=[], approval=None,
           pauseReason='旧建议无法完整恢复，请保留原稿并重新验题。')
    messages = page.locator('#assist-result > p')
    expect(messages).to_contain_text('旧建议无法完整恢复')
    expect(page.locator('#assist-restart')).to_be_hidden()
    expect(accept).to_be_hidden()
    update(canRevise=True, questions=[question, dict(question, question='是否允许零？')], pauseReason='需要先确定题意。')
    expect(progress).to_contain_text('题面只读')
    options = page.locator('.assist-question input')
    expect(options).to_have_count(2)
    options.first.press('Space')
    expect(page.locator('#assist-restart')).to_be_disabled()
    options.last.check()
    expect(page.locator('#assist-restart')).to_be_enabled()
    expect(page.locator('#assist-changes')).to_be_hidden()
    expect(page.get_by_role('button', name='复制改句')).to_be_hidden()
    update(canEdit=True, questions=[question], summary=question['question'])
    expect(page.get_by_role('button', name='复制改句')).to_be_visible()
    expect(page.locator('#assist-result > p')).to_have_count(0)
    page.get_by_role('button', name='生成修订稿').click()
    expect(page.get_by_label('补充要求（选填）')).to_be_visible()
    expect(page.locator('#assist-confirm details p')).to_be_hidden()
    page.locator('#assist-disclosure').press('Enter')
    expect(page.locator('#assist-context')).to_be_visible()
    page.locator('#assist-note').press('Escape')
    expect(page.locator('#assist-confirm')).to_be_hidden()

    reason = 'AI 新增点的答案与程序结果冲突，请先核对新增点的推导。'
    explanation = '重新核算后，新增点的预期答案有误。'
    update(questions=[], canRevise=False, trialPassed=False, pauseReason=reason, summary=explanation)
    expect(progress).to_contain_text('暂停')
    expect(messages).to_have_text([reason, explanation])
    page.locator('#assist-changes > summary').click()
    expect(accept).to_be_hidden()
    update(summary=' ' + reason + ' ')
    expect(messages).to_have_text([reason])
    update(summary=' ', pauseReason='请核对数据。')
    expect(messages).to_have_text(['请核对数据。'])
    assert len(submitted) == 1


def check(page, root, user, password):
    if os.environ.get('XMU_ASSIST_TEST_MODEL') == '1':
        return check_candidate(page, root, user, password, None)

    selected = []
    checks = []

    def reply(request):
        if request['title'].startswith('正整数拆分 '):
            checks.append(request)
            return checker_reply(len(checks)) if request['checkerMode'] == 'auto' else {}
        if not request['draft']['solution']['code']:
            selected.append(request['generate'])
            if len(selected) == 1:
                return {}
            reply = tools_reply(len(selected) == 2)
            reply['extraTests'].append({'input': '99\n', 'output': '198\n', 'reason': '最大奇数的两倍。'})
            return reply
        return tools_reply(False)

    with mock_worker(root, reply) as calls:
        check_candidate(page, root, user, password, calls)
        check_tools(page, root, user, calls, selected)
        check_checker(page, root, user, calls, checks)
    check_repair(page, root, user)
    check_repair(page, root, user, duplicate=True)
    check_meaning(page, root, user)
    check_materials(page, root, user)


def create_example(page, root, user, sql, split=False, hint=None):
    page.goto(root + '/team/p/new')
    expect(page.locator('#problem_edit_form .monaco-editor')).to_have_count(4)
    title = ('正整数拆分 ' if split else '整数的两倍 ') + token_hex(8)
    page.fill('#title', title)
    fields = [
        '把一个整数 $n$ 拆为两个正整数之和。', '一行一个整数 $n$。',
        '输出任意两个正整数 $x,y$，满足 $x+y=n$。', r'对于所有输入，$4 \leq n \leq 100$。',
    ] if split else [
        '给定一个整数 $n$，求它的两倍。', '一行一个整数 $n$。',
        '输出一个整数，表示 $2n$。', hint or r'对于所有输入，$1 \leq n \leq 100$。',
    ]
    page.evaluate('fields => monaco.editor.getModels().forEach((m, i) => m.setValue(fields[i]))', fields)
    answer = '1 3' if split else '8'
    page.fill('[name="sample_input[]"]', '4')
    page.fill('[name="sample_output[]"]', answer)
    page.get_by_role('button', name='只保存').click()
    page.wait_for_url(re.compile(re.escape(root) + r'/p/\d+$'))
    pid = int(page.url.rsplit('/', 1)[1])
    expected = answer.encode().hex()
    if sql(f"""SELECT COUNT(*) FROM problem p JOIN xmu_problem_author a USING (probid) JOIN user u USING (userid)
               WHERE p.probid={pid} AND HEX(p.name)='{title.encode().hex().upper()}'
                 AND HEX(u.username)='{user.encode().hex().upper()}';
               SELECT COUNT(*),SUM(t.sample AND HEX(c.input) IN ('34','340A','340D0A')
                                   AND HEX(c.output) IN ('{expected}','{expected}0A','{expected}0D0A'))
               FROM testcase t JOIN testcase_content c USING (testcaseid) WHERE t.probid={pid};
               SELECT COUNT(*) FROM xmu_problem_build WHERE probid={pid};
               SELECT COUNT(*) FROM xmu_problem_assist WHERE probid={pid};
               SELECT COUNT(*) FROM submission WHERE probid={pid}""").split() != ['1', '1', '1', '0', '0', '0']:
        raise RuntimeError('仅允许检查本轮登录账号新建的合成题。')
    return pid, title


def check_candidate(page, root, user, password, calls):
    sql = preview_database(root)
    page.set_default_timeout(12000)
    page.goto(root + '/login')
    page.fill('#username', user)
    page.fill('#inputPassword', password)
    page.click('#login')
    pid, title = create_example(page, root, user, sql)
    url = f'{root}/team/p/{pid}/trial'
    endpoint = url + '/assist'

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
    button = page.locator('#trial-run')
    panel = page.locator('#assist-panel')
    dialog = page.locator('#assist-confirm')
    expect(button).to_have_text('AI 补全并验题')
    expect(page.locator('#trial-save, #trial-assist')).to_have_count(0)
    expect(panel).to_be_hidden()
    expect(panel).to_have_attribute('data-url', f'/team/p/{pid}/trial/assist')
    expect(panel).to_have_attribute('data-policy', '4')
    block = open_source(page)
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
        disclosure = dialog.locator('#assist-disclosure')
        expect(disclosure).to_contain_text('OpenAI')
        expect(disclosure).to_contain_text('Codex 额度')
        details = dialog.locator('details p')
        expect(details).to_be_hidden()
        disclosure.press('Enter')
        expect(details).to_be_visible()
        expect(details).to_contain_text('测试点统计')
        expect(dialog.locator('#assist-context')).to_be_hidden()
        expect(dialog).not_to_contain_text('含隐藏数据')
        dialog.locator('[value=cancel]').click()
        expect(dialog).to_be_hidden()
        expect(panel).to_be_hidden()
        assert status(endpoint)['state'] == 'none' and sql(count) == '0'
        button.click()
        expect(dialog).to_be_visible()
        expect(details).to_be_hidden()
        assert not premature
    finally:
        page.unroute(endpoint, guard)
    with page.expect_response(posted, timeout=25000) as started:
        dialog.locator('[value=run]').click()
    assert started.value.ok and 'no-store' in started.value.headers['cache-control']
    task = started.value.json()['id']
    expect(panel).to_be_visible()
    progress = page.locator('#assist-progress')
    expect(progress).to_have_attribute('data-state', re.compile('^(review|warning|ready|failed)$'), timeout=930000)
    job = status(endpoint)
    assert job['id'] == task and job['state'] == 'ready' and not job['stale']
    review = job['review']
    assert review['trialPassed'] and review['changes'] and review['approval'] and 'candidate' not in review
    assert review['policy'] == 4 and review['evidence'] == 'manual' and review['rounds'] == 1
    needs_check = bool(review['confirmations'])
    assert review['passed'] or needs_check
    expect(progress).to_have_attribute('data-state', 'warning' if needs_check else 'review')
    expect(page.locator('#trial-state')).to_be_hidden()
    accept = page.locator('#assist-accept')
    expect(accept).to_have_text('采纳题面和草稿' if review['statement'] else '采纳到草稿')
    expect(page.locator('#assist-diffs article').first).to_be_visible()
    expect(accept).to_be_visible()
    if not needs_check:
        expect(accept).to_be_enabled()

    def verify():
        if needs_check:
            confirmed = page.locator('#assist-confirmed')
            expect(accept).to_be_disabled()
            expect(confirmed).not_to_be_checked()
            confirmed.check()
        expect(accept).to_be_enabled()

    expect(button).to_be_hidden()
    expect(page.locator('#trial-fields')).to_be_hidden()
    page.click('#assist-fold')
    expect(panel).to_be_visible()
    expect(page.locator('#assist-body')).to_be_hidden()
    expect(page.locator('#trial-fields')).to_be_visible()
    expect(button).to_have_text('重新验题')
    button.click()
    expect(dialog).to_be_visible()
    expect(dialog.locator('#assist-replace')).to_be_visible()
    dialog.locator('[value=cancel]').click()
    expect(dialog).to_be_hidden()
    page.click('#assist-fold')
    expect(panel).to_be_visible()
    diffs = page.locator('#assist-diffs article')
    expect(diffs).to_have_count(len(review['changes']))
    expect(diffs.first).to_be_visible()
    assert diffs.evaluate_all("""items => items.every(item => {
        const fields = item.querySelectorAll('pre')
        if (fields.length === 1) return !!fields[0].textContent
        return fields.length === 2 && item.querySelector('mark') &&
               fields[0].textContent !== fields[1].textContent
    })""")
    verify()
    page.click('#assist-fold')
    pair.first.fill('10')
    page.click('#assist-fold')
    expect(page.locator('#assist-notice')).to_contain_text('当前输入')
    expect(accept).to_be_disabled()
    assert snapshot() == before and original and sql(statement) == original
    saved = status(url + '?status=1')
    assert sql(count) == '1' and saved['state'] == 'draft' and saved['lastRequest'] == task
    assert saved['version'] == job['version'] == 1
    page.click('#assist-fold')
    pair.first.fill('9')
    page.click('#assist-fold')
    verify()
    for check_ui in (check_review_states, check_retry):
        preview = page.context.new_page()
        try:
            check_ui(preview, url, job)
        finally:
            preview.close()
    # 刷新后恢复本轮原稿和建议，不自动采纳。
    page.reload()
    expect(page.locator('#assist-restore')).to_be_hidden()
    assert json.loads(page.locator('#trial-job').text_content())['draft']['solution']['code'] == 'print(0)'
    expect(pair.first).to_have_value('9')
    expect(pair.last).to_have_value('18')
    expect(block.locator('[data-language]')).to_have_value('py3')
    verify()
    for approval in ['', '0' * 64]:
        rejected = page.request.post(endpoint, form={
            '_token': panel.get_attribute('data-token'), 'action': 'accept', 'id': task, 'confirm': 'yes',
            'draft': json.dumps(job['original']), 'approval': approval,
        })
        assert rejected.status == 422 and status(endpoint)['review']['approval'] == review['approval']
    assert status(url + '?status=1')['state'] == 'draft' and sql(statement) == original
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
    if calls is not None:
        assert calls == [title]


def tools_reply(miss_upper_bound):
    changes = {
        'solution': 'print(2 * int(input()))',
        'validator': '''#include "testlib.h"
int main(int argc, char **argv) {
    registerValidation(argc, argv);
    validator.setTestOverviewLogFileName("stdout");
    inf.readInt(1, 100, "n");
    inf.readEoln();
    inf.readEof();
}''',
        'generator': '#include <iostream>\nint main() { int n; std::cin >> n; std::cout << n << std::endl; }',
        'seeds': '2\n100',
        'trial.ac': 'n = int(input())\nprint(n + n)',
        'trial.wa': 'print(int(input()) // 2 * 4)',
    }
    if miss_upper_bound:
        changes['validator'] = '#include <iostream>\nint main(){ int n; return !(std::cin >> n) || n < 1; }'
    return {
        'changes': [{'path': key, 'value': code, 'reason': '核对奇数及上下界。'} for key, code in changes.items()],
        'invalidInputs': [{'input': '0', 'reason': '低于下界。'}, {'input': '101', 'reason': '超过上界。'}],
        'extraTests': [{'input': '1\n', 'output': '2\n', 'reason': '最小正整数的两倍为二。'}],
    }


def check_tools(page, root, user, calls, selected):
    sql = preview_database(root)
    pid, title = create_example(page, root, user, sql, hint=r'对于所有输入，$1 \le n \le 100$。')
    url = f'{root}/team/p/{pid}/trial'
    page.goto(url)
    page.set_viewport_size({'width': 320, 'height': 650})
    open_source(page).locator('[data-language]').select_option('py3')
    dialog = page.locator('#assist-confirm')
    expect(page.locator('#trial-toolkit, a[href*="/trial/toolkit"]')).to_have_count(0)

    def submit():
        if page.locator('#assist-body').is_visible():
            page.click('#assist-fold')
        page.click('#trial-run')
        expect(dialog).to_be_visible()
        expect(dialog.locator('#assist-generate, select, input[type=checkbox]')).to_have_count(0)
        assert dialog.evaluate('el => el.scrollWidth <= el.clientWidth')
        with page.expect_response(lambda r: r.url == url + '/assist' and r.request.method == 'POST') as sent:
            dialog.locator('[value=run]').click()
        assert sent.value.ok
        return sent.value.json()

    submit()
    progress = page.locator('#assist-progress')
    expect(page.locator('#assist-panel')).to_contain_text('未完成', timeout=15000)
    first = page.request.get(url + '/assist').json()['review']
    assert first['missing'] and not first['approval'] and calls.count(title) == 1
    expect(page.locator('#assist-accept')).to_be_hidden()
    # 放过上界外输入的校验器不可采纳，也不能用伪造的确认绕过复测。
    bad = submit()
    expect(page.locator('#assist-result')).to_contain_text('非法样例 2', timeout=30000)
    failed = page.request.get(url + '/assist').json()['review']
    assert not failed['trialPassed'] and not failed['approval']
    expect(page.locator('#assist-accept')).to_be_hidden()
    page.reload()
    draft = json.loads(page.locator('#trial-job').text_content())['draft']
    assert not draft['validator']['code'] and not draft['manual'] and not draft['trials']
    rejected = page.request.post(url + '/assist', form={
        '_token': page.locator('#assist-panel').get_attribute('data-token'), 'action': 'accept', 'id': bad['id'],
        'draft': json.dumps(draft), 'approval': '0' * 64, 'confirm': 'yes', 'confirmed': 'yes',
    })
    assert rejected.status == 422 and calls.count(title) == 2
    task = submit()
    expect(progress).to_have_attribute('data-state', 'warning', timeout=120000)
    expect(progress).to_contain_text('有排版提醒')
    assert len(selected) == 3 and selected[0] == selected[1] == selected[2]
    assert set(selected[2]) == {'validator', 'generator', 'tests', 'trial.ac', 'trial.wa'}
    review = page.request.get(url + '/assist').json()['review']
    assert review['trialPassed'] and review['evidence'] == 'self_consistent_only'
    assert review['styleOnly'] and review['lint'] and review['approval']
    assert set(review['confirmations']) == {'answers', 'validator', 'generator', 'trials'}
    assert {c['path'] for c in review['changes']} == {
        'solution', 'validator', 'validator.invalid', 'generator', 'seeds', 'manual.0', 'manual.1', 'trial.ac', 'trial.wa'}
    assert any('2 组非法输入' in check for check in review['checks'])
    accept = page.locator('#assist-accept')
    expect(accept).to_be_disabled()
    expect(page.locator('#trial-run')).to_be_hidden()
    expect(page.locator('#trial-fields')).to_be_hidden()
    expect(page.locator('#assist-diffs article summary:visible')).to_have_count(9)
    expect(page.locator('#assist-diffs pre:visible')).to_have_count(0)
    for width, height in [(1366, 800), (768, 1024), (390, 844), (320, 650)]:
        page.set_viewport_size({'width': width, 'height': height})
        page.evaluate('window.scrollTo(0, 0)')
        expect(accept).to_be_in_viewport(ratio=1)
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
    first = page.locator('#assist-diffs article').first
    first.locator('summary').press('Enter')
    expect(first.locator('pre')).to_be_visible()
    first.locator('summary').press('Space')
    expect(first.locator('pre')).to_be_hidden()
    expect(accept).to_be_disabled()

    # 旧沙箱的输出超限记录只需按新限额复测，原建议可用时不再请求模型。
    sql(f"""UPDATE xmu_problem_assist SET review=JSON_SET(review,
            '$.trialPassed',JSON_EXTRACT('false','$'), '$.passed',JSON_EXTRACT('false','$'),
            '$.repair',JSON_OBJECT('kind','OLE','source','solution','phase','draft','caseSource','seeds'),
            '$.pauseReason','标程输出超限。', '$.retryNotice','本次修改未完成。已保留上次建议。')
            WHERE probid={pid} AND request_id='{task['id']}'""")
    page.reload()
    expect(progress).to_contain_text('验题上限已调整')
    expect(page.locator('#assist-result details')).to_contain_text('标程输出超限')
    expect(page.locator('#assist-result > p, #assist-notice:visible')).to_have_count(0)
    expect(accept).to_be_hidden()
    restart = page.get_by_role('button', name='复测并修复')
    restart.click()
    expect(dialog.locator('#assist-disclosure')).to_contain_text('先在本机复测')
    dialog.locator('[value=cancel]').click()
    restart.click()
    dialog.locator('[value=run]').click()
    expect(accept).to_be_visible(timeout=60000)
    expect(accept).to_be_disabled()
    expect(page.locator('#assist-result')).to_contain_text('本次未调用 AI')
    assert calls.count(title) == 3
    page.click('#assist-dismiss')
    expect(page.locator('#assist-panel')).to_be_hidden()
    expect(page.locator('#trial-fields')).to_be_visible()
    assert page.request.get(url + '/assist').json()['state'] == 'none'
    assert sql(f'SELECT COUNT(*) FROM testcase WHERE probid={pid}') == '1'
    assert calls.count(title) == 3
    task = submit()
    expect(accept).to_be_visible(timeout=30000)
    expect(accept).to_be_disabled()
    page.check('#assist-confirmed')
    with page.expect_navigation(url=url):
        page.click('#assist-accept')
    result = wait_for_build(page, url, task['id'])
    assert result['state'] == 'ready' and calls.count(title) == 4
    assert result['report']['expected'] == ['AC', 'AC', 'WA']
    assert result['report']['bounds'] == {'variables': 1, 'min': 1, 'max': 1}
    assert len(result['report']['rows']) == 5
    checklist = page.get_by_role('list', name='验题清单')
    expect(checklist).to_contain_text('标程')
    # 上下界已全部命中，清单只在覆盖不全时提示。
    expect(checklist).not_to_contain_text('边界覆盖')
    expect(page.locator('#trial-state')).to_have_text('草稿通过')
    expect(page.locator('#trial-message')).to_be_empty()
    expect(page.locator('#trial-release a')).to_have_text('下载验题包')
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
    public = page.request.get(root + page.locator('#trial-download').get_attribute('href'))
    with ZipFile(BytesIO(public.body())) as archive:
        assert not any(name.endswith(('.py', '.cpp')) or name.startswith('manual/') for name in archive.namelist())
        assert len([name for name in archive.namelist() if name.endswith('.in')]) == 5
    assert sql(f'SELECT COUNT(*) FROM testcase WHERE probid={pid}') == '1'
    for width, height in [(1366, 800), (768, 1024), (390, 844), (320, 650)]:
        page.set_viewport_size({'width': width, 'height': height})
        page.evaluate('window.scrollTo(0, 0)')
        expect(page.locator('#trial-apply')).to_be_in_viewport(ratio=1)

    pid, title = create_example(page, root, user, sql, hint=r'$1 \le n \le 100$。子任务 1 占 30% 分数。')
    url = f'{root}/team/p/{pid}/trial'
    page.goto(url)
    open_source(page).locator('[data-language]').select_option('py3')
    submit()
    expect(page.locator('#assist-result')).to_contain_text('编辑题面', timeout=30000)
    expect(page.locator('#assist-result')).to_contain_text('ICPC')
    expect(accept).to_be_hidden()
    expect(page.get_by_role('link', name='编辑题面')).to_be_visible()
    assert not page.request.get(url + '/assist').json()['review']['approval'] and calls.count(title) == 1


def check_materials(page, root, user):
    sql = preview_database(root)
    pid, title = create_example(page, root, user, sql)
    url = f'{root}/team/p/{pid}/trial'
    requests = []

    def reply(request):
        requests.append(request)
        proposal = tools_reply(False)
        if len(requests) > 1:
            proposal['changes'] = [c for c in proposal['changes'] if c['path'] == 'validator']
            proposal['extraTests'] = []
        if len(requests) < 3:
            proposal['invalidInputs'] = [{'input': '', 'reason': '空输入已在本机测试。'}]
        return proposal

    with mock_worker(root, reply) as calls:
        page.goto(url)
        open_source(page).locator('[data-language]').select_option('py3')
        page.click('#trial-run')
        dialog = page.locator('#assist-confirm')
        dialog.locator('[value=run]').click()
        restart = page.locator('#assist-restart')
        expect(restart).to_have_text('让 AI 补全', timeout=60000)
        expect(page.locator('#assist-result > p')).to_have_text('未完成输入校验器。')
        expect(page.locator('#assist-progress')).to_have_text('待补全')
        first = page.request.get(url + '/assist').json()['review']
        assert not first['approval'] and len(first['changes']) == 6
        restart.click()
        expect(dialog.locator('h2')).to_have_text('让 AI 补全并复测？')
        dialog.locator('[value=cancel]').click()
        assert calls == [title]
        restart.click()
        dialog.locator('[value=run]').click()
        reason = '校验器缺少有效的非法输入自测。'
        expect(page.locator('#assist-notice')).to_have_text(reason + '已保留上次建议。', timeout=15000)
        page.reload()
        expect(page.locator('#assist-accept')).to_be_hidden()
        restart.click()
        dialog.locator('[value=run]').click()
        expect(page.locator('#assist-accept')).to_be_visible(timeout=60000)
        last = page.request.get(url + '/assist').json()['review']
        assert calls == [title] * 3 and last['trialPassed'] and last['approval'] and not last['missing']
        assert len(last['changes']) == 8 and not last['passed']
        assert requests[-1]['revision']['retryReason'] == reason
        for request in requests[1:]:
            assert request['editable'] == request['generate'] == ['validator'] and not request['allowExtraTests']
            assert all('code' not in s for s in request['draft']['trials'] if s['expected'] == 'ac')
        expect(page.locator('#assist-accept')).to_be_disabled()


def check_meaning(page, root, user):
    sql = preview_database(root)
    pid, title = create_example(page, root, user, sql)
    url = f'{root}/team/p/{pid}/trial'
    endpoint = url + '/assist'
    sql(f"""UPDATE problem_statement_content SET content=CONCAT(content,CHAR(10)) WHERE probid={pid};
            UPDATE problem SET special_compare_args='case_sensitive' WHERE probid={pid};
            SET @i=CONCAT('21',CHAR(10)), @o=CONCAT('42',CHAR(10));
            INSERT INTO testcase(probid,ranknumber,sample,deleted,md5sum_input,md5sum_output)
            VALUES({pid},2,0,0,MD5(@i),MD5(@o));
            INSERT INTO testcase_content(testcaseid,input,output) VALUES(LAST_INSERT_ID(),@i,@o)""")
    snapshot = f"""SELECT MD5(content), special_compare_args FROM problem_statement_content JOIN problem USING(probid)
                   WHERE probid={pid};
                   SELECT t.testcaseid,t.deleted,MD5(c.input),MD5(c.output) FROM testcase t
                   JOIN testcase_content c USING(testcaseid) WHERE t.probid={pid} ORDER BY t.ranknumber"""
    before = sql(snapshot)
    question = {'path': 'input_format', 'question': '整数可以等于 100 吗？', 'options': [
        {'label': '不包含上界', 'wording': '输入小于 100。', 'impact': '拒绝 100。'},
        {'label': '包含上界', 'wording': '输入可以等于 100。', 'impact': '检查上界 100。'},
    ]}
    requests = []

    def reply(request):
        requests.append(request)
        proposal = tools_reply(False)
        if len(requests) == 1:
            proposal['questions'] = [question]
            del proposal['invalidInputs']
            proposal['changes'] = [c for c in proposal['changes'] if c['path'] not in ('solution', 'validator')]
            proposal['extraTests'] += [{'input': f'{n}\n', 'output': f'{2*n}\n', 'reason': '奇数。'} for n in (3, 99)]
        else:
            proposal['changes'] = [c for c in proposal['changes'] if c['path'] == 'validator']
            proposal['extraTests'] = []
        return proposal

    with mock_worker(root, reply) as calls:
        page.goto(url)
        open_source(page).locator('[data-language]').select_option('py3')
        page.locator('[data-source=solution] .monaco-editor').click()
        page.keyboard.insert_text('print(2 * int(input()))')
        page.click('#trial-run')
        dialog = page.locator('#assist-confirm')
        dialog.locator('[value=run]').click()
        restart = page.locator('#assist-restart')
        expect(restart).to_have_text('生成并复测草稿', timeout=60000)
        first = page.request.get(endpoint).json()
        review = first['review']
        assert not review['canEdit'] and review['canRevise'] and not review['approval']
        assert review['trialPassed'] and len(review['changes']) == 7 and '输入校验器' in review['missing']
        # 旧版只读题只保存七项差异，没有候选草稿。
        sql(f"""UPDATE xmu_problem_assist SET review=JSON_REMOVE(review,'$.candidate')
                WHERE probid={pid} AND request_id='{first['id']}'""")
        page.reload()
        options = page.locator('.assist-question input')
        expect(options).to_have_count(2)
        expect(page.locator('.assist-question :checked')).to_have_count(0)
        expect(restart).to_be_disabled()
        expect(page.locator('#assist-changes')).to_be_hidden()
        expect(page.locator('#assist-result details')).to_have_count(0)
        options.last.press('Space')
        expect(page.locator('.assist-wording')).to_have_text(question['options'][1]['wording'])
        for width, height in [(1366, 800), (768, 1024), (390, 844), (320, 650)]:
            page.set_viewport_size({'width': width, 'height': height})
            page.evaluate('window.scrollTo(0, 0)')
            expect(restart).to_be_in_viewport(ratio=1)
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
        restart.click()
        expect(dialog).to_contain_text('题面不变')
        dialog.locator('[value=cancel]').click()
        expect(options.last).to_be_checked()
        assert calls == [title] and sql(snapshot) == before
        restart.click()
        with page.expect_response(lambda r: r.url == endpoint and r.request.method == 'POST') as submitted:
            dialog.locator('[value=run]').dblclick()
        assert submitted.value.ok and b'name="selection"\r\n\r\n[1]\r\n' in submitted.value.request.post_data_buffer
        accept = page.locator('#assist-accept')
        expect(accept).to_be_visible(timeout=90000)
        assert calls == [title, title]
        revision = requests[-1]['revision']
        assert revision['draftOnly'] and revision['decisions'][0]['answer'] == question['options'][1]
        assert requests[-1]['editable'] == ['validator'] and len(requests[-1]['draft']['manual']) == 3
        second = page.request.get(endpoint).json()
        assert second['review']['approval'] and not second['review']['statement']
        retained = {c['path']: c['after'] for c in second['review']['changes']}
        assert all(retained[c['path']] == c['after'] for c in review['changes'])
        page.reload()
        expect(page.locator('#assist-result')).to_contain_text(question['options'][1]['wording'])
        expect(page.locator('#assist-verify-label')).to_contain_text('题意选择')
        expect(accept).to_have_text('采纳到草稿')
        expect(accept).to_be_disabled()
        assert sql(snapshot) == before
        page.check('#assist-confirmed')
        with page.expect_navigation(url=url):
            accept.click()
        result = wait_for_build(page, url, second['id'])
        assert result['state'] == 'ready' and result['report']['passed'] and len(result['report']['rows']) == 7
        assert sql(snapshot) == before and calls == [title, title]


def check_repair(page, root, user, *, duplicate=False):
    sql = preview_database(root)
    pid, title = create_example(page, root, user, sql)
    url = f'{root}/team/p/{pid}/trial'
    endpoint = url + '/assist'
    # 旧题面只读，9 个沿用点之后的第 12 个正式点由 AI 新增。
    sql(f'UPDATE problem_statement_content SET content=CONCAT(content,CHAR(10)) WHERE probid={pid}')
    if duplicate:
        # 逐点读取原数据。新增点与第一个原点输入相同，答案末尾少一个换行，不能直接复用。
        sql(f"UPDATE problem SET special_compare_args='case_sensitive' WHERE probid={pid}")
    for rank, n in enumerate(range(21, 30), 2):
        sql(f"""SET @i=CONCAT('{n}', CHAR(10)), @o=CONCAT('{2*n}', CHAR(10));
                INSERT INTO testcase(probid,ranknumber,sample,deleted,md5sum_input,md5sum_output)
                VALUES({pid},{rank},0,0,MD5(@i),MD5(@o));
                INSERT INTO testcase_content(testcaseid,input,output) VALUES(LAST_INSERT_ID(),@i,@o)""")
    snapshot = f"""SELECT MD5(content) FROM problem_statement_content WHERE probid={pid};
                   SELECT t.testcaseid,t.deleted,MD5(c.input),MD5(c.output) FROM testcase t
                   JOIN testcase_content c USING(testcaseid) WHERE t.probid={pid} ORDER BY t.ranknumber"""
    before = sql(snapshot)
    requests = []
    value = 21 if duplicate else 102
    ending = '' if duplicate else '\n'

    def reply(request):
        requests.append(request)
        if len(requests) == 1:
            proposal = tools_reply(False)
            proposal['changes'] = [c for c in proposal['changes'] if c['path'] != 'solution']
            proposal['extraTests'] += [{'input': '3\n', 'output': '6\n', 'reason': '奇数。'},
                                       {'input': f'{value}\n', 'output': str(2 * value) + ending,
                                        'reason': '另一组奇数。' if duplicate else '检查上界。'}]
            return proposal
        return {'extraTests': [{'input': '99\n', 'output': '198' + ending, 'reason': '改为范围内最大的奇数。'}]}

    with mock_worker(root, reply) as calls:
        page.goto(url)
        open_source(page).locator('[data-language]').select_option('py3')
        page.locator('[data-source=solution] .monaco-editor').click()
        page.keyboard.insert_text('print(2 * int(input()))')
        page.click('#trial-run')
        dialog = page.locator('#assist-confirm')
        dialog.locator('[value=run]').click()
        restart = page.locator('#assist-restart')
        expect(restart).to_have_text('让 AI 修复', timeout=60000)
        expect(page.locator('#assist-result')).to_contain_text('重复' if duplicate else '正式点 12')
        expect(page.locator('#assist-changes > summary')).to_have_text('查看 9 处修改')
        expect(page.locator('#assist-diffs')).to_be_hidden()
        accept = page.locator('#assist-accept')
        expect(accept).to_be_hidden()
        first = page.request.get(endpoint).json()
        assert not first['review']['canEdit'] and not first['review']['approval']
        assert first['review']['canRepair'] and 'candidate' not in first['review']
        restart.click()
        expect(dialog.locator('[value=run]')).to_have_text('修复并复测')
        dialog.locator('[value=cancel]').click()
        page.reload()
        expect(restart).to_have_text('让 AI 修复')
        expect(restart).to_be_enabled()
        expect(accept).to_be_hidden()
        assert calls == [title] and page.request.get(endpoint).json()['id'] == first['id']
        restart.click()
        with page.expect_response(lambda r: r.url == endpoint and r.request.method == 'POST') as revised:
            dialog.locator('[value=run]').click()
        assert revised.value.ok and b'name="action"\r\n\r\nrevise\r\n' in revised.value.request.post_data_buffer
        expect(accept).to_be_visible(timeout=120000)
        expect(accept).to_be_disabled()
        assert calls == [title, title]
        request = requests[-1]
        manual = request['draft']['manual']
        if duplicate:
            assert request['repair'] == {'source': 'tests', 'kind': 'duplicate_input', 'phase': 'draft',
                                         'caseSource': 'extraTests', 'manualIndex': 3}
            assert not request['editable'] and request['extraTestLimit'] == 1
            assert manual[2]['duplicate'] and not manual[2]['input'] and not manual[2]['output']
        else:
            assert request['repair'] == {'source': 'validator', 'kind': 'validator_rejected', 'phase': 'draft',
                                         'caseSource': 'extraTests', 'manualIndex': 3, 'validatorReason': 'range'}
            assert manual[2]['input'].strip() == '102'
        assert 'trial' not in request and 'retry' not in request and 'FAIL Integer' not in json.dumps(request)
        assert all('code' not in p for p in request['draft']['trials'] if p['expected'] == 'ac')
        assert len(manual) == 3 and [m['input'].strip() for m in manual[:2]] == ['1', '3']
        second = page.request.get(endpoint).json()
        assert second['id'] == revised.value.json()['id'] != first['id']
        assert second['original'] == first['original'] and second['review']['trialPassed']
        changes = second['review']['changes']
        old = {c['path']: c['after'] for c in first['review']['changes']}
        assert len(changes) == 9 and [c['path'] for c in changes if c.get('repaired')] == ['manual.2']
        assert all(c['after'] == old[c['path']] for c in changes if c['path'] != 'manual.2')
        diff = page.locator('#assist-diffs article').first
        expect(diff).to_contain_text('上轮建议')
        expect(diff).to_contain_text('本轮修复')
        expect(diff.locator('pre').first).to_contain_text(str(2 * value))
        expect(diff.locator('pre').last).to_contain_text('198')
        expect(diff.locator('pre mark')).to_have_text([str(value), str(2 * value), '99', '198'])
        expect(page.locator('#assist-progress')).to_have_text('复测通过，待确认')
        expect(page.locator('#assist-dismiss')).to_have_text('不采纳')
        expect(accept).to_have_text('采纳全部 9 处修改')
        expect(page.locator('#assist-changes > summary')).to_have_text('本轮修复 1 处')
        other = page.locator('#assist-other > summary')
        expect(other).to_have_text('其余 8 处修改')
        visible = page.locator('#assist-changes article:visible')
        expect(visible).to_have_count(1)
        assert sql(snapshot) == before
        assert sql(f'SELECT JSON_LENGTH(draft,"$.manual") FROM xmu_problem_build WHERE probid={pid}') == '0'
        page.check('#assist-confirmed')
        other.press('Enter')
        expect(visible).to_have_count(9)
        other.press('Enter')
        expect(visible).to_have_count(1)
        expect(page.locator('#assist-confirmed')).to_be_checked()
        expect(accept).to_be_enabled()
        with page.expect_navigation(url=url):
            accept.click()
        result = wait_for_build(page, url, second['id'])
        assert result['state'] == 'ready' and result['report']['passed']
        assert len(result['report']['rows']) == 15 and sql(snapshot) == before
        saved = json.loads(page.locator('#trial-job').text_content())['draft']['manual']
        assert [(m['input'].strip(), m['output'].strip()) for m in saved] == [('1', '2'), ('3', '6'), ('99', '198')]
        assert calls == [title, title]


def checker_reply(round_number):
    checker = '''#include <fstream>
#include <iostream>
int main(int argc, char **argv) {
    std::ifstream in(argv[1]);
    int n, x, y;
    std::string extra;
    return in >> n && std::cin >> x >> y && !(std::cin >> extra)
        && x >= 1 && x < n && y == n - x ? 42 : 43;
}'''
    changes = {'checker': checker if round_number > 1 else 'int main() { return 42; }',
               'validator': '#include <iostream>\nint main(){ int n; return !(std::cin >> n) || n < 4 || n > 100; }',
               'generator': '#include <iostream>\nint main(){ int n; std::cin >> n; std::cout << n << std::endl; }',
               'seeds': '15',
               'trial.ac': 'print(3, int(input()) - 3)', 'trial.wa': 'print(0, int(input()))'}
    return {
        'comparison': {'mode': 'custom', 'reason': '允许任意正整数拆分。'},
        'changes': [{'path': path, 'value': code, 'reason': '核对两项为正且和正确。'} for path, code in changes.items()],
        'invalidInputs': [{'input': '3', 'reason': '低于下界。'}, {'input': '101', 'reason': '超过上界。'}],
        'extraTests': [{'input': '100\n', 'output': '1 99\n', 'reason': '上界。'}],
        'checkerTests': [{'input': '7\n', 'answer': '1 6\n', 'alternative': '2 5\n', 'wrong': '0 7\n',
                          'reason': '零不是正整数。'}],
    }


def check_checker(page, root, user, calls, checks):
    sql = preview_database(root)
    pid, title = create_example(page, root, user, sql, split=True)
    url = f'{root}/team/p/{pid}/trial'
    page.goto(url)
    open_source(page).locator('[data-language]').select_option('py3')
    page.locator('[data-source=solution] .monaco-editor').click()
    page.keyboard.insert_text('print(2, int(input()) - 2)')
    inputs = page.locator('#trial-inputs')
    if not inputs.evaluate('el => el.open'):
        inputs.locator('summary').click()
    fields = page.locator('#trial-manual textarea')
    fields.first.fill('6')
    fields.last.fill('1 5')
    page.click('[data-add=manual]')
    fields.nth(2).fill('8')

    def submit():
        if page.locator('#assist-body').is_visible():
            page.click('#assist-fold')
        page.click('#trial-run')
        dialog = page.locator('#assist-confirm')
        expect(dialog.locator('#assist-generate, select, input[type=checkbox]')).to_have_count(0)
        with page.expect_response(lambda r: r.url == url + '/assist' and r.request.method == 'POST') as sent:
            dialog.locator('[value=run]').click()
        assert sent.value.ok
        assert all(field not in sent.value.request.post_data_buffer for field in [b'name="generate"', b'name="checker_mode"'])
        return sent.value.json()['id']

    accept = page.locator('#assist-accept')
    submit()
    expect(page.locator('#assist-result')).to_contain_text('判题器自测', timeout=30000)
    failed = page.request.get(url + '/assist').json()['review']
    assert not failed['trialPassed'] and not failed['approval']
    expect(accept).to_be_hidden()
    task = submit()
    expect(accept).to_be_visible(timeout=30000)
    expect(accept).to_be_disabled()
    review = page.request.get(url + '/assist').json()['review']
    assert review['comparison']['mode'] == 'custom' and review['checkerTests'] == 1
    assert review['trialPassed'] and 'checker' in review['confirmations']
    page.check('#assist-confirmed')
    with page.expect_navigation(url=url):
        accept.click()
    result = wait_for_build(page, url, task)
    report = result['report']
    assert result['state'] == 'ready' and report['privateChecker'] and report['checkerTests'] == 1
    assert report['reportOnly'] and not report['currentData'] and 'digest' not in report
    assert len(report['rows']) == 5 and calls.count(title) == 2
    for row in report['rows']:
        assert [cell['verdict'] for cell in row['results']] == ['AC', 'AC', 'WA']
    page.reload()
    expect(page.locator('#trial-comparison')).to_have_text('草稿特判')
    expect(page.locator('#trial-state')).to_have_text('草稿通过')
    for item in ['#trial-download', '#trial-apply']:
        expect(page.locator(item)).to_be_hidden()
    assert page.request.get(url + f"?download={result['version']}", max_redirects=0).status == 302
    assert sql(f'''SELECT package IS NULL, special_compare IS NULL, special_compare_args IS NULL
                   FROM xmu_problem_build JOIN problem USING(probid) WHERE probid={pid}''').split() == ['1', '1', '1']
    expect(page.locator('#trial-toolkit, a[href*="/trial/toolkit"]')).to_have_count(0)
    page.locator('#trial-checker > summary').click()
    page.locator('#trial-checker-tests summary').click()
    expect(page.locator('#trial-checker-code')).to_have_text(checker_reply(2)['changes'][0]['value'])
    expect(page.locator('#trial-checker-tests')).to_contain_text('零不是正整数')
    task = submit()
    assert wait_for_build(page, url, task)['report']['privateChecker']
    assert [req['checkerMode'] for req in checks] == ['auto', 'auto', 'existing']
    assert checks[-1]['checkerSource'] == 'draft' and 'checker' not in checks[-1]['draft']
    assert calls.count(title) == 3


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True)
    parser.add_argument('--username', required=True)
    args = parser.parse_args()
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        check(browser.new_context(locale='zh-CN').new_page(), args.isolated_url.rstrip('/'), args.username, getpass('隔离实例密码 '))
        browser.close()
