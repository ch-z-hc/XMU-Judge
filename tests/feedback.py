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

    def login(account, width=1280, via_home=False, page=None):
        if page is None:
            page = browser.new_context(locale='zh-CN', viewport={'width': width, 'height': 810},
                                       permissions=['clipboard-write', 'clipboard-read']).new_page()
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
        with page.expect_response(lambda r: r.request.method == 'POST' and '/feedback' in r.url and r.status != 204) as res:
            page.keyboard.press('Enter')
        assert res.value.status == 200, res.value.status

    def guarded(page):
        return page.evaluate("!window.dispatchEvent(new Event('beforeunload', {cancelable: true}))")

    def lose_response(page):
        # 让服务器先落库，只丢弃浏览器收到的响应。
        saved = []

        def drop(route):
            saved.append(route.fetch())
            route.abort()

        page.route(page.locator('form').evaluate('el => el.action'), drop, times=1)
        page.focus('textarea')
        page.keyboard.press('Enter')
        expect(page.locator('#feedback-error')).to_contain_text('内容已保留')
        assert guarded(page)
        assert len(saved) == 1 and saved[0].status == 200
        return saved[0].json()['url']

    reporter = login(owner, via_home=True)
    assert reporter.url.startswith(root + '/feedback')
    reporter.goto(root + '/contests')
    sample = reporter.locator('main :is(table, .ui.placeholder.segment)').first
    wide = sample.screenshot()
    reporter.set_viewport_size({'width': 390, 'height': 810})
    image = sample.screenshot()
    reporter.set_viewport_size({'width': 1280, 'height': 810})
    # 弱网下用户可能在脚本就绪前选好图片，接管表单后仍需预览并允许单独发送。
    held = []
    reporter.route('**/js/xmu-feedback.js*', held.append, times=1)
    reporter.goto(root + '/feedback?new=1', wait_until='commit')
    reporter.locator('input[type=file]').set_input_files({'name': 'early.png', 'mimeType': 'image/png', 'buffer': image})
    held[0].continue_()
    reporter.wait_for_load_state('domcontentloaded')
    expect(reporter.locator('#previews img')).to_be_visible()
    expect(reporter.locator('.send')).to_be_enabled()
    assert guarded(reporter)
    reporter.locator('.remove').click()
    expect(reporter.locator('.send')).to_be_disabled()
    assert not guarded(reporter)
    paste(reporter, image)
    assert guarded(reporter)
    reporter.locator('#previews img').click()
    expect(reporter.locator('dialog')).to_be_visible()
    reporter.keyboard.press('Tab')
    zoom = reporter.get_by_role('button', name='放大图片')
    expect(zoom).to_be_focused()
    zoom.press('Space')
    expect(zoom).to_have_attribute('aria-pressed', 'true')
    zoom.press('Enter')
    expect(zoom).to_have_attribute('aria-pressed', 'false')
    reporter.keyboard.press('Escape')
    reporter.locator('.remove').click()
    expect(reporter.locator('.send')).to_be_disabled()
    assert not guarded(reporter)
    paste(reporter, image)
    reporter.fill('textarea', '比赛列表在手机上显示不全')
    reporter.keyboard.press('Shift+Enter')
    reporter.keyboard.insert_text('横屏时可以看到完整的比赛名称。')
    assert '\n' in reporter.input_value('textarea')
    assert reporter.evaluate("""() => document.querySelector('textarea').dispatchEvent(
        new KeyboardEvent('keydown', {key:'Enter', isComposing:true, bubbles:true, cancelable:true}))""")
    capture(reporter, 'draft')
    other_tab = browser.new_page(storage_state=reporter.context.storage_state(), viewport={'width': 390, 'height': 810})
    other_tab.goto(root + '/feedback?new=1')
    other_tab.fill('textarea', '保留当前草稿')
    reporter.bring_to_front()
    reporter.route(reporter.locator('form').evaluate('el => el.action'), lambda route: route.fulfill(json={}), times=1)
    send(reporter)
    expect(reporter.locator('#feedback-error')).to_contain_text('内容已保留')
    assert guarded(reporter)
    first_url = lose_response(reporter)
    expect(reporter.locator('#previews img')).to_be_visible()
    expect(reporter.locator('textarea')).to_have_value(re.compile('比赛列表'))
    # 确认新对话后，直至原页面完全离开都不能再往旧输入框打字。
    reporter.evaluate("""() => addEventListener('pagehide', () => {
        sessionStorage.setItem('leaving-readonly', String(document.querySelector('textarea').readOnly));
    }, {once: true})""")
    reporter.route(root + first_url, lambda route: route.abort('aborted'), times=1)
    send(reporter)
    reopen = reporter.get_by_role('link', name='反馈已发送，查看对话')
    expect(reopen).to_be_visible()
    assert not guarded(reporter) and reporter.locator('textarea').is_hidden()
    reopen.press('Enter')
    reporter.wait_for_url(re.compile(r'/feedback/\d+$'))
    assert reporter.evaluate("sessionStorage.getItem('leaving-readonly')") == 'true'
    thread = reporter.url
    assert urlsplit(thread).path == first_url
    expect(reporter.locator('article')).to_have_count(1)
    other_tab.bring_to_front()
    other_tab.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    other_tab.locator('.list-toggle').click(timeout=5000)
    entry = other_tab.locator(f'.entry[href="{first_url}"]')
    expect(entry).to_be_visible()
    # 切到其他对话前允许取消，取消后保留尚未发送的内容。
    assert guarded(other_tab)
    dialogs = []
    other_tab.once('dialog', lambda d: (dialogs.append(d.type), d.dismiss()))
    entry.press('Enter')
    assert dialogs == ['beforeunload']
    other_tab.keyboard.press('Escape')
    expect(other_tab.locator('textarea')).to_have_value('保留当前草稿')
    other_tab.close()
    picture = reporter.locator('article img').get_attribute('src')
    assert reporter.request.get(root + picture).headers['content-type'] == 'image/webp'
    layout(reporter)
    reporter.go_back()
    expect(reporter.locator('textarea')).to_be_editable()
    expect(reporter.locator('textarea')).to_have_value('')
    assert not guarded(reporter) and not reporter.locator('#previews img').count()
    # 确认放弃后在另一标签页注销、换账号，再后退时不应恢复上个账号的内容。
    reporter.fill('textarea', '上个账号已放弃的内容')
    reporter.once('dialog', lambda dialog: dialog.accept())
    reporter.locator('.top nav a[href="/"]').click()
    reporter.wait_for_url(root + '/')
    sibling = reporter.context.new_page()
    sibling.goto(root + reporter.locator('#menuDefault a[href^="/logout"]').get_attribute('href'))
    outsider = login(other, page=sibling)
    reporter.bring_to_front()
    reporter.go_back()
    expect(reporter.locator('textarea')).to_have_value('')
    expect(reporter.locator('.send')).to_be_disabled()
    assert not guarded(reporter) and not reporter.locator(f'.entry[href="{first_url}"]').count()
    reporter.close()
    print('粘贴、预览、移除、输入法选词、换行和回车发送通过', flush=True)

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
    # 等待回执时已移焦到截图，失败后按回车仍应查看图片，不能再次发送。
    held = []
    staff.route(staff.url, held.append, times=1)
    staff.fill('textarea', '尚未发送的回复')
    with staff.expect_request(lambda r: r.method == 'POST' and r.url == staff.url):
        staff.keyboard.press('Enter')
    staff.keyboard.press('Shift+Tab')
    expect(staff.locator('.attachments a')).to_be_focused()
    held[0].fulfill(status=422, body='模拟发送失败')
    expect(staff.locator('#feedback-error')).to_contain_text('模拟发送失败')
    expect(staff.locator('.attachments a')).to_be_focused()
    staff.keyboard.press('Enter')
    expect(staff.locator('dialog')).to_be_visible()
    expect(staff.locator('textarea')).to_have_value('尚未发送的回复')
    staff.keyboard.press('Escape')
    paste(staff, wide)
    staff.fill('textarea', '收到，方便说一下手机型号和浏览器吗？')
    # 消息已送达但列表刷新尚未返回时，应能继续起草下一条回复。
    held = []
    staff.route(staff.url + '?since=*', held.append, times=1)
    send(staff)
    expect(staff.locator('textarea')).to_be_editable()
    assert not guarded(staff)
    staff.fill('textarea', '继续输入')
    held[0].continue_()
    expect(staff.locator('article.mine')).to_have_count(1)
    expect(staff.locator('textarea')).to_have_value('继续输入')
    assert guarded(staff)
    staff.fill('textarea', '')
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

    phone.fill('textarea', '原稿')
    lose_response(phone)
    phone.fill('textarea', '改过的正文')
    send(phone)
    mine = phone.locator('article.mine')
    expect(mine).to_have_count(4)
    expect(mine.nth(2)).to_contain_text('原稿')
    expect(mine.nth(3)).to_contain_text('改过的正文')

    picker = phone.locator('input[type=file]')
    phone.fill('textarea', '替换同名截图')
    picker.set_input_files({'name': 'screen.png', 'mimeType': 'image/png', 'buffer': image})
    lose_response(phone)
    phone.locator('.remove').click()
    picker.set_input_files({'name': 'screen.png', 'mimeType': 'image/png', 'buffer': wide})
    send(phone)
    expect(mine).to_have_count(6)
    pictures = [mine.nth(i).locator('img').get_attribute('src') for i in (4, 5)]
    assert phone.request.get(root + pictures[0]).body() != phone.request.get(root + pictures[1]).body()
    print('丢失响应后原稿重试不重复，改正文、换同名图片均保留新消息', flush=True)

    def refresh_phone():
        phone.bring_to_front()
        phone.evaluate("document.dispatchEvent(new Event('visibilitychange'))")

    def reply_while_covered(body):
        staff.fill('textarea', body)
        send(staff)
        refresh_phone()
        expect(phone.locator('article.theirs').last).to_contain_text(body)
        assert phone.request.get(root + '/feedback/count').json()['count'] == 1

    def is_read(response):
        return response.request.method == 'POST' and response.url == thread and response.status == 204

    phone.locator('.list-toggle').click()
    reply_while_covered('历史列表打开时收到')
    with phone.expect_response(is_read):
        phone.locator('.close').click()
    assert phone.request.get(root + '/feedback/count').json()['count'] == 0

    phone.locator('article.mine img').last.click()
    expect(phone.locator('#viewer')).to_be_visible()
    reply_while_covered('查看截图时收到')
    with phone.expect_response(is_read):
        phone.keyboard.press('Escape')
    assert phone.request.get(root + '/feedback/count').json()['count'] == 0

    # 另一个客户端补充长消息，原窗口收起列表时最新回复已滚出视口。
    phone.locator('.list-toggle').click()
    reply_while_covered('需要滚回去才能看到的回复')
    result = phone.request.post(thread, headers={'X-Requested-With': 'XMLHttpRequest'}, form={
        '_token': phone.input_value('[name="_token"]'), 'key': phone.input_value('[name="key"]'),
        'body': '补充信息\n' * 80,
    })
    assert result.status == 200
    refresh_phone()
    expect(mine).to_have_count(7)
    phone.locator('.close').click()
    reply = phone.locator('article.theirs').last
    expect(reply).not_to_be_in_viewport()
    assert phone.request.get(root + '/feedback/count').json()['count'] == 1
    with phone.expect_response(is_read):
        reply.scroll_into_view_if_needed()
    assert phone.request.get(root + '/feedback/count').json()['count'] == 0
    print('历史列表、图片查看器和长消息遮挡时保留未读，回复显示后确认已读', flush=True)

    # 输入框增高、添加截图后仍显示最新消息。向上翻阅时保留阅读位置。
    phone.set_viewport_size({'width': 320, 'height': 520})
    stream = phone.locator('#stream')
    stream.evaluate('el => el.scrollTop = el.scrollHeight')
    phone.evaluate('new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))')
    phone.fill('textarea', '多行反馈\n' * 20)
    picker.set_input_files([{'name': f'feedback-{i}.png', 'mimeType': 'image/png', 'buffer': image}
                            for i in range(4)])
    expect(phone.locator('#previews img')).to_have_count(4)
    assert phone.locator('#previews img').evaluate_all('els => new Set(els.map(el => el.getBoundingClientRect().top)).size === 1')
    assert stream.evaluate('el => el.clientHeight > 60 && el.scrollHeight - el.scrollTop - el.clientHeight <= 1')
    phone.set_viewport_size({'width': 568, 'height': 240})
    picker.set_input_files({'name': 'extra.png', 'mimeType': 'image/png', 'buffer': image})
    expect(phone.locator('#feedback-error')).to_contain_text('最多发送')
    assert stream.evaluate('el => el.clientHeight >= 28 && el.scrollHeight - el.scrollTop - el.clientHeight <= 1')
    assert phone.evaluate("""() => document.documentElement.scrollWidth <= innerWidth &&
        [...document.querySelectorAll('textarea, .send, .remove, #feedback-error')].every(el => {
            const r = el.getBoundingClientRect();
            return el.contains(document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2));
        })""")
    phone.set_viewport_size({'width': 320, 'height': 520})
    phone.locator('.remove').last.click()
    phone.locator('.list-toggle').click()
    phone.evaluate("""() => {
        const files = new DataTransfer();
        files.items.add(new File(['image'], 'test.png', {type: 'image/png'}));
        document.dispatchEvent(new ClipboardEvent('paste', {clipboardData: files}));
        document.dispatchEvent(new DragEvent('drop', {dataTransfer: files}));
    }""")
    phone.keyboard.press('Escape')
    expect(phone.locator('#previews img')).to_have_count(3)
    stream.evaluate('el => el.scrollTop = 0')
    phone.evaluate('new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))')
    phone.fill('textarea', '短消息')
    assert stream.evaluate('el => el.scrollTop === 0')
    print('窄屏截图、输入区高度变化、列表遮挡和阅读位置检查通过', flush=True)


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
