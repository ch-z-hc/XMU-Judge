"""在本机隔离实例提交无效的评委表单，核对字段错误和保留的动态行。"""
import argparse
from getpass import getpass

from playwright.sync_api import sync_playwright

from email_accounts import login
from problem_build import isolated


def check_scope(page):
    # 选中题目后取消选择比赛，不能把已不在范围内的题目再次提交给服务器。
    contests = page.locator('#rejudging_contests')
    if contests.evaluate('field => field.tagName === "OUTPUT"'):
        return

    def change(selected):
        with page.expect_response(lambda r: r.url == page.url and r.request.method == 'POST') as response:
            contests.evaluate("""(field, selected) => {
                if (field.tagName === 'SELECT') field.selectedIndex = selected ? 0 : -1;
                else field.checked = selected;
                $(field).trigger('change');
            }""", selected)
        assert response.value.status == 200
        page.locator('#rejudging_save:enabled').wait_for()
        assert page.locator('#rejudge-retry').is_hidden()

    change(True)
    page.locator('[data-rejudge-field]').evaluate_all("""rows => rows.forEach(row => {
        const option = row.querySelector('option, input[type=checkbox]');
        if (option?.tagName === 'OPTION') option.selected = true;
        else if (option) option.checked = true;
    })""")
    change(False)


def check(page, root, username, password):
    isolated(root)
    page.set_default_timeout(10000)
    login(page, root, username, password)

    def invalid(submit, *, native=True):
        if not native:
            # 模拟缺少原生约束校验的客户端，仍应回到原表单并标记错误字段。
            page.locator('form.xjury-form').evaluate('form => form.noValidate = true')
        with page.expect_navigation() as response:
            page.locator(submit).click()
        assert response.value.status == 422
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')

    def two_rows(add, remove, fields):
        for value in ['qa', 'qb']:
            add.press('Enter')
            fields.last.fill(value)
        remove.first.press('Enter')

    def check_next(add, fields):
        # 第一行已删除，校验失败后再加一行不能覆盖第二行。
        assert fields.count() == 1 and fields.first.input_value() == 'qb'
        add.press('Enter')
        assert fields.evaluate_all("""fields => fields.length === 2 &&
            fields[0].id !== fields[1].id && fields[0].name !== fields[1].name &&
            fields[0].value === 'qb' && fields[1].value === ''""")

    page.goto(root + '/jury/contests/add')
    add = page.locator('[data-add]')
    names = page.locator('[data-collection-holder] [name$="[shortname]"]')
    two_rows(add, page.locator('[data-delete]'), names)
    page.fill('#contest_name', ' 　 ')
    page.fill('#contest_shortname', 'validation')
    page.select_option('#contest_teamCategories', index=1)
    page.fill('#contest_starttimeString', 'invalid')
    page.fill('#contest_endtimeString', ' ')
    page.locator('form.xjury-form details:has(#contest_goldMedals) summary').press('Enter')
    page.check('#contest_medalsEnabled_0')
    page.fill('#contest_goldMedals', '')
    invalid('#contest_save')
    assert page.locator('#contest_endtimeString.is-invalid').is_visible()
    assert page.locator('#contest_goldMedals.is-invalid').is_visible()
    assert page.get_by_text('请填写时间。', exact=True).is_visible()
    assert page.get_by_text('请填写比赛名称。', exact=True).is_visible()
    assert "Can't parse this time" not in page.locator('form.xjury-form').inner_text()
    page.fill('#contest_problems_1_points', '')
    page.check('#contest_medalsEnabled_1')
    invalid('#contest_save', native=False)
    assert page.locator('#contest_problems_1_points.is-invalid').is_visible()
    assert not page.locator('#contest_goldMedals.is-invalid').count()
    check_next(add, names)

    page.goto(root + '/jury/languages/add')
    add = page.get_by_role('button', name='添加扩展名')
    extensions = page.locator('#language_extensions input')
    two_rows(add, page.get_by_role('button', name='移除扩展名'), extensions)
    page.fill('#language_langid', 'add')  # 上游保留的编号，确保不会创建语言。
    page.fill('#language_name', '校验测试')
    for value in ['1倍', '1e50', '1e-50', '1e999', '0']:
        page.fill('#language_timeFactor', value)
        invalid('#language_save')
        assert page.input_value('#language_timeFactor.is-invalid') == value
        assert page.locator('.invalid-feedback', has_text='时间倍率').is_visible()
    page.fill('#language_timeFactor', '1.25')
    invalid('#language_save')
    assert not page.locator('#language_timeFactor.is-invalid').count()
    check_next(add, extensions)

    for path, field, value in [('teams', '#team_penalty', ''), ('categories', '#team_category_sortorder', '256')]:
        page.goto(root + '/jury/' + path + '/add')
        page.locator(field).evaluate('(input, value) => input.value = value', value)
        invalid('form.xjury-form button[type=submit]', native=False)
        assert page.locator(field + '.is-invalid').is_visible()

    page.goto(root + '/jury/rejudgings/add')
    check_scope(page)
    page.fill('#rejudging_reason', ' ')
    page.locator('form.xjury-form details summary').press('Enter')
    page.fill('#rejudging_before', 'invalid')
    invalid('#rejudging_save')
    assert page.locator('#rejudging_reason.is-invalid').is_visible()
    assert page.get_by_text('请填写重判原因。', exact=True).is_visible()
    assert page.locator('#rejudging_before.is-invalid').is_visible()


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True)
    parser.add_argument('--username', default='admin')
    args = parser.parse_args()
    target = args.isolated_url.rstrip('/')
    isolated(target)
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        check(browser.new_page(locale='zh-CN', viewport={'width': 390, 'height': 844}),
              target, args.username, getpass('隔离实例密码 '))
        browser.close()
    print('比赛、语言、队伍、组别、重判的输入校验与动态行保留通过。')
