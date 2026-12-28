"""在专用预览站新建合成题，核对管理员验题、原题比较器、大数据和补点权限。"""
import argparse
from getpass import getpass
import json
import re
from secrets import token_hex

from playwright.sync_api import expect, sync_playwright

from trial_fixture import mock_worker, preview_database, wait_for_build


MIB = 1024 * 1024
CHECKER = b"""
#include <fstream>
#include <iostream>
#include <string>
int main(int argc, char **argv) {
    if (argc != 5 || std::string(argv[4]) != "sign") return 1;
    std::ifstream input(argv[1]), answer(argv[2]);
    std::ofstream feedback(std::string(argv[3]) + "/judgemessage.txt");
    int x, y, z;
    if (!feedback || !(input >> x) || !(answer >> y) || !(std::cin >> z) || y != x * 2) return 2;
    if (z == 0) return 0;
    return z == y || z == -y ? 42 : 43;
}
"""


def check(page, root, user, password):
    requests = []
    with mock_worker(root, lambda request: requests.append(request) or {}) as calls:
        check_reports(page, root, user, password, calls, requests)


def check_reports(page, root, user, password, calls, requests):
    sql = preview_database(root)
    page.set_default_timeout(12000)
    page.goto(root + '/login')
    page.fill('#username', user)
    page.fill('#inputPassword', password)
    page.click('#login')
    page.goto(root + '/p')

    def create(sample, flags='', custom=False, sizes=()):
        title = 'trial-' + token_hex(8)
        page.goto(root + '/team/p/new')
        expect(page.locator('#problem_edit_form .monaco-editor')).to_have_count(4)
        page.fill('#title', title)
        page.evaluate("monaco.editor.getModels()[0].setValue('根据输入计算并输出结果。')")
        page.fill('[name="sample_input[]"]', '1')
        page.fill('[name="sample_output[]"]', sample)
        page.get_by_role('button', name='只保存').click()
        page.wait_for_url(re.compile(re.escape(root) + r'/p/\d+$'))
        pid = int(page.url.rsplit('/', 1)[1])
        if sql(f"""SELECT COUNT(*) FROM problem p JOIN xmu_problem_author a USING (probid)
                    JOIN userrole ur USING (userid) JOIN role r USING (roleid)
                    WHERE p.probid={pid} AND p.name='{title}' AND r.role='admin'""") != '1':
            raise RuntimeError('仅允许配置本轮管理员新建的题目。')

        commands = ['START TRANSACTION']
        if custom:
            commands.extend([
                f"SET @checker = UNHEX('{CHECKER.hex()}')",
                "INSERT INTO immutable_executable (hash) VALUES (MD5(CONCAT(MD5(@checker),'checker.cpp')))",
                'SET @exec = LAST_INSERT_ID()',
                """INSERT INTO executable_file (immutable_execid,filename,ranknumber,file_content,hash,is_executable)
                   VALUES (@exec,'checker.cpp',0,@checker,MD5(@checker),0)""",
                f"INSERT INTO executable (execid,description,type,immutable_execid) VALUES ('{title}','{title}','compare',@exec)",
                f"UPDATE problem SET special_compare='{title}' WHERE probid={pid}",
            ])
        if flags:
            commands.append(f"UPDATE problem SET special_compare_args='{flags}' WHERE probid={pid}")
        # 大文件在隔离库内合成，不扩大上传上限。答案是完整输入的字节数，能检出截断。
        for rank, size in enumerate(sizes or [0], 2):
            data = f"CONCAT('{rank}',REPEAT('x',{size - 2}),CHAR(10))" if size else "CONCAT('2',CHAR(10))"
            answer = str(size) if size else '4' if custom else sample
            commands.extend([
                f"SET @data={data}, @answer=CONCAT('{answer}',CHAR(10))",
                f"""INSERT INTO testcase (probid,ranknumber,sample,deleted,md5sum_input,md5sum_output)
                    VALUES ({pid},{rank},0,0,MD5(@data),MD5(@answer))""",
                'INSERT INTO testcase_content (testcaseid,input,output) VALUES (LAST_INSERT_ID(),@data,@answer)',
            ])
        sql(';\n'.join(commands + ['COMMIT']))
        assert page.goto(f'{root}/p/{pid}').ok
        expect(page.locator(f'a[href="/team/p/{pid}/trial"]')).to_be_visible()
        page.get_by_role('link', name='测试数据', exact=True).click()
        expect(page.locator('.xmu-page-heading a[href$="/trial"]')).to_have_count(0)
        expect(page.locator(f'.xmu-page-heading a[href="/p/{pid}"]')).to_have_count(1)
        return pid

    def snapshot(pid):
        return sql(f"""SELECT t.testcaseid,t.ranknumber,t.sample,t.deleted,MD5(c.input),MD5(c.output)
                       FROM testcase t JOIN testcase_content c USING (testcaseid)
                       WHERE t.probid={pid} ORDER BY t.ranknumber;
                       SELECT COUNT(*) FROM submission WHERE probid={pid}""")

    def run(pid, code, wrong, correct, *, original=True, large=False, cross=False, reuse=False, weak=False):
        url = f'{root}/team/p/{pid}/trial'
        before = snapshot(pid)
        assert page.goto(url).ok
        panel = page.locator('#trial')
        expect(panel).to_be_visible()
        expect(panel.locator('.trial-heading')).not_to_contain_text('仅生成报告')
        fields = {'_token': panel.get_attribute('data-token'), 'fingerprint': panel.get_attribute('data-fingerprint')}
        version = page.request.get(url + '?status=1', max_redirects=0).json()['version']
        def program(source):
            return {'lang': 'py3', 'code': source}

        generator = 'import sys; print("y"*(int(sys.argv[1])-1))' if cross else 'import sys; print(sys.argv[1])'
        seed = str(5 * MIB) if cross else '2' if reuse else '3'
        draft = {'keep': 'all', 'manual': [], 'seeds': seed, 'solution': program(code), 'generator': program(generator),
                 'validator': program('pass' if weak else 'import sys; sys.exit(0 if sys.stdin.buffer.read(1) else 1)'),
                 'trials': [dict(program(correct), expected='ac'), dict(program(wrong), expected='wa')]}
        old_count = len(calls)
        request_id = token_hex(16)
        data = {**fields, 'version': str(version), 'request_id': request_id, 'draft': json.dumps(draft)}
        denied = page.request.post(url, form={**data, 'action': 'run'}, max_redirects=0)
        assert denied.status == 422 and 'AI' in denied.json()['error']
        data.update(_token=page.locator('#assist-panel').get_attribute('data-token'), action='start', confirm='yes')
        response = page.request.post(url + '/assist', form=data, max_redirects=0)
        assert response.ok and 'no-store' in response.headers['cache-control']
        assert response.json()['id'] == request_id
        status = wait_for_build(page, url, request_id)
        assert len(calls) == old_count + 1 and status['version'] > version
        request = requests[-1]
        assert request['checkerSource'] == ('standard' if large else 'problem')
        assert request['checkerMode'] == ('auto' if large else 'existing')
        assert 'compare' not in request and 'compareArgs' not in request and 'checker' not in request['draft']
        assert ('checker' in request['editable']) == large
        version = status['version']
        report = status['report']
        assert report['reportOnly'] and 'digest' not in report
        prepared = status['state'] == 'ready' and not reuse
        if cross:
            assert report['incremental']
        assert bool(report.get('additionDigest')) == prepared
        assert sql(f'SELECT package IS NOT NULL FROM xmu_problem_build WHERE probid={pid}') == str(int(prepared))
        label = '验题未通过'
        if status['state'] == 'ready':
            assert report['passed'] and len(report['rows']) == int(panel.get_attribute('data-tests')) + (1 if reuse else 2)
            assert report['currentData'] is original and not report.get('privateChecker')
            for row in report['rows']:
                wrong_verdict = 'WA' if original or row['target']['source'] == 'seeds' else 'AC'
                assert [cell['verdict'] for cell in row['results']] == ['AC', 'AC', wrong_verdict]
            page.reload()
            # 即使原点已满足错解判定，缺少有效校验器或边界点尚未写入时也不能打勾。
            expected = 'unverified' if weak else 'verified' if reuse else 'ready'
            label = {'unverified': '待复检', 'verified': '验题通过', 'ready': '草稿通过'}[expected]
            assert status['verification']['state'] == expected
            expect(page.locator('#trial-state')).to_have_text(label)
            if weak:
                expect(page.locator('#trial-missing')).to_contain_text('输入校验器')
            else:
                expect(page.locator('#trial-missing')).to_be_hidden()
            expect(page.locator('#trial-download')).to_be_hidden()
            expect(page.locator('#trial-apply')).to_be_hidden()
            append = page.locator('#trial-append')
            if prepared:
                offer = status['append']
                assert offer['count'] == 1 and offer['prepared'] and offer['approval'] and not offer['reason']
                expect(append).to_have_text('追加 1 个正式点')
                for width, height in [(1366, 800), (390, 844)]:
                    page.set_viewport_size({'width': width, 'height': height})
                    page.evaluate('window.scrollTo(0, 0)')
                    expect(append).to_be_in_viewport(ratio=1)
                    expect(page.locator('#trial-message')).to_be_in_viewport(ratio=1)
                    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
                append.click()
                dialog = page.locator('#trial-append-confirm')
                expect(dialog).to_be_visible()
                dialog.get_by_role('button', name='取消').click()
                expect(dialog).to_be_hidden()
                assert len(calls) == old_count + 1
            else:
                assert 'append' not in status
                expect(append).to_be_hidden()
            # 后台保存的补点文件不能下载或用来替换整题。
            page.goto(f'{root}/team/p/{pid}/edit')
            impact = page.input_value('#problem_edit_form [name=impact]')
            denied = page.request.post(url, form={**fields, 'action': 'apply', 'version': str(version),
                                                   'confirm': 'yes', 'impact': impact}, max_redirects=0)
            assert denied.status == 422 and '仅生成验题报告' in denied.json()['error']
            assert page.request.get(url + f'?download={version}', max_redirects=0).status == 302
        assert snapshot(pid) == before
        page.goto(f'{root}/jury/problems/{pid}')
        expect(page.locator('.xmu-build-state')).to_have_text(label)
        return status

    case = create('Alpha', 'case_sensitive')
    reference = "import sys; sys.stdout.write('Alpha\\n')"
    assert run(case, "print('Alpha')", "print('alpha')", reference, weak=True)['state'] == 'ready'
    assert run(case, "print('Alpha')", "print('alpha')", reference, reuse=True)['state'] == 'ready'
    assert run(case, "print('Alpha')", "print('alpha' if input()=='3' else 'Alpha')", reference, original=False)['state'] == 'ready'
    failed = run(case, "print('alpha')", "print('invalid')", reference)
    assert failed['state'] == 'failed' and failed['report']['rows'][0]['results'][0]['verdict'] == 'WA'
    floating = create('1.0', 'float_tolerance 1e-9')
    assert run(floating, "print('1.0000000005')", "print('1.0001')", "print(1.0)")['state'] == 'ready'
    custom = create('2', 'sign', custom=True)
    # 后台编辑表单需要所有比较器都有可显示的名称。
    assert page.request.get(f'{root}/jury/problems/{custom}/edit').ok
    assert run(custom, 'print(2*int(input()))', 'print(3*int(input()))', 'print(-2*int(input()))')['state'] == 'ready'
    failed = run(custom, 'print(0)', 'print(3*int(input()))', 'print(-2*int(input()))')
    assert failed['state'] == 'failed' and '比较器' in failed['message'] and not failed['report'].get('passed')
    # 原单文件超限、累计已超 32 MiB、新增后刚跨过整包上限，均只能逐点追加。
    for sizes, cross in [([9 * MIB], False), ([7 * MIB] * 5, False), ([7 * MIB] * 4, True)]:
        large = create('2', sizes=sizes)
        before = snapshot(large).splitlines()
        assert run(large, 'import sys; print(len(sys.stdin.buffer.read()))', "print('invalid')", 'print(len(input())+1)',
                   large=True, cross=cross)['state'] == 'ready'
        count = len(calls)
        url = f'{root}/team/p/{large}/trial'
        if cross:
            # 恢复旧版只剩报告和生成输入摘要的情形。复核只走本机，确认前不改题。
            sql(f"""UPDATE xmu_problem_build SET package=NULL,
                    report=JSON_SET(JSON_REMOVE(report,'$.additionDigest'),'$.prepareError',
                        '压缩包超过 8 MiB，请减少本次新增数据。')
                    WHERE probid={large} AND state='ready'""")
        page.goto(url)
        if cross:
            pending = page.request.get(url + '?status=1').json()
            assert not pending['append']['prepared'] and 'prepareError' not in pending['report']
        page.click('#trial-append')
        if cross:
            dialog = page.locator('#trial-append-confirm')
            expect(dialog).to_be_visible(timeout=30000)
            reviewed = page.request.get(url + '?status=1').json()
            assert reviewed['append']['prepared'] and reviewed['version'] == pending['version'] + 1
            assert reviewed['append']['approval'] != pending['append']['approval'] and len(calls) == count
            dialog.get_by_role('button', name='取消').click()
            assert snapshot(large).splitlines() == before
            page.reload()
            page.click('#trial-append')
        with page.expect_navigation():
            page.click('#trial-append-confirm [value=append]')
        expect(page.locator('#trial-state')).to_have_text('验题通过')
        expect(page.locator('#trial-append')).to_be_hidden()
        expect(page.locator('#trial-apply')).to_be_hidden()
        assert len(calls) == count
        after = snapshot(large).splitlines()
        assert after[:-2] == before[:-1] and after[-1] == before[-1] == '0'
        size = 5 * MIB if cross else 2
        assert sql(f"""SELECT LENGTH(c.input),HEX(c.output) FROM testcase t JOIN testcase_content c USING(testcaseid)
                       WHERE t.probid={large} AND t.sample=0 AND t.ranknumber={len(sizes) + 2}""").split() == [
            str(size), f'{size}\n'.encode().hex().upper()]


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True)
    parser.add_argument('--username', required=True)
    args = parser.parse_args()
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        check(browser.new_page(locale='zh-CN'), args.isolated_url.rstrip('/'), args.username, getpass('隔离实例密码 '))
        browser.close()
    print('管理员验题入口、原题比较器、大数据和补点权限检查通过。')
