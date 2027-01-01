"""用 Chromium 检查 XMU Judge 访客访问权限，可选用测试账号检查归档示例赛。需要 Python Playwright。"""
import argparse
from getpass import getpass
from pathlib import Path
from urllib.parse import urlencode

from playwright.sync_api import sync_playwright


def check_guide(page):
    assert '补题情况' in page.locator('[aria-labelledby=guide-practice-title]').inner_text()
    assert '我的题目' in page.locator('[aria-labelledby=guide-build-title]').inner_text()
    page.set_viewport_size({'width': 320, 'height': 568})
    page.evaluate('document.fonts.ready')
    win = page.get_by_role('tab', name='Windows')
    unix = page.get_by_role('tab', name='macOS / Linux')
    copy = page.get_by_role('button', name='复制安装命令')
    box = page.locator('.guide-box-body')
    # 模拟拒绝复制和延迟回调，不触碰系统剪贴板。
    page.evaluate("""() => {
        Object.defineProperty(navigator, 'clipboard', {value: {
            writeText: text => new Promise(resolve => {
                window.copied = text;
                window.finishCopy = resolve;
            })
        }});
        document.execCommand = () => false;
    }""")
    win.press('Enter')
    box.evaluate('el => el.scrollLeft = el.scrollWidth')
    assert box.evaluate('el => el.scrollLeft > 0')
    copy.press('Enter')
    assert page.evaluate('window.copied') == 'irm https://xmuxcpc.cn/tools/submit/install.ps1 | iex'
    win.press('ArrowRight')
    assert unix.evaluate("el => el.matches(':focus[aria-selected=true]')")
    assert box.evaluate('el => el.scrollLeft === 0')
    page.evaluate('window.finishCopy()')
    assert copy.inner_text() == '复制'
    page.evaluate('() => { navigator.clipboard.writeText = () => Promise.reject() }')
    copy.press('Enter')
    assert copy.inner_text() == '已选中，请复制'
    assert page.evaluate('getSelection().toString()') == page.get_by_role('tabpanel').inner_text()
    assert page.get_by_role('tabpanel').inner_text() == 'curl -fsSL https://xmuxcpc.cn/tools/submit/install.sh | sh'
    assert unix.evaluate('''tab => tab.getBoundingClientRect().right <=
        document.querySelector('[data-guide-copy]').getBoundingClientRect().left''')
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')


def check_contest_ui(page):
    """选手页保留 DOMjudge 的字号、题卡和比赛指定的气球色。"""
    assert page.locator('html[data-xmu-contest]').count() == 1
    assert not page.locator('link[href*="/custom/xmu-components.css"]').count()
    assert not page.locator('.xmu-board img[src*="/images/xmu-avatar.svg"]').count()
    brand = page.locator('.xmu-dj-header .xmu-brand')
    assert brand.evaluate("el => getComputedStyle(el).fontSize === '22px'")
    assert page.locator('.problem-badge[style]').evaluate_all("""badges => badges.every(badge =>
        !badge.style.backgroundColor.startsWith('var('))""")


def check_ui(page):
    """按浏览器实际渲染结果检查共用样式，排除公式、图标及编辑器的内部节点。"""
    assert not page.locator('html[data-xmu-contest], img[src*="/images/xmu-contest-avatar.svg"]').count()
    assert page.locator('link[href*="/custom/xmu-components.css"]').count() == 1
    issues = page.evaluate("""() => {
        const sizes = new Set();
        const issues = new Set();
        for (const el of document.querySelectorAll('header.xmu-navigation *, main *')) {
            if (el.offsetWidth <= 1 || el.offsetHeight <= 1 ||
                el.closest('.katex, math, svg, .visually-hidden, .monaco-editor, [aria-hidden=true]')) continue;
            if (![...el.childNodes].some(node => node.nodeType === 3 && node.textContent.trim()) &&
                !el.matches('input, textarea, select')) continue;
            const style = getComputedStyle(el);
            if (style.visibility !== 'visible') continue;
            sizes.add(style.fontSize);
            if (!['12px', '14px', '18px'].includes(style.fontSize) && !el.closest('#home-title')) {
                issues.add(el.localName + (el.classList.length ? '.' + el.classList[0] : '') + ' ' + style.fontSize);
            }
            if (style.transitionDuration !== '0s') issues.add(el.localName + ' transition');
        }
        if (sizes.size > 4) issues.add([...sizes].join(', '));
        return [...issues];
    }""")
    assert not issues, issues


def check(page, root, username=None, password=None):
    restricted = ', '.join(f'#menuDefault a[href="{path}"]' for path in ['/contests', '/p', '/submissions', '/rating'])
    shortcuts = '.home-details a[href="/p"], .home-details a[href="/contests"]'

    def check_tab():
        assert page.locator('head title').count() == 1
        assert page.title() and not page.title().endswith(' · XMU Judge')
        assert page.locator('head link[rel="icon"][type="image/svg+xml"][href*="/images/xmu-icon.svg"]').count() == 1

    def visit(path):
        response = page.goto(root + path)
        assert response.ok, (path, response.status)
        check_tab()
        assert not page.locator('a[href^="/public/"], a[href="/public"], a[href^="/public?"], form[action^="/public/"]').count(), path
        page.evaluate('document.fonts.ready')
        check_ui(page)
        assert page.locator('#menuDefault').count() == 1, path
        assert not page.locator('#menuDefault a[href="/jury"]').count(), path
        assert page.locator('html').get_attribute('lang') == 'zh-CN', path

    visit('/')
    assert page.url == root + '/' and page.title() == 'XMU XCPC'
    assert not page.locator('.xmu-feedback-entry').count()
    assert page.get_by_role('navigation', name='主导航').is_visible()
    assert page.locator('#menuDefault a.header[aria-current="page"]').get_attribute('href') == '/'
    brand = page.get_by_role('link', name='XMU Judge 首页').get_by_role('img', name='XMU Judge')
    assert brand.is_visible() and brand.inner_text() == 'XMU_'
    assert page.locator('.home-contact strong').all_inner_texts() == ['1025742238', '3385874961']
    page.evaluate("""Object.defineProperty(navigator, 'clipboard', {value: {
        writeText: async text => { window.copied = text; }
    }})""")
    for number in ['1025742238', '3385874961']:
        button = page.get_by_role('button', name='复制 QQ 号 ' + number, exact=True)
        assert button.evaluate('el => el.querySelector("strong") === document.getElementById(el.dataset.xmuCopyTarget)')
        assert button.locator('strong').inner_text() == number
        button.press('Enter')
        assert page.evaluate('window.copied') == number and button.get_by_role('status').inner_text() == '已复制'
        assert button.evaluate("""el => {
            const style = getComputedStyle(el);
            const edge = el.getBoundingClientRect().bottom + parseFloat(style.outlineOffset) + parseFloat(style.outlineWidth);
            return el.querySelector('[role="status"]').getBoundingClientRect().top >= edge;
        }""")
    assert page.locator('.home-intro img').evaluate('img => img.complete && img.naturalWidth > 0')
    assert '团体程序设计天梯赛' in page.locator('.home-description').inner_text()
    assert '天梯赛' in page.locator('meta[name="description"]').get_attribute('content')
    assert not page.locator(restricted).count()
    assert not page.locator('a[href="/tracker"]').count()
    assert not page.locator(shortcuts).count()
    assert page.locator('#menuDefault a[href^="/login"]').is_visible()
    assert page.locator('.home-details tbody tr').count() == 3
    for width in [320, 390, 768, 1024, 1440]:
        page.set_viewport_size({'width': width, 'height': 844})
        assert page.evaluate('width => document.documentElement.scrollWidth <= width', width), width
        assert page.locator('#menuDefault').evaluate('el => el.scrollWidth <= el.clientWidth && el.offsetHeight <= 52'), width
        check_ui(page)
        assert page.evaluate('''() => {
            const left = selector => document.querySelector(selector).getBoundingClientRect().left;
            return Math.abs(left('#menuDefault .xmu-brand') - left('#home-title')) <= 1;
        }'''), width
        assert page.locator('.xmu-home table, .home-contact, .home-intro img').evaluate_all(
            'els => els.every(el => el.getBoundingClientRect().right <= document.body.clientWidth)'), width
        assert page.locator('.season-overview').evaluate('t => t.offsetWidth <= t.parentElement.clientWidth + 1'), width
        assert page.locator('.home-contact button').evaluate_all(
            '([a, b]) => a.offsetTop === b.offsetTop && a.offsetLeft + a.offsetWidth < b.offsetLeft'), width
    page.set_viewport_size({'width': 390, 'height': 844})
    recent = page.locator('.home-details tbody tr').all_inner_texts()
    assert page.locator('.home-season-heading a').get_attribute('href') == '/seasons'
    assert '网络赛' not in page.locator('.season-overview thead').inner_text()
    assert not page.locator('.season-overview td a').count()
    season = page.locator('.home-details tbody th a').first
    target = season.get_attribute('href')
    assert target.startswith('/seasons?year=')
    season.press('Enter')
    page.wait_for_url(root + target)
    assert page.locator('#season-title').inner_text().startswith(target.split('=')[-1])
    assert not page.locator('.season-header select').count()
    page.locator('#menuDefault a.header').click()
    page.wait_for_url(root + '/')
    assets = Path(__file__).resolve().parents[1] / 'extension/public'
    for name in ['favicon.ico', 'images/xmu-icon.svg']:
        url = page.locator(f'head link[rel$="icon"][href*="/{name}"]').evaluate('link => link.href')
        response = page.request.get(url)
        assert response.ok and response.body() == (assets / name).read_bytes(), name
    assert not page.locator('script[src*="/katex/"]').count()

    brand_link = page.locator('#menuDefault a.header')
    brand_left = brand_link.bounding_box()['x']
    page.locator('#menuDefault a[href="/guide"]').press('Enter')
    page.wait_for_url(root + '/guide')
    check_tab()
    check_guide(page)
    page.set_viewport_size({'width': 390, 'height': 844})
    assert abs(brand_link.bounding_box()['x'] - brand_left) < 1
    page.locator('#menuDefault a[href="/seasons"]').click()
    page.wait_for_url(root + '/seasons')
    assert abs(brand_link.bounding_box()['x'] - brand_left) < 1
    if page.evaluate("CSS.supports('view-transition-name: xmu-menu')"):
        menu = page.locator('#menuDefault')
        for preference in ['reduce', 'no-preference']:
            page.emulate_media(reduced_motion=preference)
            assert menu.evaluate('el => getComputedStyle(el).viewTransitionName') == 'none'
        page.emulate_media(reduced_motion='null')
    assert page.title() == '赛季成绩'
    assert not page.locator(restricted).count()
    assert page.locator('#menuDefault a[aria-current="page"]').inner_text().strip() == '赛季成绩'
    assert page.locator('#season-title').evaluate("h => h.offsetWidth <= 1 && getComputedStyle(h).position === 'absolute'")
    summary = page.get_by_role('table', name='赛季成绩', exact=True)
    assert summary.locator('thead th').all_inner_texts() == [
        '赛季', 'ICPC / CCPC', '天梯赛个人奖', '赛站', '金牌', '银牌', '铜牌', '国一', '国二', '国三']
    assert not page.locator('main select, .season-scroll').count()
    assert summary.locator('tbody tr').all_inner_texts()[:3] == recent
    assert not summary.locator('td a').count()
    links = summary.get_by_role('link')
    years = links.evaluate_all("items => items.map(a => Number(new URL(a.href).searchParams.get('year')))")
    assert years == sorted(set(years), reverse=True) and years[-1] == 2019
    assert links.all_inner_texts() == [f'{y}–{str(y + 1)[-2:]}' for y in years]
    for width in [320, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 844})
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
    for index, year in enumerate(years):
        if index:
            page.locator('.season-back').press('Enter')
            page.wait_for_url(root + '/seasons')
        row = summary.locator('tbody tr').nth(index)
        counts = row.locator('td').all_inner_texts()
        row.locator('th a').press('Enter')
        page.wait_for_url(root + '/seasons?year=' + str(year))
        if index == 0:
            page.go_back()
            assert summary.is_visible()
            page.go_forward()
        assert not page.locator('main select').count()
        assert page.title() == page.locator('#season-title').inner_text() == f'{year}–{str(year + 1)[-2:]} 赛季成绩'
        results = page.locator('table[aria-labelledby="season-title"]')
        assert page.locator('.season-scroll table').count() == 1
        online = results.locator('tbody[id*="preliminary"]')
        assert counts[0] == str(results.locator('tbody').count())
        assert counts[1:4] == [str(page.locator(f'td[data-award="{medal}"]').count())
                              for medal in ['金牌', '银牌', '铜牌']]
        dates = results.locator('tbody time').all_inner_texts()
        assert dates == sorted(dates)
        assert all('网络赛' in site for site in online.locator('.season-site').all_inner_texts())
        assert online.evaluate_all('''groups => groups.every(group =>
            [...group.querySelectorAll('[data-award]')].every(cell => cell.innerText.trim() === '—') &&
            group.querySelector('tr').cells[6].innerText.trim() === '—')''')
        ladder = page.get_by_role('table', name='天梯赛个人奖', exact=True)
        if ladder.count():
            assert ladder.locator('thead th').all_inner_texts() == ['赛站', '个人奖', '人数', '获奖选手']
            assert ladder.locator('tbody .season-site span').inner_text() == '天梯赛'
            assert ladder.locator('tbody .season-site').get_attribute('rowspan') == '3'
            assert ladder.locator('tbody th[scope="row"]').all_inner_texts() == ['国一', '国二', '国三']
            assert ladder.locator('tbody th svg use').count() == 3
            assert not ladder.locator('th a, td:first-of-type a').count()
            assert ladder.locator('tbody td:first-of-type').all_inner_texts() == counts[4:]
            assert counts[4:] == [str(page.locator(f'#gplt-{tier} a').count()) for tier in range(1, 4)]
        else:
            assert counts[4:] == ['—'] * 3
        if year == 2025:
            assert counts[4:] == ['13', '8', '6'] and counts[0] == '15'
            assert online.count() == 3 and online.locator('tr').count() == 33
            assert ladder.locator('time').inner_text() == '2026-04-18'
        if year == 2020:
            assert counts[4:] == ['0', '9', '12'] and online.count() == 2
        if year not in [years[0], 2025, 2020, 2019]:
            continue
        totals = page.locator('.season-header:has(#season-title) .season-totals')
        assert totals.locator(':scope > span b').all_inner_texts() == [
            str(results.locator('tbody').count()), str(results.locator('tbody tr').count())]
        for medal in ['金牌', '银牌', '铜牌']:
            count = page.locator(f'td[data-award="{medal}"]').count()
            badge = totals.locator(f'[data-award="{medal}"]')
            assert badge.locator('b').all_inner_texts() == ([str(count)] if count else []), (year, medal)
            assert badge.locator('svg use').count() == int(count > 0)
        assert all('·' not in text for text in page.locator('.season-header').all_inner_texts())
        columns = ['赛站', '参赛队伍', '奖牌', '成绩', '队排', '校排', '奖牌线']
        if results.locator('.season-members').count():
            columns.append('队员')
        assert results.locator('thead th').all_inner_texts() == columns
        assert not page.locator('.xmu-seasons .season-note, .season-site a, .xmu-seasons a[href*="rl.algoux.cn"]').count()
        assert not results.locator('td:not(.season-members) a').count()
        assert page.locator('tbody .season-site span').count() == page.locator('.xmu-seasons tbody').count()
        assert page.locator('.season-members a').evaluate_all('''links => links.every(a =>
            a.origin === location.origin && ((a.pathname === '/seasons' && new URL(a.href).searchParams.get('member') === a.textContent)
                || a.pathname.startsWith('/team/')))''')
        assert page.locator('td[data-award]').evaluate_all("""cells => cells.every(td => {
            const name = td.dataset.award;
            if (!name) return td.innerText.trim() === '—';
            const badge = td.querySelector('.season-badge');
            const icon = badge?.querySelector('svg[aria-hidden="true"]');
            const style = getComputedStyle(badge);
            return badge.innerText.trim() === name && badge.scrollWidth <= badge.clientWidth + 1 &&
                style.backgroundImage === 'none' && style.backgroundColor === 'rgba(0, 0, 0, 0)' &&
                style.boxShadow === 'none' && style.borderWidth === '0px' &&
                (name === '未获奖' ? !icon : icon?.getBBox().width > 0);
        })"""), year
        starred = page.locator('tbody tr:has(td[data-award="打星"])')
        projected = starred.evaluate_all("""rows => rows.map(row =>
            [...row.querySelectorAll('.season-projected')].map(cell => cell.innerText))""")
        if year == 2020:
            assert projected == [['*63', '*43'], ['*47', '*34'], ['*45', '*32']]
            assert starred.evaluate_all("""rows => rows.map(row => {
                const cell = row.nextElementSibling.querySelector('td[data-award] + td + td + td');
                return [cell.innerText, cell.rowSpan];
            })""") == [['102', 1], ['85', 2], ['86', 1]]
        if year == 2026:
            assert projected == [['*41', '*33']]
        if year == 2019:
            final = page.locator('tbody#icpc2019ecfinal')
            assert final.locator('td[data-award]').inner_text() == '铜牌'
            assert final.get_by_text('36/108/216', exact=True).count() == 1
            assert all(len(names.split('、')) == 3 for names in page.locator('.season-members').all_inner_texts())
        if year == 2020:
            yinchuan = page.locator('tbody#icpc2020yinchuan')
            assert yinchuan.locator('.season-team').all_inner_texts() == ['叹为观止！', '你又会了']
            assert yinchuan.locator('td[data-award]').all_inner_texts() == ['金牌', '银牌']
            assert yinchuan.get_by_text('50/150/300', exact=True).count() == 1
            assert yinchuan.locator('.season-members').all_inner_texts() == ['—', '—']
            assert not yinchuan.locator('.season-members[title], .season-members small').count()
            final = page.locator('tbody#icpc2020ecfinal')
            assert final.locator('tr').filter(has_text='叹为观止！').locator('td[data-award]').inner_text() == '金牌'
            rosters = final.locator('.season-members').all_inner_texts()
            assert len(rosters) == 2 and all(len(set(row.split('、'))) == 3 for row in rosters)
        # 350 px 触屏与带 10 px 滚动条的 360 px 窗口有相同的可用宽度。
        for width in [320, 350, 360, 390, 460, 480, 768, 1440]:
            page.set_viewport_size({'width': width, 'height': 844})
            if ladder.count():
                assert ladder.evaluate("""table => {
                    const first = document.querySelector('.season-scroll thead .season-site');
                    const site = table.querySelector('thead .season-site');
                    return Math.abs(site.offsetWidth - first.offsetWidth) <= 1 &&
                        table.offsetWidth <= table.parentElement.clientWidth + 1 &&
                        [...table.querySelectorAll('td, th')].every(cell => cell.scrollWidth <= cell.clientWidth + 1);
                }"""), (year, width)
            assert page.locator('.season-scroll').evaluate_all("""boxes => boxes.every(box => {
                const site = box.querySelector('tbody .season-site');
                const left = site.getBoundingClientRect().left;
                box.scrollLeft = box.scrollWidth;
                const fixed = Math.abs(site.getBoundingClientRect().left - left) < 1;
                box.scrollLeft = 0;
                const rank = [...box.querySelectorAll('thead th')].find(th => th.innerText === '校排');
                const visible = box.clientWidth < 308 || rank.getBoundingClientRect().right <= box.getBoundingClientRect().right + 1;
                return fixed && visible && document.documentElement.scrollWidth <= innerWidth &&
                    [...box.querySelectorAll('tbody')].every(group =>
                        group.rows.length === group.querySelector('.season-site').rowSpan);
            })"""), (year, width)
        if year == 2020:
            page.set_viewport_size({'width': 568, 'height': 320})
            page.locator('.season-scroll').first.focus()
            # 横屏时链接的一小段可能仍在视口内，焦点中心却藏在表格边缘或菜单后。
            for key in ['Tab'] * 8 + ['Shift+Tab'] * 7:
                page.keyboard.press(key)
                page.wait_for_function("""() => {
                    const link = document.activeElement;
                    const box = link.getBoundingClientRect();
                    const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
                    return link.matches('.season-scroll a') && link.contains(hit);
                }""", timeout=2000)
            page.set_viewport_size({'width': 1440, 'height': 844})
    def check_history_links():
        rows = page.locator('.season-scroll tbody tr')
        assert rows.count() and rows.evaluate_all("""rows => rows.every(row => {
            const link = row.querySelector('.season-site a');
            return link && link.hash === '#' + row.id && link.pathname === '/seasons' &&
                link.search.startsWith('?year=') && link.querySelector('time') &&
                !row.querySelector('td:not(.season-members) a, .season-team a');
        })""")

    medal_row = page.locator('tbody#icpc2019ecfinal tr').first
    anchor = medal_row.get_attribute('id')
    name = medal_row.locator('.season-members a').first.inner_text()
    visit('/seasons?' + urlencode({'year': 2019, 'member': name}))
    assert page.locator('.season-header h1').inner_text().endswith(name)
    assert all(name in row.split('、') for row in page.locator('.season-members').all_inner_texts())
    check_history_links()
    assert page.locator(f'tr[id="{anchor}"] td[data-award]').inner_text() == '铜牌'
    page.locator(f'.season-site a[href="/seasons?year=2019#{anchor}"]').press('Enter')
    page.wait_for_url(root + '/seasons?year=2019#' + anchor)
    assert page.locator('tr:target').get_attribute('id') == anchor
    visit('/seasons?year=2025')
    winner = page.locator('#gplt-1 a').first
    anchor, name = winner.get_attribute('id'), winner.inner_text()
    visit('/seasons?' + urlencode({'year': 2025, 'member': name}))
    assert page.locator('.xmu-seasons table').count() == 1 and not page.locator('#gplt').count()
    assert page.locator('tbody[id*="preliminary"]').count()
    check_history_links()
    dates = page.locator('.season-scroll tbody time').all_inner_texts()
    assert dates == sorted(dates, reverse=True)
    award = page.locator(f'tr[id="{anchor}"] td[data-award]')
    assert award.inner_text() == '国一'
    assert award.locator('svg use').count() == 1
    page.locator(f'.season-site a[href="/seasons?year=2025#{anchor}"]').press('Enter')
    page.wait_for_url(root + '/seasons?year=2025#' + anchor)
    assert page.locator('.season-ladder a:target').inner_text() == name
    assert page.request.get(root + '/seasons?member=invalid-member').status == 404
    for year in [2018, 1900]:
        assert page.request.get(root + '/seasons?year=' + str(year)).status == 404
    visit('/login?contests=1')
    assert page.title() == '登录'
    login = page.locator('button#login')
    login.press('Shift+Tab')
    page.keyboard.press('Tab')
    # Radix Indigo 9 用于主按钮，Blue 11 用于键盘焦点。两者都应覆盖上游默认样式。
    assert login.evaluate("""button => {
        const style = getComputedStyle(button);
        return button.matches(':focus-visible') && style.outlineWidth === '2px'
            && style.outlineColor === 'rgb(13, 116, 206)' && style.backgroundColor === 'rgb(62, 99, 221)'
            && style.color === 'rgb(255, 255, 255)' && style.boxShadow === 'none';
    }""")
    if page.evaluate("'onpagereveal' in window && matchMedia('(prefers-reduced-motion: no-preference)').matches"):
        page.add_init_script("""addEventListener('pagereveal', ({viewTransition}) => {
            window.authTransition = viewTransition?.ready.then(() => true, () => false);
        }, {once: true})""")

        def switch_form(selector):
            link = page.locator(selector)
            target = link.get_attribute('href')
            link.press('Enter')
            page.wait_for_url(root + target)
            panel = page.locator('main.xmu-compact .ui.segment').last
            panel.wait_for()
            assert not page.evaluate('window.authTransition'), target
            assert panel.evaluate("el => getComputedStyle(el).viewTransitionName === 'none'"), target

        register = '#menuDefault a[href^="/register"]'
        if page.locator(register).count():
            switch_form(register)
            if page.locator('main nav a[href="/register/team"]').count():
                switch_form('main nav a[href="/register/team"]')
            switch_form('#menuDefault a[href^="/login"]')
        switch_form('main a[href="/forgot-password"]')
        page.emulate_media(reduced_motion='reduce')
        switch_form('main a[href="/login"]')
        page.emulate_media(reduced_motion='null')
    assert not page.locator(restricted).count()
    for path in ['/team/teams', '/contests', '/practice/1', '/practice/1/problem/1', '/contest/1/problem/1',
                 '/problems', '/scoreboard', '/scoreboard.zip', '/submissions-data.json',
                 '/tracker', '/p', '/p/contest/1', '/p/manage', '/p/1', '/p/1/samples.zip', '/p/1/testdata', '/p/1/testdata/download',
                 '/submissions', '/rating', '/rating/solo', '/rating/team', '/team/profile',
                 '/team/p/build-states?ids=1', '/team/manage/contests', '/jury', '/jury/xmu-members/awards']:
        response = page.request.get(root + path, max_redirects=0)
        assert response.status == 302 and response.headers['location'].endswith('/login'), path
    for prefix in ['/api', '/api/v4']:
        for path in ['/contests', '/contests/1/scoreboard',
                     '/teams', '/contests/1/problems', '/submissions', '/judgements', '/status']:
            response = page.request.get(root + prefix + path, max_redirects=0)
            assert response.status == 401, (prefix, path, response.status)

    if not username:
        return

    target = '/submissions?problem_id=1'
    visit(target)
    assert page.url == root + '/login'
    page.fill('#username', username)
    page.fill('#inputPassword', password)
    page.click('button#login')
    page.wait_for_url(root + target)
    assert page.title() == '评测'
    contests = page.request.get(root + '/api/contests')
    assert contests.ok and 'no-store' in contests.headers['cache-control']
    visit('/')
    assert page.locator(restricted).count() == 4
    assert page.locator(shortcuts).count() == 2
    assert page.locator('.home-contact a.xmu-feedback-entry[data-feedback-count]').is_visible()
    assert not page.locator('#menuDefault .xmu-feedback-entry').count()
    # 在异步 toggle 派发前移出焦点或点到菜单外，账号菜单也应及时关闭。
    account = page.locator('#menuDefault .xmu-account details')
    assert account.evaluate("""menu => {
        const trigger = menu.querySelector('summary');
        const guide = document.querySelector('#menuDefault a[href="/guide"]');
        trigger.focus();
        trigger.click();
        if (!menu.open) return false;
        guide.focus();
        if (menu.open || document.activeElement !== guide) return false;
        trigger.click();
        if (!menu.open) return false;
        document.querySelector('main').click();
        return !menu.open;
    }""")
    account.locator('summary').press('ArrowDown')
    assert account.locator('.menu a:focus').count() == 1
    page.keyboard.press('Escape')
    assert account.evaluate("menu => !menu.open && menu.querySelector('summary') === document.activeElement")
    # 有未读回复时，反馈入口与联系方式并排或独占一行，不在行首留下分隔线。
    viewport = page.viewport_size
    for width in (320, 480, 768, 1280):
        page.set_viewport_size({'width': width, 'height': 844})
        assert page.locator('.home-contact').evaluate("""el => {
            const link = el.querySelector('.xmu-feedback-entry');
            const badge = link.querySelector('span');
            badge.hidden = false;
            badge.textContent = '123';
            const box = el.getBoundingClientRect(), rect = link.getBoundingClientRect();
            const last = el.querySelector('button:last-of-type').getBoundingClientRect();
            return rect.right <= box.right + 1 && (rect.top < last.bottom
                ? rect.left > last.right
                : rect.left === box.left && getComputedStyle(link, '::before').content === 'none');
        }"""), width
    page.set_viewport_size(viewport)
    page.locator('.home-details a[href="/contests"]').click()
    page.wait_for_url(root + '/contests')
    check_tab()
    assert page.title() == '比赛'
    assert not page.locator('script[src*="/katex/"]').count()
    assert not page.locator('[data-xmu-contest-row] a').filter(has_text='榜单').count()
    assert not page.locator('main .xmu-virtual-open, main a[href^="/practice/"], main a[href^="/team/virtual/"]').count()
    assert not page.locator('[data-xmu-contest-row]').filter(has_text='已结束').count()
    if not page.locator('[data-xmu-contest-row]').count():
        page.get_by_role('link', name='查看历届比赛').click()
    else:
        page.locator('#menuDefault a[href="/p"]').click()
    page.wait_for_url(root + '/p')
    archive = page.locator('.xmu-archive-actions a[href^="/practice/"][href$="/board"]').first
    if archive.count():
        board_path = archive.get_attribute('href')
        contest_path = board_path.removesuffix('/board')
        archive.click()
        page.wait_for_url(root + board_path)
        assert page.title() == '榜单'
        page.set_viewport_size({'width': 1440, 'height': 844})
        back = page.get_by_role('link', name='Back', exact=True)
        assert back.get_attribute('href') == '/p'
        errors = []
        page.on('pageerror', errors.append)
        back.click()
        page.wait_for_url(root + '/p')
        archive.wait_for()
        page.remove_listener('pageerror', errors.append)
        assert not errors, errors
        assert page.goto(root + contest_path).ok
        check_tab()
        assert page.title() == '题单'
        menu = page.locator('#menuDefault').text_content()
        assert '全部比赛' not in menu and 'Scoreboard' in menu
        # 赛内顶栏在平板和手机横屏收起，展开后仍可滚到末项，关闭时焦点回到按钮。
        check_contest_ui(page)
        navbar = page.locator('.xmu-dj-header nav')
        toggle = navbar.locator('.navbar-toggler')
        for width, height in [(768, 768), (568, 260), (320, 640)]:
            page.set_viewport_size({'width': width, 'height': height})
            assert toggle.is_visible()
            assert navbar.evaluate('n => n.offsetHeight <= 63 && n.scrollWidth <= innerWidth + 1'), width
            toggle.press('Enter')
            page.locator('#menuDefault.collapse.show').wait_for()
            last = navbar.locator('#menuDefault a[href]:visible').last
            last.focus()
            assert last.evaluate('e => e.getBoundingClientRect().bottom <= innerHeight + 1'), width
            page.keyboard.press('Escape')
            page.locator('#menuDefault').wait_for(state='hidden')
            assert toggle.evaluate("e => e === document.activeElement && e.getAttribute('aria-expanded') === 'false'")
        page.set_viewport_size({'width': 1440, 'height': 844})
        page.locator('.problem-list a:has-text("statement")').first.click()
        back = page.get_by_role('link', name='返回比赛', exact=True)
        back.wait_for()
        check_tab()
        assert page.title() == page.locator('header h1').inner_text().strip()
        assert back.get_attribute('href') == contest_path
        # MathML 舍入时可能多出 1 像素，短公式不应出现纵向滚动条，长公式仍可横向滚动。
        assert page.evaluate("""() => {
            const box = document.createElement('p');
            box.innerHTML = '<math display="block"><mn>18</mn></math>';
            document.body.append(box);
            const math = box.firstChild;
            const short = getComputedStyle(math).overflowY === 'hidden'
                && math.clientWidth === Math.round(math.getBoundingClientRect().width);
            math.innerHTML = '<mrow>' + '<mn>1234</mn><mo>+</mo>'.repeat(50) + '<mn>1</mn></mrow>';
            math.scrollLeft = 40;
            const long = math.scrollLeft > 0 && document.documentElement.scrollWidth <= innerWidth;
            box.remove();
            return short && long;
        }""")
        back.click()
        page.wait_for_url(root + contest_path, wait_until='load')
        assert page.locator('.problem-list').is_visible()

        board_path = page.locator('#menuDefault a:has-text("Scoreboard")').get_attribute('href')
        assert page.goto(root + contest_path + '/records').ok
        assert page.title() == '提交记录'
        check_contest_ui(page)
        assert page.goto(root + board_path).ok
        assert page.title() == '榜单'
        check_contest_ui(page)
        profile = page.locator('table a[href^="/team/"]').first
        if profile.count():
            visit(profile.get_attribute('href'))
            for width in [1440, 390]:
                page.set_viewport_size({'width': width, 'height': 844})
                assert page.evaluate("""() => {
                    const menu = document.querySelector('#menuDefault').getBoundingClientRect();
                    const heading = document.querySelector('main h1').getBoundingClientRect();
                    return menu.top === 0 && menu.width >= document.documentElement.clientWidth
                        && menu.bottom < heading.top && document.documentElement.scrollWidth <= innerWidth;
                }"""), width
    visit('/contests')
    if page.locator('#select_category').count():
        check_contest_filters(page, root)

    for group, label in [('solo', '个人榜'), ('team', '团队榜')]:
        visit('/rating/' + group)
        assert page.title() == '积分榜'
        assert not page.locator('#server-time, [data-xmu-clock]').count()
        assert page.locator('.xmu-rating-nav a[aria-current="page"]').inner_text().strip() == label
        picker = page.get_by_role('combobox', name='赛季', exact=True)
        if page.locator('.xmu-rating-year').count():
            assert not picker.count()
            picker = page.locator('.xmu-rating-year')
            assert picker.inner_text().endswith(' 赛季')
        else:
            assert picker.is_visible() and picker.is_enabled()
            assert picker.locator('option').count() > 1
            assert picker.locator('option:checked').text_content().strip() == f'{picker.input_value()} 赛季'
            current = picker.input_value()
            other = picker.locator('option:not(:checked)').first.get_attribute('value')
            picker.select_option(other)
            page.wait_for_url(f'**/rating/*?year={other}*')
            assert picker.input_value() == other
            page.go_back()
            assert picker.input_value() == current
            page.go_forward()
            assert picker.input_value() == other
            page.go_back()
            assert picker.input_value() == current
        rules = page.locator('.xmu-rules > summary')
        assert page.locator('.xmu-rules > .segment').is_hidden()
        rules.press('Enter')
        assert page.locator('.xmu-rules[open] .xmu-formulas').is_visible()
        for width in [320, 360, 380, 390, 420, 768, 1440]:
            page.set_viewport_size({'width': width, 'height': 844})
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), width
            assert page.locator('.xmu-rating-nav').evaluate('el => el.scrollWidth <= el.clientWidth + 1'), width
            assert picker.evaluate('''select => {
                const year = select.getBoundingClientRect();
                const rules = document.querySelector('.xmu-rules summary').getBoundingClientRect();
                const tabs = document.querySelector('.xmu-rating-nav nav').getBoundingClientRect();
                return Math.abs(tabs.top - year.top) < 1 && Math.abs(year.top - rules.top) < 1 &&
                    tabs.right <= year.left && year.right <= rules.left;
            }'''), width
            # 单场积分榜的长赛名不能把积分列推到屏外。
            assert page.locator('.xmu-ranking caption').evaluate_all('''captions => captions.every(caption => {
                const title = caption.querySelector('a');
                const box = caption.closest('.table-responsive');
                const original = title.textContent;
                title.textContent = 'ExampleContest2026'.repeat(4);
                const fits = box.scrollWidth <= box.clientWidth + 1;
                title.textContent = original;
                return fits;
            })'''), width
        rules.press('Space')
        assert not page.locator('.xmu-rules[open]').count()
        toggle = page.locator('.xmu-rating-row button[aria-controls]').first
        if toggle.count():
            detail_id = '#' + toggle.get_attribute('aria-controls')
            details = page.locator(detail_id)
            toggle.click()
            page.locator(detail_id + '.collapse.show').wait_for()
            assert 1 <= details.locator('.xmu-stage-detail tbody tr').count() <= 8
            for width in [320, 1440]:
                page.set_viewport_size({'width': width, 'height': 844})
                assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), width
                assert details.locator('tbody tr:first-child td:nth-child(7)').is_visible()
                assert toggle.evaluate("""button => {
                    const avatar = button.closest('td').querySelector('.xmu-team-image');
                    const span = button.querySelector('span');
                    const name = span.textContent;
                    span.textContent = 'User'.repeat(12);
                    const fits = avatar.offsetWidth >= 20 && button.scrollWidth <= button.clientWidth + 1;
                    span.textContent = name;
                    return fits;
                }"""), width
            toggle.click()
            details.wait_for(state='hidden')
        elif page.locator('.xmu-rating-row').count():
            # 无有效积分赛时，个人榜仍列出选手，未计分的行可以直接打开资料。
            assert page.locator('.xmu-rating-row').evaluate_all("""rows => rows.every(row =>
                row.cells[2].textContent.trim() === '—' && row.cells[1].querySelector('a[data-ajax-modal]'))""")
        else:
            assert page.get_by_text('本赛季暂无符合计分条件的').is_visible()
            assert page.locator('.xmu-rating .placeholder').evaluate("e => getComputedStyle(e).opacity === '1'")

    account.locator('summary').press('ArrowDown')
    account.get_by_role('link', name='补题情况').press('Enter')
    page.wait_for_url(root + '/tracker')
    assert page.title() == '补题情况'
    assert page.locator('html').get_attribute('lang') == 'zh-CN'
    check_ui(page)
    assert account.locator('a[aria-current=page]').get_attribute('href') == '/tracker'
    assert not page.locator('#menuDefault > .ui.container > a[href="/tracker"]').count()
    matrix = page.locator('.tracker-grid')
    assert matrix.count() > 0, '隔离实例需有本组已解冻的归档赛'
    assert matrix.evaluate_all("""grids => grids.every(grid => {
        const cells = [...grid.querySelectorAll('a[data-status]')];
        const done = cells.filter(a => ['official','practice','virtual'].includes(a.dataset.status)).length;
        return cells.length && cells.every(a => a.title && a.title === a.getAttribute('aria-label')) &&
            grid.closest('tr').querySelector('.tracker-count').innerText === done + ' / ' + cells.length;
    })""")
    for width in [320, 390, 768, 1024, 1440]:
        page.set_viewport_size({'width': width, 'height': 844})
        assert matrix.first.evaluate("""grid => {
            const link = grid.closest('tr').querySelector('th a');
            const saved = link.textContent;
            link.textContent = 'LongContestName'.repeat(12);
            const fits = document.documentElement.scrollWidth <= innerWidth &&
                [...grid.children].every(a => a.offsetWidth >= 40 && a.scrollWidth <= a.clientWidth + 1);
            link.textContent = saved;
            return fits;
        }"""), width
    cell = matrix.locator('a[href^="/practice/"][href*="/problem/"]').first
    href = cell.get_attribute('href')
    problem_id = href.split('/')[-1]
    title = cell.get_attribute('title').split('. ', 1)[1].rsplit('，', 1)[0]
    cell.press('Enter')
    page.wait_for_url(root + href)
    check_contest_ui(page)
    assert page.locator('main a.btn-success').get_attribute('href') == '/team' + href.replace('/problem/', '/submit/')
    assert page.locator('main .card-header').get_by_text(title, exact=True).is_visible()
    page.go_back()
    page.wait_for_url(root + '/tracker')
    page.locator('#menuDefault a[href="/p"]').click()
    page.wait_for_url(root + '/p')
    check_contest_library(page, root, href, title)
    check_authored_problems(page, root)
    check_archive_submissions(page, root, visit, problem_id, title)

    page.goto(root + page.locator('#menuDefault a[href^="/logout"]').get_attribute('href'))
    assert page.url == root + '/' and not page.locator(restricted).count()
    page.go_back()
    page.wait_for_url(root + '/login')
    assert not page.locator(restricted).count()


def check_contest_filters(page, root):
    page.set_viewport_size({'width': 1240, 'height': 844})
    divisions = {'xmu-solo': '个人赛', 'xmu-team': '团队赛'}
    category = page.locator('#select_category > summary')
    category.press('ArrowUp')
    assert page.locator('[data-xmu-filter="xmu-team"]:focus').count()
    page.keyboard.press('Enter')
    assert page.locator('[data-xmu-filter="xmu-team"][aria-pressed="true"]').count()
    assert category.evaluate('e => !e.parentElement.open && e === document.activeElement')
    category.press('ArrowDown')
    page.keyboard.press('Escape')
    assert category.evaluate('e => !e.parentElement.open && e === document.activeElement')
    for group, label in divisions.items():
        page.locator('#select_category').click()
        page.locator(f'[data-xmu-filter="{group}"]').click()
        assert page.locator('[data-xmu-filter-label]').inner_text().strip() == label
        assert not page.locator(f'[data-xmu-contest-row]:not([data-xmu-division="{group}"]):visible').count()
        rows = page.locator(f'[data-xmu-division="{group}"]')
        assert rows.locator('td:first-child:visible').all_inner_texts() == [label] * rows.count()
        actions = rows.locator('.xmu-contest-action-cell :is(button, a, summary):visible')
        assert page.locator('th.xmu-contest-action-col').is_visible() == bool(actions.count()), group
        if actions.count():
            assert actions.evaluate_all("""buttons => {
                const cell = buttons[0].closest('td');
                const style = getComputedStyle(cell);
                const width = cell.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
                return Math.abs(width - Math.max(...buttons.map(b => b.offsetWidth))) <= 1;
            }"""), group
        if not rows.count():
            assert page.locator('.xmu-contest-table').is_hidden()
            page.locator('[data-xmu-empty] button').press('Enter')
            assert category.evaluate('el => el === document.activeElement')
            assert page.locator('.xmu-contest-table').is_visible()
            category.click()
            page.locator(f'[data-xmu-filter="{group}"]').click()

    page.goto(root + '/p')
    page.go_back()
    page.locator('[data-xmu-filter="xmu-team"][aria-pressed="true"]').wait_for(state='attached')


def check_contest_library(page, root, href, title):
    assert page.title() == '题库'
    assert page.request.get(root + '/practice').url == root + '/p'
    check_ui(page)
    assert page.get_by_role('link', name='历届比赛').get_attribute('aria-current') == 'page'
    assert not page.locator('[data-xmu-prob-row], main a[href*="/problem/"]').count()
    cid = href.split('/')[2]
    match = page.locator(f'main a[href="/p/contest/{cid}"]')
    count = int(match.locator('xpath=ancestor::tr/td[3]').inner_text())
    assert count > 0
    for width in [320, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 844})
        assert match.evaluate("""link => {
            const name = link.firstChild, saved = name.textContent;
            name.textContent = 'LongContestName'.repeat(12);
            const fits = document.documentElement.scrollWidth <= innerWidth && link.scrollWidth <= link.clientWidth + 1;
            name.textContent = saved;
            return fits;
        }"""), width
    match.press('Enter')
    page.wait_for_url(root + '/p/contest/' + cid)
    check_ui(page)
    assert page.locator('#menuDefault a[href="/p"][aria-current=page]').count() == 1
    table = page.get_by_role('table', name='本场题目')
    assert table.locator('tbody tr').count() == count
    assert table.locator('thead th').all_inner_texts() == ['题号', '题目名称']
    assert not table.locator('tbody tr td:nth-child(3)').count()
    assert page.get_by_role('link', name='榜单', exact=True).get_attribute('href') == f'/practice/{cid}/board'
    link = page.locator(f'main a[href="{href}"]')
    assert link.inner_text() == title
    page.set_viewport_size({'width': 320, 'height': 844})
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
    link.click()
    page.wait_for_url(root + href)
    check_contest_ui(page)
    page.go_back()
    page.get_by_role('link', name='返回题库').click()
    page.wait_for_url(root + '/p')
    page.get_by_role('link', name='我的题目').press('Enter')
    page.wait_for_url(root + '/p/manage')


def check_authored_problems(page, root):
    assert page.title() == '我的题目'
    assert page.get_by_role('link', name='我的题目').get_attribute('aria-current') == 'page'
    rows = page.locator('[data-xmu-prob-row]')
    page_size = int(page.locator('.xmu-problemset-page').get_attribute('data-page-size'))
    first_count = rows.count()
    assert not page.locator('[data-xmu-prob-filter], [data-xmu-mine="0"]').count()
    if not first_count:
        assert page.get_by_role('link', name='新建题目').is_visible()
        assert page.get_by_role('link', name='导入题面和数据').is_visible()
        return
    assert first_count <= page_size
    headers = ['编号', '题目名称', '验题']
    assert page.locator('.xmu-problemset-page th').all_inner_texts() == headers
    assert rows.first.locator('td').count() == len(headers)
    assert rows.locator('[data-build-check]').count() == first_count
    first = rows.first.locator('a').first
    problem_id = first.get_attribute('href').split('/')[-1]
    title = first.evaluate('a => a.firstChild.textContent.trim()')
    search = page.locator('[data-xmu-prob-search]')
    assert search.get_attribute('placeholder') == '题号或题目名称'

    def wait_problems(query='', number=1):
        page.wait_for_function("""([query, number]) => {
            const list = document.querySelector('[data-xmu-prob-results]');
            return list && !list.hasAttribute('aria-busy') && Number(list.dataset.page) === number &&
                document.querySelector('[data-xmu-prob-search]')?.value === query;
        }""", arg=[query, number])
        assert rows.count() == page.locator('[data-xmu-prob-row]:visible').count() <= page_size

    def filter_problems(query):
        search.fill(query)
        wait_problems(query)

    # 服务端直接命中精确题号。浏览器首屏和实时筛选均不能携带其余题目的隐藏行。
    exact = '# 00' + problem_id
    response = page.request.get(root + '/p/manage?' + urlencode({'q': exact, 'page': 999999}))
    assert response.ok and response.text().count('data-xmu-prob-row="') == 1
    assert f'data-xmu-prob-row="{problem_id}"' in response.text()
    page.keyboard.press('/')
    assert search.evaluate('el => el === document.activeElement')
    with page.expect_request('**/p/manage?q=XMU-NO-MATCH-3a07'):
        search.fill('XMU-NO-MATCH-3a07')
    filter_problems(exact)
    assert rows.count() == 1 and rows.first.get_attribute('data-xmu-prob-row') == problem_id
    search.press('Escape')
    wait_problems()
    assert rows.count() == first_count and not search.evaluate('el => el === document.activeElement')

    pager = page.locator('[data-xmu-prob-pager]')
    if pager.is_visible():
        assert first_count == page_size
        for width in [320, 768, 1440]:
            page.set_viewport_size({'width': width, 'height': 640})
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
            pager.locator('[rel=next]').press('Enter')
            wait_problems(number=2)
            second_id = rows.first.get_attribute('data-xmu-prob-row')
            assert int(second_id) > int(problem_id) and 'page=2' in page.url
            assert pager.locator('[aria-current=page]').inner_text() == '2'
            assert pager.evaluate('''nav => {
                const focused = document.activeElement, rect = focused.getBoundingClientRect();
                return nav.contains(focused) && rect.bottom <= innerHeight + 1 &&
                    rect.top >= document.querySelector('#menuDefault').getBoundingClientRect().bottom - 1;
            }'''), width
            page.go_back()
            wait_problems()
            assert rows.first.get_attribute('data-xmu-prob-row') == problem_id
            page.go_forward()
            wait_problems(number=2)
            assert rows.first.get_attribute('data-xmu-prob-row') == second_id
            pager.locator('[rel=prev]').click()
            wait_problems()
            assert page.url == root + '/p/manage'
            assert rows.first.evaluate('''row => row.getBoundingClientRect().top >=
                document.querySelector('#menuDefault').getBoundingClientRect().bottom - 1'''), width

    for width in [320, 360, 390, 430, 767, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 844})
        assert page.evaluate("""() => [...document.querySelectorAll('#menuDefault .ui.container > a')].every(a => {
            const r = a.getBoundingClientRect();
            return r.left >= 0 && r.right <= document.documentElement.clientWidth && r.height > 0;
        })"""), width
        assert first.evaluate('a => a.offsetHeight >= 42 && a.offsetWidth >= a.parentElement.clientWidth - 24'), width
        assert page.locator('.xmu-problem-tools').evaluate("""bar => {
            const controls = [...bar.querySelectorAll('input[type=search], summary, .form-switch')];
            return bar.scrollWidth <= bar.clientWidth + 1 && controls.every(el =>
                Math.abs(el.offsetHeight - controls[0].offsetHeight) <= 1);
        }"""), width
        # 以浏览器自身的半像素舍入为准，低密度屏幕可能显示为 1 个 CSS 像素。
        assert rows.first.evaluate("""row => {
            const probe = document.createElement('div');
            probe.style.borderBottom = '0.5px solid';
            document.body.append(probe);
            const line = getComputedStyle(probe).borderBottomWidth;
            probe.remove();
            return getComputedStyle(row).borderBottomWidth === line &&
                getComputedStyle(row.cells[0]).borderBottomWidth === line &&
                (!row.nextElementSibling || getComputedStyle(row.nextElementSibling.cells[0]).borderTopWidth === '0px');
        }"""), width
        filter_problems('XMU-NO-MATCH-3a07')
        assert not page.locator('[data-xmu-prob-row]:visible').count(), width
        assert page.locator('.xmu-problemset-page table').is_hidden()
        clear = page.locator('[data-xmu-clear-problems]')
        assert clear.evaluate("""el => {
            const panel = el.parentElement.getBoundingClientRect(), button = el.getBoundingClientRect();
            return Math.abs((panel.left + panel.right - button.left - button.right) / 2) < 2;
        }"""), width
        clear.press('Enter')
        wait_problems()
        assert not search.input_value() and search.evaluate('e => e === document.activeElement')
        assert first.is_visible(), width
        filter_problems('#' + problem_id)
        assert rows.count() == 1 and rows.first.get_attribute('data-xmu-prob-row') == problem_id
        filter_problems(title)
        assert first.is_visible() and rows.first.get_attribute('data-xmu-prob-row') == problem_id, width
        filter_problems('')

    # 在矮屏从题库操作栏返回搜索框，焦点不能落在固定导航下面。
    for width in [320, 790]:
        page.set_viewport_size({'width': width, 'height': 400})
        search.focus()
        page.keyboard.press('Tab')
        search.evaluate("el => el.scrollIntoView({block:'start', behavior:'instant'})")
        page.keyboard.press('Shift+Tab')
        page.evaluate('() => new Promise(requestAnimationFrame)')
        assert search.evaluate('''el => {
            const rect = el.getBoundingClientRect();
            return document.activeElement === el && rect.bottom <= innerHeight
                && rect.top >= document.querySelector('#menuDefault').getBoundingClientRect().bottom;
        }''')

    # 浏览器后退会恢复搜索词，但不会触发 input 事件。
    for width, query in [(390, '#' + problem_id), (1440, title)]:
        page.set_viewport_size({'width': width, 'height': 844})
        filter_problems(query)
        matches = page.locator('[data-xmu-prob-row]:visible')
        before = matches.all_inner_texts()
        first.click()
        page.wait_for_url(root + '/p/' + problem_id)
        page.go_back()
        wait_problems(query)
        assert matches.all_inner_texts() == before
        filter_problems('')


def check_archive_submissions(page, root, visit, problem_id, title):
    page.add_init_script("""document.addEventListener('DOMContentLoaded', () => {
        window.initialSamples = document.querySelectorAll('.xmu-sample-copy-btn').length;
    }, {once: true})""")
    visit('/p/' + problem_id)
    assert page.evaluate('window.initialSamples') == page.locator('.xmu-sample-copy-btn').count()
    assert page.title() == title
    assert not page.locator('.xmu-problem-heading h1').inner_text().startswith('#' + problem_id + '.')
    assert not page.locator('#submit_code').count()
    assert page.get_by_role('link', name='去原比赛补题').get_attribute('href').startswith('/practice/')
    # 已发布的命令行工具仍从题号页读取提交表单。
    cli = page.request.get(root + '/p/' + problem_id, headers={'User-Agent': 'XMUOJ-Submit/1.1.2'})
    assert cli.ok and f'action="/team/p/{problem_id}/submit"' in cli.text()
    assert not page.locator(f'a[href*="login?problem={problem_id}"]').count()
    data_path = f'/p/{problem_id}/testdata'
    page.set_viewport_size({'width': 320, 'height': 844})
    assert not page.locator('.xmu-author-tools').count()
    badge = page.locator('.xmu-problem-heading [data-build-pid]')
    assert badge.count() == 1
    assert badge.get_attribute('data-state') == ('verified' if badge.is_visible() else '')
    if badge.is_visible():
        assert badge.inner_text() == '验题通过'
    assert page.locator('.xmu-problem-actions a[href*="/submissions"]').count() == 1
    assert not page.get_by_role('link', name='测试数据', exact=True).count()
    assert page.evaluate('document.body.scrollWidth <= innerWidth')
    # 只统一单组标准样例标题，保留多组编号和原样例字节。
    for numbers in [['01'], ['01', '02']]:
        samples = page.evaluate("""numbers => {
            const root = document.createElement('div');
            root.innerHTML = '<div data-xmu-ybtoj-section-host><div data-xmu-ybtoj-split data-sample-count="' +
                numbers.length + '">' + numbers.map(n => '<table><thead><tr><th>样例输入 ' + n + '</th><th>样例输出 ' +
                n + '</th></tr></thead><tbody><tr><td><pre> x\\n</pre></td><td><pre>y </pre></td></tr></tbody></table>')
                .join('') + '</div></div>';
            window.xmuPrepareStatement(root);
            return [...root.querySelectorAll('.xmu-sample-title')].map(heading => [
                heading.querySelector('span').textContent, heading.nextElementSibling.textContent]);
        }""", numbers)
        assert samples == [[name + (' ' + n if len(numbers) > 1 else ''), text] for n in numbers
                           for name, text in [('样例输入', ' x\n'), ('样例输出', 'y ')]]
    # 在题库页按实际题面处理流程插入普通宽表，保留各列并限制横向滚动范围。
    page.locator('.xmu-problem-page > .padding').evaluate("""body => {
        const grid = document.createElement('div');
        grid.className = 'ui grid';
        grid.innerHTML = '<div class="row" data-xmu-ybtoj-section-host><div class="column">' +
            '<div class="xmu-statement-body" data-xmu-ybtoj-split><table id="wide-table"><thead><tr>' +
            '<th>ExampleColumnName</th>'.repeat(12) + '</tr></thead><tbody><tr>' +
            '<td>1</td>'.repeat(12) + '</tr></tbody></table></div></div></div>';
        body.append(grid);
        window.xmuPrepareStatement(grid);
    }""")
    for width in [320, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 844})
        assert page.locator('#wide-table').evaluate("""table => {
            const box = table.parentElement;
            box.scrollLeft = 50;
            return box.scrollLeft > 0 && document.documentElement.scrollWidth <= innerWidth &&
                [...table.rows[0].cells].every(th => th.scrollWidth <= th.clientWidth + 1);
        }"""), width
    page.set_viewport_size({'width': 320, 'height': 844})
    # 普通选手不能访问完整数据页或下载整包，单点访问另按提交与参赛状态判断。
    for path in [data_path, data_path + '/download']:
        assert page.request.get(root + path, max_redirects=0).status == 403
    results = []
    for value in [problem_id, '#' + problem_id, 'invalid-id']:
        visit('/submissions?' + urlencode({'problem_id': value}))
        assert page.title() == '评测'
        records = page.locator('tbody tr td:first-child').all_inner_texts()
        if value == 'invalid-id':
            assert not records and page.locator('[role="alert"]').count()
        else:
            results.append(records)
    assert results[0] == results[1], '带 # 的题号和数字题号查询不一致'
    filters = page.locator('.xmu-submission-filters')
    for label in ['题目名称', '语言', '状态']:
        assert filters.get_by_label(label, exact=True).count() == 1
    assert not filters.locator('[name=problem_id]').count()
    problem = filters.locator('[name=problem]')
    assert problem.get_attribute('aria-invalid') == 'true'
    assert problem.get_attribute('aria-describedby') == page.locator('[role=alert]').get_attribute('id')
    problem.fill(title)
    language = filters.locator('[name=language]')
    selected = language.select_option(index=1)
    status = filters.locator('[name=status]')
    status.select_option('output-limit')
    filters.get_by_role('button', name='查询').click()
    page.wait_for_url(lambda url: 'status=output-limit' in url)
    assert status.input_value() == 'output-limit' and language.input_value() == selected[0]
    assert problem.input_value() == title
    assert problem.get_attribute('aria-invalid') == 'false'
    for width in [320, 390, 768, 1440]:
        page.set_viewport_size({'width': width, 'height': 844})
        assert filters.evaluate("""form => {
            const actions = [...form.querySelectorAll('.xmu-submission-actions > *')];
            const controls = [...form.querySelectorAll('input:not([type=hidden]), select, button')];
            return document.documentElement.scrollWidth <= innerWidth && form.scrollWidth <= form.clientWidth + 1
                && actions.every(e => e.classList.contains('button') && e.offsetHeight === actions[0].offsetHeight)
                && actions.every(e => e.offsetTop === actions[0].offsetTop)
                && controls.every(e => e.offsetHeight === actions[0].offsetHeight)
                && (innerWidth < 768 || controls.every(e => e.offsetTop === actions[0].offsetTop))
                && [...form.querySelectorAll('select')].every(e => e.scrollWidth <= e.clientWidth + 1);
        }"""), width
    filters.get_by_role('link', name='重置').click()
    page.wait_for_url(root + '/submissions')
    assert not any(control.input_value() for control in [status, language, problem])
    mine_link = filters.get_by_role('link', name='我的提交')
    if mine_link.count():
        mine_link.press('Enter')
        page.wait_for_url(lambda url: 'mine=1' in url)
        assert not filters.get_by_role('link', name='重置').count()
        visit('/submissions?practice=1')
        assert not filters.get_by_role('link', name='重置').count()
        assert filters.get_by_role('link', name='本场补题').is_visible()
        visit('/submissions?mine=1&status=correct')
        assert filters.get_by_role('link', name='重置').is_visible()
        visit('/submissions?mine=1')
        filters.get_by_role('link', name='全部提交').press('Enter')
        page.wait_for_url(lambda url: 'mine=' not in url)
        assert mine_link.is_visible()
    pager = page.get_by_role('navigation', name='提交记录分页')
    if pager.count():
        records = page.locator('.xmu-submission-records tbody tr')
        assert 1 <= records.count() <= 10
        assert all(x.startswith('#') and x[1:].isdigit() for x in records.locator('td:first-child').all_inner_texts())
        assert pager.locator('[aria-current=page]').inner_text() == '1'
        assert not pager.locator('[rel=prev]').count()
        last = pager.locator('a.item:not(.icon)').last
        last_number = last.inner_text()
        last.click()
        page.wait_for_url(root + '/submissions?page=' + last_number)
        assert pager.locator('[aria-current=page]').inner_text() == last_number
        assert not pager.locator('[rel=next]').count()
        for width in [320, 390, 768, 992, 1440]:
            page.set_viewport_size({'width': width, 'height': 844})
            assert pager.locator('.menu').evaluate("""menu => menu.scrollWidth <= menu.clientWidth + 1
                && menu.querySelector('[aria-current=page]').offsetWidth > 0"""), width
        pager.get_by_role('link', name='1', exact=True).click()
        page.wait_for_url(root + '/submissions?page=1')
    records = page.locator('.xmu-submission-records tbody tr')
    if records.count():
        for width in [320, 390, 767, 768, 1280]:
            page.set_viewport_size({'width': width, 'height': 844})
            assert records.first.evaluate('''row => {
                const cells = Array.from(row.cells);
                cells[3].textContent = 'LongLanguageName'.repeat(3);
                const boxes = cells.map(td => td.getBoundingClientRect());
                const id = cells[0].querySelector('a');
                const result = cells[2].querySelector('a');
                const paired = [[0, 2], [1, 3], [4, 5]].every(([a, b]) =>
                    boxes[a].right <= boxes[b].left + 1 && boxes[a].top < boxes[b].bottom && boxes[b].top < boxes[a].bottom);
                return document.documentElement.scrollWidth <= innerWidth && document.body.scrollWidth <= innerWidth
                    && cells[3].scrollWidth <= cells[3].clientWidth + 1 && (innerWidth >= 768 || paired)
                    && (id ? result?.href === id.href && result.tabIndex < 0 : !result);
            }'''), width
        detail = records.locator('td:first-child a').first
        if detail.count():
            detail.press('Enter')
            page.locator('.xmu-submission-detail').wait_for()
            assert page.locator('.xmu-submission-heading h1 a[href^="/practice/"]').count() == 1
            assert page.locator('#menuDefault a[aria-current="page"]').get_attribute('href') == '/submissions'
            for width in [320, 768, 1280]:
                page.set_viewport_size({'width': width, 'height': 844})
                assert page.locator('td[data-label="编号"] b').evaluate("""id => {
                    id.textContent = '#12345678';
                    return id.getClientRects().length === 1 && document.documentElement.scrollWidth <= innerWidth;
                }"""), width

if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('url', nargs='?', default='http://127.0.0.1:3188')
    parser.add_argument('--username', help='隔离实例的测试选手账号，将提示输入密码')
    args = parser.parse_args()
    password = getpass('测试账号密码：') if args.username else None
    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        page = browser.new_page(is_mobile=True, has_touch=True, locale='zh-CN',
                                viewport={'width': 390, 'height': 844})
        page.set_default_timeout(8000)
        check(page, args.url.rstrip('/'), args.username, password)
        browser.close()
    print('访客导航、赛季成绩、受限页面和接口检查通过。')
    if args.username:
        print('登录回跳、比赛筛选、积分榜、补题情况、个人题库、数据权限、评测查询和退出检查通过。')
