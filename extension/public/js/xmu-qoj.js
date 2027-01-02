(() => {
    const box = document.getElementById('qoj-progress');
    if (!box) return;
    const notice = document.getElementById('qoj-notice');
    const progressNotice = document.getElementById('qoj-progress-notice');
    const live = document.getElementById('qoj-live');
    let timer, loading = false, failures = 0;
    const file = document.getElementById('qoj-file');
    const offline = document.getElementById('qoj-offline');
    const fileToggle = document.querySelector('[data-file-toggle]');
    const consent = document.getElementById('qoj-confirm');
    document.addEventListener('submit', event => {
        const form = event.target;
        const flag = form.elements.namedItem('confirm_ai');
        if (!flag?.disabled) return;
        event.preventDefault();
        notice.hidden = true;
        const submitter = event.submitter;
        const retry = form.id !== 'qoj-add';
        const before = new FormData(form, submitter);
        const upload = file.files[0];
        consent.querySelector('h2').textContent = retry ? '重新导入？' : '确认导入？';
        consent.querySelector('[value="accept"]').textContent = retry ? '确认重试' : '确认导入';
        consent.returnValue = '';
        consent.addEventListener('close', () => {
            if (consent.returnValue !== 'accept') return;
            const current = form.isConnected && (!submitter || submitter.form === form) && new FormData(form, submitter);
            if (!current || (!retry && upload !== file.files[0])
                || ['sources', 'account_version', 'id', 'action'].some(key => before.get(key) !== current.get(key))) {
                showNotice('任务已更新，请重新确认。');
                return;
            }
            flag.disabled = false;
            try {
                form.requestSubmit(submitter);
            } finally {
                flag.disabled = true;
            }
        }, {once: true});
        consent.showModal();
    });
    function updateMode() {
        const account = document.getElementById('qoj-account');
        const supplied = file.files.length > 0;
        fileToggle.textContent = supplied ? '移除文件' : offline.hidden ? '上传文件' : '收起';
        if (account) {
            account.hidden = supplied;
            for (const choice of account.querySelectorAll('input[name=account_version]')) {
                choice.disabled = supplied;
            }
        }
    }
    function toggleFile(open) {
        offline.hidden = file.disabled = !open;
        fileToggle.setAttribute('aria-expanded', String(open));
        if (!open) {
            file.value = '';
            file.dispatchEvent(new Event('change', {bubbles: true}));
        } else {
            updateMode();
            file.focus();
        }
    }
    fileToggle.addEventListener('click', () => toggleFile(offline.hidden));
    file.addEventListener('change', updateMode);
    // 同一绑定短暂过期后再恢复时，保留本次填写的选择。
    let anonymous = !!document.querySelector('#qoj-account input[value=""]:checked');
    document.addEventListener('change', event => {
        if (event.target.matches('#qoj-account input[name=account_version]')) {
            anonymous = event.target.value === '';
        }
    });
    function updateAccount(fragment, force) {
        const current = document.getElementById('qoj-account');
        const template = fragment.querySelector('#qoj-account-update');
        if (!template) return {ok: true, active: Number(box.dataset.active || 0)};
        const active = Number(template.dataset.active || 0);
        const next = template.content.firstElementChild;
        template.remove();
        if (!current || !next) return {ok: true, active};
        if (force || current.dataset.version !== next.dataset.version || current.dataset.state !== next.dataset.state || current.dataset.checked !== next.dataset.checked) {
            const focused = current.contains(document.activeElement);
            if (current.dataset.version !== next.dataset.version) anonymous = false;
            const choice = next.querySelector(anonymous ? 'input[value=""]' : 'input:not([value=""])');
            if (choice) choice.checked = true;
            const focusTarget = document.activeElement?.matches('input:checked') ? choice :
                next.querySelector(document.activeElement?.matches('[data-window-unlink]') ? '[data-window-unlink]' : '[data-window-start]');
            current.replaceWith(next);
            updateMode();
            if (focused) (focusTarget || next.querySelector('[data-window-start], [data-window-unlink]'))?.focus({preventScroll: true});
        }
        return {ok: true, active};
    }
    function updateTime() {
        box.querySelectorAll('[data-elapsed]').forEach(el => {
            if (!el.dataset.start) el.dataset.start = Date.now() - Number(el.dataset.elapsed) * 1000;
            const seconds = Math.max(0, Math.floor((Date.now() - Number(el.dataset.start)) / 1000));
            el.textContent = seconds < 60 ? seconds + ' 秒'
                : Math.floor(seconds / 60) + ' 分 ' + seconds % 60 + ' 秒';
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
            const {ok: accountOK, active} = updateAccount(fragment.content, force);
            box.dataset.active = String(active);
            const tbody = box.querySelector('tbody');
            const incoming = fragment.content.querySelector('tbody');
            // 保留未变化的行和按钮焦点，展开过程时仍可看见新进度。
            const focused = document.activeElement;
            const restore = box.contains(focused);
            const row = focused?.closest('tr');
            if (tbody && incoming && tbody.rows.length === incoming.rows.length &&
                Array.from(tbody.rows).every((item, i) => item.id === incoming.rows[i].id)) {
                const status = box.querySelector('.qoj-worker-status');
                const incomingStatus = fragment.content.querySelector('.qoj-worker-status');
                if (status?.dataset.worker !== incomingStatus?.dataset.worker) {
                    status?.remove();
                    if (incomingStatus) box.prepend(incomingStatus);
                }
                const oldHead = box.querySelector('.qoj-progress-head');
                const newHead = fragment.content.querySelector('.qoj-progress-head');
                if (oldHead && newHead) oldHead.replaceWith(newHead);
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
            box.hidden = !box.children.length;
            updateTime();
            if (restore && !focused.isConnected) {
                // 同一行可能有多个重试按钮。原操作已消失时仅聚焦来源链接，避免误触其他操作。
                const scope = row ? box.querySelector('#' + row.id) : box.querySelector('.qoj-pager');
                const target = scope && Array.from(scope.querySelectorAll('a, summary, button')).find(item =>
                    item.tagName === focused.tagName && item.href === focused.href &&
                    item.name === focused.name && item.value === focused.value && item.textContent === focused.textContent);
                (target || scope?.querySelector('.qoj-source a') || box.querySelector('.qoj-source a') ||
                    document.getElementById('qoj-sources')).focus({preventScroll: true});
            }
            const message = box.querySelector('[data-state="running"] .qoj-stage strong')?.textContent;
            const summary = message || box.querySelector('.qoj-progress-head h2')?.textContent || '';
            if (summary && live.textContent !== summary) live.textContent = summary;
            failures = 0;
            progressNotice.hidden = accountOK;
            if (force && accountOK) notice.hidden = true;
            schedule(active ? 1200 : 20000);
        } catch {
            progressNotice.textContent = '进度更新中断，正在重连。';
            progressNotice.hidden = false;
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
        toggleFile(true);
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
    const retryLogin = dialog?.querySelector('[data-window-retry]');
    function disconnected(win) {
        if (currentWindow !== win || win.finishing) return;
        clearInterval(win.timer);
        confirmLogin.disabled = true;
        if (retryLogin) retryLogin.hidden = false;
        output.textContent = '连接已断开，可点击「重新连接」重试';
    }
    retryLogin?.addEventListener('click', () => {
        closeWindow(true);
        openWindow();
    });
    async function openWindow() {
        if (currentWindow) return;
        const win = currentWindow = {};
        confirmLogin.disabled = true;
        cancelLogin.disabled = false;
        if (retryLogin) retryLogin.hidden = true;
        output.textContent = '正在连接…';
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
                output.textContent = '登录后返回 QOJ 首页，点击「完成」';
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
        output.textContent = '正在验证…';
        try {
            const result = await action('finish', win.attempt);
            if (currentWindow !== win || result.status !== 'ready') return;
            closeWindow(false);
            await refreshAccount();
        } catch (e) {
            if (currentWindow !== win) return;
            win.finishing = false;
            confirmLogin.disabled = cancelLogin.disabled = false;
            output.textContent = e instanceof TypeError ? '验证失败，请重试。' : e.message;
        }
    });
    async function refreshAccount() {
        // 保留正在填写的题号和已选文件。
        clearTimeout(timer);
        while (loading) await new Promise(done => setTimeout(done, 100));
        await refresh(true);
    }
    document.addEventListener('click', async event => {
        if (event.target.closest('[data-window-start]')) {
            await openWindow();
        }
        if (event.target.closest('[data-window-unlink]') &&
            confirm('确定解绑 QOJ 账号？相关进行中的任务将被取消。')) {
            try {
                await action('unlink', document.getElementById('qoj-account').dataset.version);
                await refreshAccount();
            } catch { showNotice('解绑失败，请刷新后重试。'); }
        }
    });
    cancelLogin.addEventListener('click', () => closeWindow(true));
    dialog.addEventListener('cancel', event => {
        event.preventDefault();
        if (!currentWindow?.finishing) closeWindow(true);
    });
    window.addEventListener('pagehide', () => {
        // 浏览器可能在后退时恢复文件选择，但此时上传区默认收起。
        if (!offline.hidden) toggleFile(false);
        if (currentWindow && !currentWindow.finishing) closeWindow(true);
    });
    document.addEventListener('visibilitychange', () => schedule(0));
    window.addEventListener('pageshow', event => { if (event.persisted) schedule(0); });
    updateMode();
    schedule(Number(box.dataset.active) ? 900 : 20000);
})();
