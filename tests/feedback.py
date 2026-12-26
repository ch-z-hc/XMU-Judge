"""对一次性隔离实例运行。需要选手、另一选手和管理员各一个，测试会写入图文反馈。"""
import argparse
import base64
import os
import re
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright


def check(browser, root, owner, other, admin, capture=lambda page, name: None):
    target = urlsplit(root)
    assert target.scheme == 'http' and target.hostname == '127.0.0.1'
    assert target.port and target.port not in (80, 443, 3188, 8080)
    assert len({owner[0], other[0], admin[0]}) == 3

    def login(account, width=1280, via_home=False):
        page = browser.new_page(locale='zh-CN', viewport={'width': width, 'height': 810},
                                permissions=['clipboard-write', 'clipboard-read'])
        page.set_default_timeout(9000)
        page.goto(root + ('/' if via_home else '/login'))
        if via_home:
            assert not page.locator('.xmu-feedback-entry').count()
            page.locator('.xmu-account a[href^="/login"]').click()
            page.wait_for_url(root + '/login*')
        page.fill('#username', account[0])
        page.fill('#inputPassword', account[1])
        with page.expect_navigation():
            page.click('button#login')
        assert '/login' not in page.url
        if via_home:
            page.goto(root + '/')
            page.locator('.home-contact .xmu-feedback-entry').click()
            page.wait_for_url(root + '/feedback*')
        return page

    def paste(page, image):
        page.bring_to_front()
        page.evaluate("""async src => {
            const bytes = new Blob([Uint8Array.from(atob(src), c => c.charCodeAt(0))], {type: 'image/png'});
            await navigator.clipboard.write([new ClipboardItem({'image/png': bytes})]);
        }""", base64.b64encode(image).decode())
        page.focus('textarea')
        page.keyboard.press('Control+v')
        expect(page.locator('#previews img')).to_be_visible()
        page.locator('#previews img[src]').evaluate('img => img.decode()')

    def layout(page):
        for width in [320, 390, 768, 1280]:
            page.set_viewport_size({'width': width, 'height': 810})
            assert page.evaluate("""() => document.documentElement.scrollWidth <= innerWidth &&
                [...document.querySelectorAll('textarea, .send, .attachments img, .top nav')].every(el =>
                    el.getBoundingClientRect().right <= innerWidth)"""), width

    def send(page):
        with page.expect_response(lambda r: r.request.method == 'POST' and '/feedback' in r.url) as res:
            page.keyboard.press('Enter')
        assert res.value.status == 200, res.value.status

    reporter = login(owner, via_home=True)
    assert reporter.url.startswith(root + '/feedback')
    reporter.goto(root + '/contests')
    wide = reporter.locator('main table').first.screenshot()
    reporter.set_viewport_size({'width': 390, 'height': 810})
    image = reporter.locator('main table').first.screenshot()
    reporter.set_viewport_size({'width': 1280, 'height': 810})
    reporter.goto(root + '/feedback?new=1')
    expect(reporter.locator('.send')).to_be_disabled()
    paste(reporter, image)
    reporter.locator('#previews img').click()
    expect(reporter.locator('dialog')).to_be_visible()
    reporter.keyboard.press('Escape')
    reporter.locator('.remove').click()
    expect(reporter.locator('.send')).to_be_disabled()
    paste(reporter, image)
    reporter.fill('textarea', '比赛列表在手机上显示不全')
    reporter.keyboard.press('Shift+Enter')
    reporter.keyboard.insert_text('横屏时可以看到完整的比赛名称。')
    assert '\n' in reporter.input_value('textarea')
    assert reporter.evaluate("""() => document.querySelector('textarea').dispatchEvent(
        new KeyboardEvent('keydown', {key:'Enter', isComposing:true, bubbles:true, cancelable:true}))""")
    capture(reporter, 'draft')
    send(reporter)
    reporter.wait_for_url(re.compile(r'/feedback/\d+$'))
    thread = reporter.url
    expect(reporter.locator('article')).to_have_count(1)
    picture = reporter.locator('article img').get_attribute('src')
    assert reporter.request.get(root + picture).headers['content-type'] == 'image/webp'
    layout(reporter)
    reporter.close()
    print('粘贴、预览、移除、输入法选词、换行和回车发送通过', flush=True)

    outsider = login(other)
    assert outsider.request.get(thread).status == 404
    assert outsider.request.get(root + picture).status == 404
    assert outsider.request.get(root + '/jury/feedback').status == 403
    assert outsider.request.get(root + '/feedback/count?inbox=1').status == 403
    outsider.close()

    staff = login(admin)
    staff.goto(root + '/jury')
    badge = staff.locator('.xmu-feedback-entry span')
    expect(badge).to_be_visible()
    capture(staff, 'queue')
    staff.set_viewport_size({'width': 360, 'height': 810})
    capture(staff, 'queuesm')
    assert staff.evaluate("""() => {
        const link = document.querySelector('.xjury-bar .xmu-feedback-entry').getBoundingClientRect();
        const bar = document.querySelector('.xjury-bar-links').getBoundingClientRect();
        return link.right <= innerWidth && link.top < bar.bottom;
    }""")
    staff.set_viewport_size({'width': 1280, 'height': 810})
    staff.locator('.xmu-feedback-entry').click()
    staff.wait_for_url(thread.replace('/feedback/', '/jury/feedback/'))
    expect(staff.locator('article.theirs')).to_contain_text('比赛列表')
    staff.locator('article img').click()
    expect(staff.locator('dialog')).to_be_visible()
    staff.keyboard.press('Escape')
    paste(staff, wide)
    staff.fill('textarea', '收到，方便说一下手机型号和浏览器吗？')
    send(staff)
    expect(staff.locator('article.mine')).to_have_count(1)
    expect(staff.locator('article.mine img')).to_be_visible()
    expect(staff.locator('.entry[aria-current]')).to_contain_text('已回复')
    layout(staff)
    capture(staff, 'inbox')
    print('权限隔离、管理员待回复数和图文回复通过', flush=True)

    phone = login(owner, 390)
    phone.goto(root + '/')
    expect(phone.locator('.xmu-feedback-entry span')).to_be_visible()
    phone.locator('.xmu-feedback-entry').click()
    phone.wait_for_url(thread)
    expect(phone.locator('article.theirs')).to_contain_text('手机型号')
    expect(phone.locator('article.theirs img')).to_be_visible()
    expect(phone.locator('article.theirs img')).to_have_js_property('complete', True)
    assert phone.locator('article.theirs img').evaluate('img => img.naturalWidth > 0')
    assert phone.request.get(root + '/feedback/count').json()['count'] == 0
    phone.locator('.list-toggle').click()
    expect(phone.locator('.entry[aria-current]')).to_be_visible()
    phone.locator('.close').click()
    capture(phone, 'phone')
    paste(phone, image)
    send(phone)
    expect(phone.locator('article.mine')).to_have_count(2)
    expect(staff.locator('article.theirs')).to_have_count(2, timeout=22000)
    expect(staff.locator('.entry[aria-current]')).to_contain_text('待回复')
    print('新会话读取、未读清除、窄屏列表、纯图片追问和后台自动更新通过', flush=True)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-url', required=True)
    parser.add_argument('--owner', required=True)
    parser.add_argument('--other', required=True)
    parser.add_argument('--admin', required=True)
    args = parser.parse_args()
    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        check(browser, args.isolated_url.rstrip('/'), (args.owner, os.environ['TEST_OWNER_PASSWORD']),
              (args.other, os.environ['TEST_OTHER_PASSWORD']), (args.admin, os.environ['TEST_ADMIN_PASSWORD']))
        browser.close()
