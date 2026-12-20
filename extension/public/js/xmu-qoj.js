(() => {
    const box = document.getElementById('qoj-progress');
    if (!box) return;
    const notice = document.getElementById('qoj-notice');
    const live = document.getElementById('qoj-live');
    let timer, loading = false, failures = 0;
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
    async function refresh() {
        if (loading || document.hidden) return;
        loading = true;
        const abort = new AbortController();
        const deadline = setTimeout(() => abort.abort(), 12000);
        try {
            const result = await fetch(box.dataset.url, {cache: 'no-store', signal: abort.signal});
            if (!result.ok || result.headers.get('X-XMU-Progress') !== '1') throw new Error();
            const fragment = document.createElement('template');
            fragment.innerHTML = await result.text();
            const active = fragment.content.querySelector('[data-active]').dataset.active;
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
            notice.hidden = true;
            schedule(Number(active) ? 1200 : 20000);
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
    document.addEventListener('visibilitychange', () => schedule(0));
    window.addEventListener('pageshow', event => { if (event.persisted) schedule(0); });
    schedule(Number(box.querySelector('[data-active]').dataset.active) ? 900 : 20000);
})();
