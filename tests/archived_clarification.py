"""在隔离实例检查已归档比赛的答疑列表、弹窗和独立页面。"""
import argparse
from getpass import getpass
from urllib.parse import urlsplit

from playwright.sync_api import sync_playwright


def check_archived_clarification(page, root, cid, clar_id=None, hidden_id=None):
    records = f'/practice/{cid}/records'
    prefix = f'/team/practice/{cid}/clarification/'
    assert page.goto(root + records).ok
    links = page.locator('.xmu-clarifications a[data-ajax-modal]')
    hrefs = links.evaluate_all("links => links.map(link => link.getAttribute('href'))")
    assert hrefs and all(href.startswith(prefix) for href in hrefs)
    assert not page.locator('.xmu-clarifications :is(.unseen, [data-ajax-modal-after])').count()
    detail = prefix + str(clar_id) if clar_id else hrefs[0]
    if hidden_id:
        # 指定另一队的私信或另一场比赛的公告，列表和直接访问均不得显示。
        assert prefix + str(hidden_id) not in hrefs
        assert page.request.get(root + prefix + str(hidden_id)).status == 404

    readonly = 'form[name=team_clarification], #collapsereplyform, #clarification-reply-button'
    with page.expect_response(lambda r: r.url.split('?')[0] == root + detail) as response:
        links.and_(page.locator(f'[href="{detail}"]')).first.press('Enter')
    assert response.value.ok and 'no-store' in response.value.headers['cache-control']
    modal = page.locator('.modal.show:focus-within')
    modal.locator('.clarificationform').wait_for()
    messages = modal.locator('.card-text').all_text_contents()
    assert messages and not modal.locator(readonly).count()
    page.keyboard.press('Escape')
    page.locator('.modal-backdrop').wait_for(state='hidden')
    assert page.url == root + records

    direct = page.goto(root + detail)
    assert direct.ok and 'no-store' in direct.headers['cache-control']
    assert page.title() == '答疑' and not page.locator(readonly).count()
    assert page.locator('.clarificationform .card-text').all_text_contents() == messages
    assert page.locator('#menuDefault a.nav-link.active').get_attribute('href') == records
    return len(messages)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True)
    parser.add_argument('--username', required=True)
    parser.add_argument('--cid', type=int, required=True)
    parser.add_argument('--clar-id', type=int)
    parser.add_argument('--hidden-id', type=int)
    args = parser.parse_args()
    root = args.isolated_url.rstrip('/')
    target = urlsplit(root)
    if target.scheme != 'http' or target.hostname != '127.0.0.1' or target.port in (None, 80, 443, 3188, 8080):
        parser.error('请使用本机隔离实例。')
    password = getpass('测试账号密码：')
    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        page = browser.new_page(locale='zh-CN')
        page.set_default_timeout(8000)
        page.goto(root + '/login?contests=1')
        page.fill('#username', args.username)
        page.fill('#inputPassword', password)
        page.click('#login')
        page.wait_for_url(root + '/contests')
        count = check_archived_clarification(page, root, args.cid, args.clar_id, args.hidden_id)
        browser.close()
    print(f'归档答疑弹窗和独立页面均显示 {count} 条可见消息。')
