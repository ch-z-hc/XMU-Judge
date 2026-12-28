"""在专用预览站新建合成题，核对管理员验题、原题比较器、大数据和只读报告。"""
import argparse
from getpass import getpass
import json
import os
from pathlib import Path
import re
from secrets import token_hex
import subprocess
from time import monotonic

from playwright.sync_api import expect, sync_playwright

from problem_build import isolated


ROOT = 'http://127.0.0.1:54982'
PROJECT = Path(__file__).resolve().parents[1]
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


def preview_database(root):
    isolated(root)
    base = Path(os.environ['XMU_BASE'])
    sock = base / 'mysql.sock'
    if (root != ROOT or os.environ.get('DJ_URL') != root or base.resolve() != base
            or not base.is_dir() or base.stat().st_uid != os.getuid() or (base / 'lan').exists()
            or str(sock) != os.environ.get('MYSQL_UNIX_PORT') or not sock.is_socket() or sock.is_symlink()):
        raise ValueError('请加载专用预览站的 scripts/env.sh。')
    subprocess.run(['bash', '-c', 'source scripts/env.sh && managed web && managed db'],
                   cwd=PROJECT, env={**os.environ, 'XMU_PORT': '54982'}, check=True)

    def sql(query):
        # SQL 通过标准输入传入，不在进程参数或失败日志中打印测试程序。
        result = subprocess.run(['mariadb', '--no-defaults', '--protocol=socket', '--socket=' + str(sock),
                                 '--batch', '--skip-column-names', 'domjudge'],
                                input=query, capture_output=True, text=True, timeout=30)
        if result.returncode:
            raise RuntimeError('隔离库读写失败。')
        return result.stdout.strip()

    if sql('SELECT @@socket') != str(sock):
        raise RuntimeError('预览库套接字不匹配。')
    return sql


def check(page, root, user, password):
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

    def run(pid, code, wrong=None):
        url = f'{root}/team/p/{pid}/trial'
        before = snapshot(pid)
        assert page.goto(url).ok
        panel = page.locator('#trial')
        expect(panel).to_be_visible()
        expect(panel.locator('.trial-heading')).not_to_contain_text('仅生成报告')
        fields = {'_token': panel.get_attribute('data-token'), 'fingerprint': panel.get_attribute('data-fingerprint')}
        version = page.request.get(url + '?status=1', max_redirects=0).json()['version']
        blank = {'lang': 'py3', 'code': ''}
        draft = {'keep': 'all', 'manual': [], 'seeds': '', 'solution': {**blank, 'code': code},
                 'generator': blank, 'validator': blank,
                 'trials': [{**blank, 'code': wrong, 'expected': 'wa'}] if wrong else []}
        response = page.request.post(url, form={**fields, 'action': 'run', 'version': str(version),
                                                'request_id': token_hex(16), 'draft': json.dumps(draft)},
                                     max_redirects=0)
        assert response.ok and 'no-store' in response.headers['cache-control']
        end = monotonic() + 90
        while True:
            status = page.request.get(url + '?status=1', max_redirects=0).json()
            assert status['version'] == version + 1
            if status['state'] not in ('queued', 'running'):
                break
            if monotonic() > end:
                raise TimeoutError('等待隔离验题超时。')
            page.wait_for_timeout(250)
        report = status['report']
        assert report['reportOnly'] and 'digest' not in report
        assert sql(f'SELECT package IS NULL FROM xmu_problem_build WHERE probid={pid}') == '1'
        if status['state'] == 'ready':
            assert report['passed'] and len(report['rows']) == int(panel.get_attribute('data-tests')) + 1
            for row in report['rows']:
                assert [cell['verdict'] for cell in row['results']] == (['AC', 'WA'] if wrong else ['AC'])
            page.reload()
            expect(page.locator('#trial-state')).to_have_text('验题通过')
            expect(page.locator('#trial-download')).to_be_hidden()
            expect(page.locator('#trial-apply')).to_be_hidden()
            # 只读报告不提供应用按钮。使用编辑页同一版本的有效关联令牌，确保确实被只读检查拒绝。
            page.goto(f'{root}/team/p/{pid}/edit')
            impact = page.input_value('#problem_edit_form [name=impact]')
            denied = page.request.post(url, form={**fields, 'action': 'apply', 'version': str(version + 1),
                                                   'confirm': 'yes', 'impact': impact}, max_redirects=0)
            assert denied.status == 422 and '仅生成验题报告' in denied.json()['error']
            assert page.request.get(url + f'?download={version + 1}', max_redirects=0).status == 302
        assert snapshot(pid) == before
        page.goto(f'{root}/jury/problems/{pid}')
        expect(page.locator('.xmu-build-state')).to_have_text(
            '验题通过' if status['state'] == 'ready' else '验题未通过')
        return status

    case = create('Alpha', 'case_sensitive')
    assert run(case, "print('Alpha')", "print('alpha')")['state'] == 'ready'
    failed = run(case, "print('alpha')")
    assert failed['state'] == 'failed' and failed['report']['rows'][0]['results'][0]['verdict'] == 'WA'
    floating = create('1.0', 'float_tolerance 1e-9')
    assert run(floating, "print('1.0000000005')", "print('1.0001')")['state'] == 'ready'
    custom = create('2', 'sign', custom=True)
    # 后台编辑表单需要所有比较器都有可显示的名称。
    assert page.request.get(f'{root}/jury/problems/{custom}/edit').ok
    assert run(custom, 'print(-2*int(input()))', 'print(3*int(input()))')['state'] == 'ready'
    failed = run(custom, 'print(0)')
    assert failed['state'] == 'failed' and '比较器' in failed['message'] and not failed['report'].get('passed')
    for sizes in ([9 * MIB], [7 * MIB] * 5):
        large = create('2', sizes=sizes)
        assert run(large, 'import sys; print(len(sys.stdin.buffer.read()))')['state'] == 'ready'


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True)
    parser.add_argument('--username', required=True)
    args = parser.parse_args()
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        check(browser.new_page(locale='zh-CN'), args.isolated_url.rstrip('/'), args.username, getpass('隔离实例密码 '))
        browser.close()
    print('管理员验题入口、原题比较器、大数据和只读报告检查通过。')
