// 只在官网首页工作。登录、网站验证和登出完全由用户在 QOJ 操作。
(() => {
    if (location.origin !== 'https://qoj.ac' || location.pathname !== '/' || top !== self) return;
    const root = location.origin;
    const page = crypto.randomUUID();
    function fail(status) { throw new Error(status); }
    function link(a) {
        try {
            const url = new URL(a.getAttribute('href'), root);
            return url.origin === root ? url.pathname.replace(/\/$/, '') : '';
        } catch { return ''; }
    }
    function identity(doc) {
        const links = Array.from(doc.querySelectorAll('a[href]'));
        if (links.some(a => link(a) === '/login')) fail('login');
        const logout = links.find(a => link(a) === '/logout');
        if (!logout) fail('unknown');
        // 个人主页和退出必须属于同一导航区域，不能使用榜单、题面或讨论区的链接。
        for (let el = logout.parentElement; el && el !== doc.body; el = el.parentElement) {
            if (el.querySelector('#tab-statement, table, article, main')) break;
            const profiles = new Set(Array.from(el.querySelectorAll('a[href]'), link)
                .filter(p => /^\/user\/profile\/[^/]+$/.test(p)));
            if (profiles.size === 1) return [...profiles][0];
        }
        fail('unknown');
    }
    function metadata(doc, id) {
        const heading = doc.querySelector('h1.page-header, h2.page-header');
        const title = heading?.textContent.trim();
        if (!title || !new RegExp('^#\\s*' + id + '\\s*[.．]').test(title) || title.length > 150) fail('format');
        const badges = Array.from(doc.querySelectorAll('.badge'), e => e.textContent.trim());
        const limits = badges.filter(s => /^(?:Time Limit|Memory Limit|时间限制|空间限制|内存限制)\s*[:：]/i.test(s));
        if (limits.length !== 2 || limits.some(s => s.length > 80)) fail('format');
        const header = document.createElement('div');
        header.textContent = [title, ...limits].join('\n');
        return header.outerHTML;
    }
    function statement(body) {
        const clean = document.createElement('div');
        clean.id = 'tab-statement';
        function copy(node, parent) {
            if (node.nodeType === Node.TEXT_NODE) { parent.append(node.data); return; }
            if (node.nodeType !== Node.ELEMENT_NODE || node.hidden || node.getAttribute('aria-hidden') === 'true') return;
            const tag = node.localName;
            if (['form','input','button','textarea','select','style','script','template','noscript'].includes(tag)) return;
            if (['svg','iframe','object','embed','img','table','canvas','math'].includes(tag)) fail('format');
            if (['sub','sup'].includes(tag)) {
                parent.append((tag === 'sub' ? '_{' : '^{') + node.textContent + '}');
                return;
            }
            if (['div','p','br','li','pre','h1','h2','h3','h4','h5'].includes(tag)) {
                const child = document.createElement(tag);
                parent.append(child);
                parent = child;
            }
            for (const child of node.childNodes) copy(child, parent);
        }
        for (const child of body.childNodes) copy(child, clean);
        return clean.outerHTML;
    }
    let next = 0;
    async function get(path, pdf = false) {
        if (Date.now() + 3000 < next) fail('limited');
        if (Date.now() < next) await new Promise(done => setTimeout(done, next - Date.now()));
        next = Date.now() + 2000;
        const r = await fetch(path, {mode: 'same-origin', credentials: 'same-origin', cache: 'no-store',
            redirect: pdf ? 'follow' : 'error', signal: AbortSignal.timeout(20000)});
        if ([403, 429, 503].includes(r.status) || r.headers.get('cf-mitigated') === 'challenge') {
            next = Date.now() + 900000;
            fail('limited');
        }
        if (r.status === 401) fail('login');
        if (r.status !== 200 || new URL(r.url).origin !== root) fail('denied');
        const limit = pdf ? 8388608 : 2000000;
        if (Number(r.headers.get('content-length')) > limit) fail('size');
        const data = await r.blob();
        if (!data.size || data.size > limit) fail('size');
        if (!pdf) {
            if (!data.type.startsWith('text/html')) fail('format');
            // template 内容不挂载到页面，不执行脚本或加载题面中的外部资源。
            const fragment = document.createElement('template');
            fragment.innerHTML = await data.text();
            return fragment.content;
        }
        if (await data.slice(0, 5).text() !== '%PDF-') fail('format');
        const reader = new FileReader();
        return new Promise((resolve, reject) => {
            reader.onload = () => resolve(reader.result.split(',')[1]);
            reader.onerror = () => reject(new Error('format'));
            reader.readAsDataURL(data);
        });
    }
    async function read(source, expected) {
        if (expected !== page) fail('changed');
        const match = /^(problem|contest)\/([1-9]\d{0,7})$/.exec(source);
        if (!match || location.pathname !== '/') fail('format');
        const user = identity(document);
        const doc = await get('/' + source);
        if (identity(doc) !== user) fail('changed');
        const id = match[2];
        if (match[1] === 'contest') {
            const text = Array.from(doc.querySelectorAll('.badge, .label, .alert, .card-header, .panel-heading, h1, h2, h3'),
                el => el.textContent.trim()).join(' ');
            if (!/(?:contest (?:has )?(?:ended|is over)|status\s*[:：]?\s*(?:ended|finished)|比赛已结束)/i.test(text)) fail('contest');
            const ids = new Set();
            for (const a of doc.querySelectorAll('a[href]')) {
                const m = /^\/contest\/(\d+)\/problem\/([1-9]\d{0,7})$/.exec(link(a));
                if (m && m[1] === id) ids.add('problem/' + m[2]);
            }
            if (!ids.size || ids.size > 30) fail('contest');
            return {status: 'ok', problems: [...ids]};
        }
        const prefix = metadata(doc, id);
        const body = doc.querySelector('#tab-statement');
        if (!body) fail('format');
        const frame = body.querySelector('iframe#statements-pdf');
        if (!frame) return {status: 'ok', html: prefix + statement(body)};
        const url = new URL(frame.getAttribute('src'), root);
        if (url.origin !== root || url.pathname !== '/download.php' || url.searchParams.size !== 2 ||
            url.searchParams.get('id') !== id || url.searchParams.get('type') !== 'statement') fail('format');
        const path = '/download.php?type=statement&id=' + id;
        const pdf = await get(path, true);
        return {status: 'ok', html: prefix + '<iframe id="statements-pdf" src="' + path + '"></iframe>', pdf};
    }
    let busy = false;
    let lastFailure = null;
    chrome.runtime.onMessage.addListener((msg, sender, reply) => {
        if (sender.id !== chrome.runtime.id || sender.tab || location.pathname !== '/') return;
        if (msg.type === 'status') {
            if (lastFailure) { reply({status: lastFailure}); return; }
            try { identity(document); reply({status: 'connected', page}); }
            catch (e) { reply({status: e.message}); }
            return;
        }
        if (busy) { reply({status: 'busy'}); return; }
        busy = true;
        async function verify() {
            const user = identity(document);
            if (identity(await get('/')) !== user) fail('changed');
            return {status: 'connected', page};
        }
        const request = msg.type === 'verify' ? verify() : read(msg.source, msg.page);
        request.then(result => {
            lastFailure = null;
            reply(result);
        }, e => {
            if (['login', 'changed', 'limited', 'unknown'].includes(e.message)) lastFailure = e.message;
            reply({status: e.message});
        }).finally(() => { busy = false; });
        return true;
    });
    chrome.runtime.sendMessage({type: 'home'}).catch(() => {});
})();
