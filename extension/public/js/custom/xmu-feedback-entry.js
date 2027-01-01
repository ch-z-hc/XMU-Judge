(() => {
    'use strict';
    function init() {
        const link = document.querySelector('.xmu-feedback-entry');
        if (!link) return;
        const url = link.dataset.feedbackCount;
        if (!url) return;
        const badge = link.querySelector('span');
        const label = link.closest('.xjury-bar') ? '待回复' : '新回复';
        let loading = false;
        let lastCount = null;
        async function update() {
            if (document.hidden || loading) return;
            loading = true;
            try {
                const response = await fetch(url, {
                    cache: 'no-store', redirect: 'error', headers: {'X-Requested-With': 'XMLHttpRequest'}
                });
                if (!response.ok) return;
                const {count} = await response.json();
                const increased = lastCount !== null && count > lastCount;
                lastCount = count;
                badge.hidden = !count;
                badge.textContent = count || '';
                badge.title = count ? label + ' ' + count : '';
                badge.setAttribute('aria-label', badge.title);
                if (increased) window.xmuMotion?.bump(badge);
            } catch {
                // 网络中断时保留入口，下次刷新重试。
            } finally {
                loading = false;
            }
        }
        update();
        window.setInterval(update, 30000);
        window.addEventListener('pageshow', e => { if (e.persisted) update(); });
        document.addEventListener('visibilitychange', update);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
