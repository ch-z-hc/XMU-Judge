(() => {
    const box = document.getElementById('qoj-progress');
    if (!box) return;
    const notice = document.getElementById('qoj-notice');
    const live = document.getElementById('qoj-live');
    let timer, loading = false, failures = 0;
    function useFile() {
        const box = document.querySelector('#qoj-account .qoj-use input');
        if (box) box.disabled = document.getElementById('qoj-file').files.length > 0;
    }
    document.getElementById('qoj-file').addEventListener('change', useFile);
    document.addEventListener('submit', event => {
        if ((event.submitter?.hasAttribute('data-unlink') ||
            (event.target.id === 'qoj-bind' && document.getElementById('qoj-account').dataset.version)) &&
            !confirm('将清除原绑定并取消使用该账号的未完成任务，确定继续吗？')) event.preventDefault();
    });
    window.addEventListener('pagehide', () => document.getElementById('qoj-bind')?.reset());
    function updateAccount(fragment, force) {
        const current = document.getElementById('qoj-account');
        const template = fragment.querySelector('#qoj-account-update');
        const next = template.content.firstElementChild;
        template.remove();
        if (!force && next.dataset.version !== current.dataset.version) {
            notice.textContent = 'QOJ 账号绑定已变化，请刷新页面。';
            return false;
        }
        if (force || current.dataset.password !== next.dataset.password ||
            current.dataset.state !== next.dataset.state || current.dataset.retry !== next.dataset.retry ||
            current.dataset.checked !== next.dataset.checked) {
            next.querySelector('details').open = current.querySelector('details').open;
            const focused = current.contains(document.activeElement);
            current.replaceWith(next);
            useFile();
            if (focused) next.querySelector('summary').focus({preventScroll:true});
        }
        return true;
    }
    function updateTime() {
        box.querySelectorAll('[data-elapsed]').forEach(el => {
            if (!el.dataset.start) el.dataset.start = Date.now() - Number(el.dataset.elapsed) * 1000;
            const seconds = Math.max(0, Math.floor((Date.now() - Number(el.dataset.start)) / 1000));
            el.textContent = seconds < 60 ? '已用 ' + seconds + ' 秒'
                : '已用 ' + Math.floor(seconds / 60) + ' 分 ' + seconds % 60 + ' 秒';
        });
    }
    updateTime();
    setInterval(updateTime, 1000);
    function schedule(wait) {
        clearTimeout(timer);
        if (!document.hidden) timer = setTimeout(refresh, wait);
    }
    async function refresh(force = false) {
        if (loading || document.hidden) return;
        loading = true;
        const abort = new AbortController();
        const deadline = setTimeout(() => abort.abort(), 12000);
        try {
            const result = await fetch(box.dataset.url, {cache: 'no-store', signal: abort.signal});
            if (!result.ok || result.headers.get('X-XMU-Progress') !== '1') throw new Error();
            const fragment = document.createElement('template');
            fragment.innerHTML = await result.text();
            const accountOK = updateAccount(fragment.content, force);
            const {active, checking} = fragment.content.querySelector('[data-active]').dataset;
            const tbody = box.querySelector('tbody');
            const incoming = fragment.content.querySelector('tbody');
            // 保留未变化的行和按钮焦点，展开过程时仍可看见新进度。
            const focused = document.activeElement;
            const row = focused.closest('tr');
            const target = row && box.contains(focused) ? '#' + row.id + ' ' +
                (focused.hasAttribute('data-supply') ? '[data-supply]' : focused.tagName) : null;
            if (tbody && incoming && tbody.rows.length === incoming.rows.length &&
                Array.from(tbody.rows).every((item, i) => item.id === incoming.rows[i].id)) {
                const header = fragment.content.querySelector('[data-active]');
                box.querySelector('[data-active]').replaceWith(header);
                for (const item of Array.from(incoming.rows)) {
                    const old = box.querySelector('#' + item.id);
                    if (old.dataset.revision === item.dataset.revision &&
                        old.querySelector('strong').textContent === item.querySelector('strong').textContent) continue;
                    if (old.querySelector('details[open]')) item.querySelector('details')?.setAttribute('open', '');
                    old.replaceWith(item);
                }
            } else {
                for (const details of box.querySelectorAll('details[open]')) {
                    fragment.content.querySelector('#' + details.id)?.setAttribute('open', '');
                }
                box.replaceChildren(fragment.content);
            }
            updateTime();
            if (target && !focused.isConnected) box.querySelector(target)?.focus({preventScroll: true});
            const message = box.querySelector('[data-state="running"] .qoj-stage strong')?.textContent;
            const summary = message || box.querySelector('[data-active] h2').textContent;
            if (live.textContent !== summary) live.textContent = summary;
            failures = 0;
            notice.hidden = accountOK;
            schedule(Number(active) || Number(checking) ? 1200 : 20000);
        } catch {
            notice.textContent = '进度更新中断，正在重连。若登录已过期，请重新登录。';
            notice.hidden = false;
            schedule(Math.min(30000, 2000 * ++failures));
        } finally {
            clearTimeout(deadline);
            loading = false;
        }
    }
    box.addEventListener('click', event => {
        const supply = event.target.closest('[data-supply]');
        if (!supply) return;
        const sources = document.getElementById('qoj-sources');
        sources.value = supply.dataset.supply;
        document.getElementById('qoj-offline').open = true;
        document.getElementById('qoj-file').focus();
    });
    const dialog = document.getElementById('qoj-window');
    const output = document.getElementById('qoj-window-text');
    const desktop = document.getElementById('qoj-desktop');
    const confirmLogin = dialog.querySelector('[data-window-finish]');
    const cancelLogin = dialog.querySelector('[data-window-cancel]');
    let currentWindow = null;
    async function action(name, attempt = '') {
        const response = await fetch(dialog.dataset.url, {
            method: 'POST', cache: 'no-store', redirect: 'error',
            body: new URLSearchParams({_token: dialog.dataset.token, action: name, attempt}),
            signal: AbortSignal.timeout(name === 'finish' ? 18000 : 8000),
            keepalive: name === 'cancel'
        });
        const info = await response.json().catch(() => null);
        if (!response.ok || !info?.status) {
            throw new Error(info?.error || '连接已中断，请刷新页面后重试。');
        }
        return info;
    }
    function closeWindow(cancel) {
        const win = currentWindow;
        currentWindow = null;
        if (win) {
            clearInterval(win.timer);
            win.rfb?.disconnect();
            if (cancel && win.attempt) action('cancel', win.attempt).catch(() => {});
        }
        desktop.replaceChildren();
        dialog.close();
    }
    function disconnected(win) {
        if (currentWindow !== win || win.finishing) return;
        clearInterval(win.timer);
        confirmLogin.disabled = true;
        output.textContent = '窗口已断开或超时，请取消后重新打开。';
    }
    async function openWindow() {
        if (currentWindow) return;
        const win = currentWindow = {};
        confirmLogin.disabled = true;
        cancelLogin.disabled = false;
        output.textContent = '正在启动隔离浏览器…';
        dialog.showModal();
        try {
            const {default: RFB} = await import('/xmu-qoj-vnc/core/rfb.js');
            if (currentWindow !== win) return;
            const result = await action('start');
            win.attempt = result.attempt;
            if (currentWindow !== win) {
                await action('cancel', win.attempt);
                return;
            }
            const url = new URL('/p/qoj/view', location.href);
            url.protocol = location.protocol === 'https:' ? 'wss:' : 'ws:';
            win.rfb = new RFB(desktop, url.href, {wsProtocols: ['binary', result.ticket]});
            win.rfb.scaleViewport = true;
            win.rfb.addEventListener('connect', () => {
                if (currentWindow !== win) return;
                output.textContent = '请在下方完成登录';
                confirmLogin.disabled = false;
            });
            win.rfb.addEventListener('disconnect', () => disconnected(win));
            win.timer = setInterval(async () => {
                if (win.finishing || win.pinging) return;
                win.pinging = true;
                try { await action('ping', win.attempt); }
                catch { win.rfb.disconnect(); disconnected(win); }
                finally { win.pinging = false; }
            }, 7000);
        } catch (e) {
            if (currentWindow === win) output.textContent = e instanceof TypeError ? '无法连接验证服务，请稍后重试。' : e.message;
        }
    }
    function showNotice(text) {
        notice.hidden = false;
        notice.textContent = text;
    }
    confirmLogin.addEventListener('click', async () => {
        const win = currentWindow;
        if (!win || win.finishing) return;
        win.finishing = true;
        confirmLogin.disabled = cancelLogin.disabled = true;
        output.textContent = '正在核对 QOJ 首页的登录状态…';
        try {
            const result = await action('finish', win.attempt);
            if (currentWindow !== win || result.status !== 'ready') return;
            closeWindow(false);
            await refreshAccount();
        } catch (e) {
            if (currentWindow !== win) return;
            win.finishing = false;
            confirmLogin.disabled = cancelLogin.disabled = false;
            output.textContent = e instanceof TypeError ? '核对失败，请重试。' : e.message;
        }
    });
    async function refreshAccount() {
        // 保留正在填写的题号和已选文件。
        clearTimeout(timer);
        while (loading) await new Promise(done => setTimeout(done, 100));
        await refresh(true);
    }
    document.addEventListener('click', async event => {
        if (event.target.closest('[data-window-start]')) await openWindow();
        if (event.target.closest('[data-window-unlink]') &&
            confirm('将关闭服务器上的浏览器并取消使用该网页会话的未完成任务，确定解除吗？')) {
            try {
                await action('unlink', document.getElementById('qoj-account').dataset.version);
                await refreshAccount();
            } catch { showNotice('解除网页绑定失败，请刷新后重试。'); }
        }
    });
    cancelLogin.addEventListener('click', () => closeWindow(true));
    dialog.addEventListener('cancel', event => {
        event.preventDefault();
        if (!currentWindow?.finishing) closeWindow(true);
    });
    window.addEventListener('pagehide', () => {
        if (currentWindow && !currentWindow.finishing) closeWindow(true);
    });
    document.addEventListener('visibilitychange', () => schedule(0));
    window.addEventListener('pageshow', event => { if (event.persisted) schedule(0); });
    useFile();
    const {active, checking} = box.querySelector('[data-active]').dataset;
    schedule(Number(active) || Number(checking) ? 900 : 20000);
})();
