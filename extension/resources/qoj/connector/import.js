(() => {
    if (location.pathname !== '/p/qoj' || !['https://xmuxcpc.cn', 'http://127.0.0.1:3188', 'http://localhost:3188'].includes(location.origin)) return;
    const panel = document.getElementById('qoj-browser');
    const form = document.getElementById('qoj-add');
    if (!panel || !form || top !== self) return;
    const choice = document.getElementById('qoj-local');
    const file = document.getElementById('qoj-file');
    const status = document.getElementById('qoj-browser-status');
    const button = form.querySelector('button[type=submit]');
    class ImportError extends Error {}
    const errors = {
        closed: '请打开 QOJ 首页并保留该标签页。',
        login: '请先在 QOJ 官网登录，然后回到 QOJ 首页。',
        unknown: '未确认 QOJ 首页登录状态，请在官网完成验证后刷新首页。',
        changed: 'QOJ 登录账号发生变化，请刷新官网首页后重试。',
        limited: 'QOJ 要求网站验证或限制了访问，请到官网确认，稍后再试。',
        busy: '当前浏览器正在读取另一份题面。',
        size: '题面超过大小限制。',
        denied: 'QOJ 未允许读取这道题。',
        format: '未能完整读取题面或样例，请核对原题。',
        contest: '无法确认比赛已结束或题单不完整，请改用公开题号。'
    };
    let running = false;
    let connectedPage = null;
    let checking = false;
    function controls() {
        const server = document.querySelector('#qoj-account .qoj-use input');
        if (server) server.disabled = choice.checked || !!file.files.length;
        choice.disabled = running || !!file.files.length;
    }
    async function check(verify = false) {
        if (running || checking) return;
        checking = true;
        if (verify) status.textContent = '正在核对 QOJ 登录状态…';
        try {
            const result = await chrome.runtime.sendMessage({type: verify ? 'verify' : 'status'});
            if (running) return;
            connectedPage = result.status === 'connected' ? result.page : null;
            status.textContent = result.status === 'connected' ? '浏览器已连接' : (errors[result.status] || errors.closed);
            panel.dataset.connected = String(result.status === 'connected');
            controls();
        } catch {
            connectedPage = null;
            status.textContent = '请刷新导入页后重新连接。';
        } finally { checking = false; }
    }
    async function post(fields) {
        const data = new FormData();
        data.set('_token', form.elements.namedItem('_token').value);
        for (const [key, value] of Object.entries(fields)) data.set(key, value);
        const r = await fetch('/p/qoj', {method: 'POST', body: data, mode: 'same-origin', redirect: 'error',
            cache: 'no-store', signal: AbortSignal.timeout(30000)});
        if (!r.headers.get('content-type')?.includes('application/json')) throw new Error('session');
        const result = await r.json();
        if (!r.ok) throw new ImportError(result.error || '未能添加任务，请刷新后重试。');
        return result;
    }
    panel.querySelector('[data-browser-install]').hidden = true;
    panel.querySelector('[data-browser-use]').hidden = false;
    panel.querySelector('[data-browser-check]').hidden = false;
    panel.querySelector('[data-browser-check]').addEventListener('click', () => check(true));
    choice.addEventListener('change', controls);
    file.addEventListener('change', () => { if (file.files.length) choice.checked = false; controls(); });
    new MutationObserver(controls).observe(document.querySelector('.xmu-qoj > .padding'), {childList: true});
    window.addEventListener('focus', () => check());
    check();
    form.addEventListener('submit', async event => {
        if (!choice.checked) return;
        event.preventDefault();
        if (!event.isTrusted || !navigator.userActivation.isActive || running || file.files.length) return;
        running = button.disabled = true;
        controls();
        let done = 0;
        let current = '';
        try {
            if (!connectedPage) throw new ImportError('请先打开已登录的 QOJ 首页，再点击「检查连接」。');
            const page = connectedPage;
            status.textContent = '正在核对题号…';
            const {sources} = await post({action: 'browser-sources', sources: form.elements.namedItem('sources').value});
            const keys = new Set();
            async function read(source) {
                current = (source.startsWith('contest/') ? '比赛 ' : 'QOJ ') + source.split('/')[1];
                const data = await chrome.runtime.sendMessage({type: 'read', source, page});
                if (data.status !== 'ok') throw new ImportError(errors[data.status] || '请检查 QOJ 首页是否保持登录。');
                return data;
            }
            for (const key of sources) {
                if (key.startsWith('contest/')) {
                    status.textContent = '正在核对比赛是否已结束…';
                    for (const item of (await read(key)).problems) keys.add(item);
                } else keys.add(key);
                if (keys.size > 30) throw new ImportError('展开后超过 30 题，请分批导入。');
            }
            for (const source of keys) {
                status.textContent = '正在读取 QOJ ' + source.split('/')[1] + '（' + (done + 1) + ' / ' + keys.size + '）';
                const item = await read(source);
                await post({action: 'browser-import', sources: source.split('/')[1], html: item.html, pdf: item.pdf || ''});
                ++done;
                document.dispatchEvent(new Event('xmu-qoj-queued'));
            }
            location.assign('/p/qoj');
        } catch (e) {
            const message = e instanceof ImportError
                ? e.message : '请确认 QOJ 首页已打开且本站仍已登录。';
            status.textContent = (current ? '已处理 ' + done + ' 题，' + current + ' 暂停。' : '') + message;
            panel.dataset.connected = 'false';
        } finally {
            running = button.disabled = false;
            controls();
        }
    }, true);
})();
