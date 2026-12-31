"""在专用隔离站以管理员核对旧题跨场次复用、锁定和从题库移除。"""
import argparse
from getpass import getpass

from playwright.sync_api import expect, sync_playwright

from contest_draft import import_problem
from trial_fixture import preview_database


def check(page, root, user, password):
    sql = preview_database(root)
    draft, pid = import_problem(page, root, user, password)
    cid, pid = int(draft.split('/')[-2]), int(pid)
    assert sql(f"""SELECT p.problemstatement_type FROM problem p JOIN contestproblem cp USING(probid)
                   WHERE cp.cid={cid} AND cp.probid={pid} AND p.name='原数输出'""") == 'txt'
    legacy = f'{root}/team/manage/contests/{cid}/problems/{pid}/edit'
    manage = f'{root}/team/p/{pid}/manage'
    editor = f'{root}/team/p/{pid}/edit'

    def form(url, selector='form.ui.form[method=post]'):
        assert page.goto(url).ok
        return page.locator(selector).evaluate('f => Object.fromEntries(new FormData(f))')

    def post(url, fields, message=None):
        response = page.request.post(url, form=fields, max_redirects=0)
        if message is None:
            assert response.status in (302, 303)
        else:
            assert response.status == 200 and message in response.text(), (url, response.status)

    def snapshot():
        return sql(f"""SELECT name,timelimit,memlimit,problemstatement_type,SHA2(content,256)
                       FROM problem JOIN problem_statement_content USING(probid) WHERE probid={pid};
                       SELECT cid,shortname,color FROM contestproblem WHERE probid={pid} ORDER BY cid;""")

    old = form(legacy)
    post(legacy, old | dict(name='单场修改', timelimit='2', memlimit='384', statement_text='新正文'))
    single = snapshot()
    assert '单场修改' in single and '393216' in single
    post(legacy, old, '已变化')
    assert snapshot() == single
    current = form(legacy)
    other = int(sql(f"""INSERT INTO contest (name,shortname,activatetime,starttime,endtime,activatetime_string,
                        starttime_string,endtime_string,enabled,is_locked)
                        SELECT '合成锁定场次',CONCAT('lock-',cid),activatetime,starttime,endtime,activatetime_string,
                        starttime_string,endtime_string,0,1 FROM contest WHERE cid={cid};
                        SELECT LAST_INSERT_ID();"""))
    sql(f"INSERT INTO contestproblem (cid,probid,shortname,lazy_eval_results) VALUES ({other},{pid},'A',0)")
    shared = snapshot()
    post(legacy, current, '已变化')
    assert snapshot() == shared
    assert page.goto(f'{root}/p/{pid}').ok
    tools = page.locator('.xmu-author-tools')
    expect(tools.locator('a[href$="/trial"]')).to_be_visible()
    expect(tools.locator('details')).to_have_count(0)
    delete = tools.get_by_role('button', name='删除题目', exact=True)
    expect(delete).to_be_visible()
    dialog = page.locator('#delete-problem')
    for width, cancel in [(1440, 'Escape'), (768, 'Enter'), (390, 'Escape'), (360, 'Escape'), (320, 'Enter')]:
        page.set_viewport_size({'width': width, 'height': 800})
        assert tools.evaluate("""bar => {
            const buttons = [...bar.children];
            return buttons.length === 4 && bar.scrollWidth <= bar.clientWidth &&
                bar.clientWidth <= bar.parentElement.clientWidth &&
                buttons.every(b => b.offsetTop === buttons[0].offsetTop && b.offsetWidth > 0 &&
                    b.scrollWidth <= b.clientWidth + 1);
        }"""), width
        delete.press('Enter')
        expect(dialog.locator('#delete-impact')).to_contain_text('保留比赛、提交和成绩')
        expect(dialog.get_by_role('button', name='取消')).to_be_focused()
        assert dialog.evaluate('d => d.scrollWidth <= d.clientWidth && d.offsetWidth <= innerWidth')
        page.keyboard.press(cancel)
        expect(delete).to_be_focused()
    assert snapshot() == shared
    restricted = form(legacy)
    for selector in ['#ep-name', '#ep-tl', '#ep-ml']:
        expect(page.locator(selector)).to_be_disabled()
    assert not page.locator('[name=statement_text]').count()
    assert not {'name', 'timelimit', 'memlimit'} & restricted.keys()
    for width in [1440, 768, 390, 320]:
        page.set_viewport_size({'width': width, 'height': 900})
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), width
        expect(page.locator('#ep-id')).to_be_in_viewport()
        expect(page.locator('#ep-color')).to_be_in_viewport()
    page.set_viewport_size({'width': 1440, 'height': 900})
    bad = dict(name='不可覆盖', timelimit='4', memlimit='128', update_statement='1', statement_text='不可覆盖')
    post(legacy, restricted | bad | dict(shortname='C'), '仅可修改本场题号')
    assert snapshot() == shared
    post(legacy, restricted | dict(color='#ab12cd'))
    post(legacy, restricted, '已变化')
    label = form(legacy)
    post(legacy, label | dict(shortname='B'))
    updated = snapshot()
    assert updated.splitlines()[0] == shared.splitlines()[0]
    assert updated.splitlines()[-1] == shared.splitlines()[-1]
    assert f'{cid}\tB\t#ab12cd' in updated

    fields = form(manage, '#problem_edit_form')
    assert page.url == editor
    for name in ['time_limit', 'memory_limit']:
        expect(page.locator('#' + name)).not_to_be_editable()
        post(editor, fields | {name: '256'}, '不能修改时间和内存限制')
        assert snapshot() == updated
    assert page.request.post(manage, form=fields, max_redirects=0).status == 405

    # 原生历史题的限制可能超过当前建题表单范围，管理员仍可单独勘误。
    sql(f'UPDATE problem SET timelimit=90, memlimit=4194304 WHERE probid={pid}')
    fields = form(editor, '#problem_edit_form')
    assert fields['time_limit'] == '90000' and fields['memory_limit'] == '4096'
    page.evaluate("document.querySelector('#time_limit').value = '500'")
    page.click('#submit_button')
    expect(page.locator('#time_limit')).to_have_value('90000')
    expect(page.locator('body')).to_contain_text('不能修改时间和内存限制')
    post(editor, fields | dict(title='标题勘误'))
    assert sql(f'SELECT name,ROUND(timelimit),memlimit FROM problem WHERE probid={pid}') == '标题勘误\t90\t4194304'
    sql(f'UPDATE problem SET timelimit=2, memlimit=393216 WHERE probid={pid}')
    updated = snapshot()

    for setting in ['is_locked=0,finalizetime=1', 'finalizetime=NULL,enabled=1', 'enabled=0']:
        sql(f'UPDATE contest SET {setting} WHERE cid={other}')
        post(legacy, form(legacy) | bad, '仅可修改本场题号')
        assert snapshot() == updated

    sql(f'DELETE FROM contest WHERE cid={other}')
    assert snapshot().splitlines() == updated.splitlines()[:-1]
    assert page.goto(f'{root}/p/{pid}').ok
    expect(delete).to_be_visible()
    tools.locator('a[href$="/edit"]').press('Enter')
    expect(page.locator('#time_limit')).to_be_editable()
    page.fill('#time_limit', '3200')
    page.fill('#memory_limit', '256')
    page.click('#submit_button')
    page.wait_for_url(f'{root}/p/{pid}')
    after = snapshot().splitlines()[0].split('\t')
    assert float(after[1]) == 3.2 and after[2] == '262144'
    assert after[3:] == updated.splitlines()[0].split('\t')[3:]
    sql(f'INSERT INTO xmu_rated_contest (cid,declared_at) VALUES ({cid},UNIX_TIMESTAMP())')
    protected = snapshot()
    post(legacy, form(legacy) | bad, '积分赛')
    sql(f"""DELETE FROM xmu_rated_contest WHERE cid={cid};
            INSERT INTO submission (cid,probid,source,expected_results,submittime)
            VALUES ({cid},{pid},'problem import','["CORRECT"]',UNIX_TIMESTAMP())""")
    post(legacy, form(legacy) | bad, '已有提交')
    assert snapshot() == protected

    def submission_and_tests():
        return sql(f"""SELECT submitid,source,valid FROM submission WHERE probid={pid};
                       SELECT testcaseid,ranknumber,sample,SHA2(input,256),SHA2(output,256)
                       FROM testcase JOIN testcase_content USING(testcaseid) WHERE probid={pid} ORDER BY testcaseid""")

    retained = submission_and_tests()
    assert 'problem import' in retained and len(retained.splitlines()) == 3
    assert page.goto(f'{root}/p/{pid}').ok
    delete.click()
    target = f'{root}/team/p/{pid}/delete'
    fields = dialog.locator('form').evaluate('f => Object.fromEntries(new FormData(f))')
    assert fields['mode'] == 'remove'
    for payload in [dict(_token=fields['_token']), fields | dict(mode='delete')]:
        assert page.request.post(target, form=payload | dict(confirm='yes'), max_redirects=0).status == 409
    with page.expect_navigation(url=root + '/p'):
        dialog.get_by_role('button', name='确认删除').click()
    assert sql(f'SELECT COUNT(*) FROM xmu_problem_deleted WHERE probid={pid}') == '1'
    assert page.request.post(target, form=fields | dict(confirm='yes'), max_redirects=0).status == 404
    assert snapshot() == protected and submission_and_tests() == retained
    assert page.goto(f'{root}/p?q=%23{pid}').ok
    expect(page.locator(f'[data-xmu-prob-row="{pid}"]')).to_have_count(0)
    for url in [f'{root}/p/{pid}', editor, f'{root}/team/p/{pid}/trial']:
        assert page.request.get(url, max_redirects=0).status == 404, url
    assert page.goto(root + '/team/manage/contests/add').ok
    expect(page.locator(f'[name="problems[]"][value="{pid}"], #search_problems [value="{pid}"]')).to_have_count(0)
    assert page.goto(draft).ok
    row = page.locator(f'#problem-{pid}')
    expect(row).to_contain_text('已从题库移除')
    expect(row.locator(f'a[href*="/p/{pid}"]')).to_have_count(0)
    row.locator(f'[data-next="show-{pid}"]').click()
    page.wait_for_url(f'{root}/team/manage/contests/{cid}/problems/{pid}')
    assert snapshot() == protected


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True)
    parser.add_argument('--username', required=True)
    args = parser.parse_args()
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        check(browser.new_page(locale='zh-CN'), args.isolated_url, args.username, getpass('隔离办赛账号密码 '))
        browser.close()
    print('共享题目、旧表单、锁定限制、单场设置和从题库移除检查通过。')
