"""在隔离实例导入合成题，核对多标签页保护和删除草稿后的题库内容。"""
import argparse
from datetime import datetime, timedelta
from getpass import getpass
from io import BytesIO
import json
import re
from urllib.parse import urlsplit
from zipfile import ZipFile
from zoneinfo import ZoneInfo

from playwright.sync_api import expect, sync_playwright

from problem_build import isolated, open_source


def archive():
    data = BytesIO()
    with ZipFile(data, 'w') as package:
        package.writestr('domjudge-problem.ini', 'timelimit = 1\n')
        package.writestr('problem.yaml', 'name: 原数输出\n')
        package.writestr('problem_statement/problem.txt', r"""## 题目描述

给定一个正整数 $n$，输出 $n$。

## 输入格式

一行一个正整数。

## 输出格式

一行一个整数。

## 数据范围

$1 \leq n \leq 10^{5}$。
""")
        for key, n in [('sample', 2), ('secret', 3)]:
            for suffix in ['in', 'ans']:
                package.writestr(f'data/{key}/{n}.{suffix}', f'{n}\n')
        package.writestr('submissions/accepted/main.py', 'print(input())\n')
    return {'name': 'draft.zip', 'mimeType': 'application/zip', 'buffer': data.getvalue()}


def import_problem(page, root, username, password):
    isolated(root)
    page.set_default_timeout(10000)
    page.goto(root + '/login')
    page.fill('#username', username)
    page.fill('#inputPassword', password)
    page.click('button#login')
    page.goto(root + '/team/manage/contests/add')
    assert not page.locator('#review-publish, #release-form, #delete-draft').count()
    day = datetime.now(ZoneInfo('Asia/Shanghai')).date() + timedelta(days=3)
    page.fill('#contest_name', ' 　')
    page.locator('#draft-schedule input[type=radio]').first.check()
    page.fill('#contest-date', day.isoformat())
    page.fill('#contest-time', '14:00')
    page.click('#submit_button')
    expect(page.get_by_text('请填写比赛名称。', exact=True)).to_be_visible()
    expect(page.locator('#contest-date')).to_have_value(day.isoformat())
    expect(page.locator('#contest-time')).to_have_value('14:00')
    page.fill('#contest_name', '草稿回归检查')
    page.click('button[name=continue][value=zip]')
    page.wait_for_url(re.compile(r'/manage/contests/\d+/problems/new\?mode=zip$'))
    draft = page.url.split('/problems/')[0] + '/edit'
    page.locator('input[type=file]').set_input_files(archive())
    page.get_by_role('button', name='导入题面和数据').click()
    page.wait_for_url(re.compile(re.escape(draft) + r'#problem-\d+$'))
    pid = urlsplit(page.url).fragment.removeprefix('problem-')
    expect(page.locator('#draft-messages')).to_contain_text('入队 0 份')
    expect(page.locator(f'#problem-{pid}')).to_be_focused()
    return draft, pid


def check(page, root, username, password):
    draft, pid = import_problem(page, root, username, password)

    def testdata():
        response = page.request.get(f'{root}/p/{pid}/testdata/download')
        assert response.ok
        with ZipFile(BytesIO(response.body())) as data:
            return {name: data.read(name) for name in data.namelist()}

    before = testdata()
    assert {b'2\n', b'3\n'} <= set(before.values())

    # 仅向刚创建的题目写入测试稿，使用旧版本尝试发布前先确保新赛程已存入。
    trial = f'{root}/team/p/{pid}/trial'
    page.goto(trial)
    source = open_source(page)
    expect(source.locator('.monaco-editor')).to_be_visible()
    source.locator('input[type=file]').set_input_files({
        'name': 'sample.py', 'mimeType': 'text/plain', 'buffer': b'print(input())\n',
    })
    expect(source.locator('[data-code-state]')).to_contain_text('行')
    expect(page.locator('#trial-save')).to_have_count(0)
    # 构造旧版已保存的私人草稿，不启动验题。
    blank = {'lang': 'py3', 'code': ''}
    saved = {'keep': 'all', 'manual': [], 'seeds': '', 'trials': [], 'generator': blank, 'validator': blank,
             'solution': {**blank, 'code': page.evaluate('monaco.editor.getModels()[0].getValue()')}}
    response = page.request.post(trial, form={
        'action': 'save', '_token': page.locator('#trial').get_attribute('data-token'),
        'version': '0', 'draft': json.dumps(saved),
    })
    assert response.ok and response.json()['state'] == 'draft'
    page.once('dialog', lambda dialog: dialog.accept())
    page.goto(draft)
    older = [page.context.new_page() for _ in range(3)]
    try:
        release, edit, remove = older
        for tab in older:
            tab.set_default_timeout(10000)
            tab.goto(draft)
        release.click('#review-publish')
        expect(release.locator('#publish-draft')).to_contain_text('14:00–19:00')
        expect(release.locator('[name=is_public]')).to_be_disabled()
        release.check('[name=reviewed]')
        remove.click('#delete-draft')
        expect(remove.locator('#discard-draft')).to_contain_text('保留题库题目')
        edit.click('#toggle-schedule')
        edit.fill('#contest_name', '未保存的标题')
        edit.fill('#contest-time', '12:45')
        page.click('#toggle-schedule')
        page.fill('#contest_name', '新赛程')
        page.fill('#contest-time', '15:30')
        page.fill('#contest_duration', '3')
        page.locator(f'#problem-{pid} [data-next^=testdata]').click()
        page.click('#continue-draft button[value=cancel]')
        expect(page.locator('#contest-time')).to_have_value('15:30')
        page.locator(f'#problem-{pid} [data-next^=testdata]').click()
        page.click('#continue-draft button[value=save]')
        page.get_by_role('link', name='返回比赛设置').click()
        expect(page.locator(f'#problem-{pid}')).to_be_focused()
        expect(page.locator('.xmu-draft-info')).to_contain_text('15:30–18:30')

        release.click('[name=is_public]')
        expect(release.locator('#draft-messages')).to_contain_text('操作已取消')
        remove.click('#remove-draft button[type=submit]')
        expect(remove.locator('#draft-messages')).to_contain_text('未删除')
        edit.click('#submit_button')
        expect(edit.locator('.xmu-draft-conflict')).to_contain_text('新赛程')
        expect(edit.locator('#contest_name')).to_have_value('未保存的标题')
        expect(edit.locator('#contest-time')).to_have_value('12:45')
        assert not edit.locator('#release-form, #remove-draft, #submit_button').count()
    finally:
        for tab in older:
            tab.close()

    page.goto(draft)
    expect(page.locator('.xmu-draft-info')).to_contain_text('15:30–18:30')
    page.click('#delete-draft')
    page.click('#remove-draft button[type=submit]')
    page.wait_for_url(root + '/contests')
    expect(page.locator('body')).to_contain_text('草稿比赛已删除')
    assert testdata() == before
    page.goto(trial)
    expect(open_source(page).locator('.monaco-editor')).to_be_visible()
    assert page.evaluate('monaco.editor.getModels()[0].getValue().trim()') == 'print(input())'


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True)
    parser.add_argument('--username', required=True)
    args = parser.parse_args()
    isolated(args.isolated_url)
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        check(browser.new_context(locale='zh-CN').new_page(), args.isolated_url, args.username, getpass('隔离办赛账号密码 '))
        browser.close()
    print('导入、验题草稿保留、赛程冲突和发布确认检查通过。')
