/* XMU Judge 统一动效辅助：分段滑动指示、标签下划线滑动、列表 FLIP 重排、微反馈与跨区域转场保护。 */
(() => {
    const reducedQuery = window.matchMedia('(prefers-reduced-motion: reduce)');
    const isReduced = () => reducedQuery.matches;
    const EASE_OUT = 'cubic-bezier(0.22, 1, 0.36, 1)';
    const EASE_SPRING = 'cubic-bezier(0.34, 1.35, 0.64, 1)';

    // 赛内与赛外顶栏结构不同，跨区域跳转或注销时跳过页面转场，避免顶栏生硬变形。
    window.addEventListener('pageswap', event => {
        if (!event.viewTransition || !event.activation?.entry?.url) return;
        const target = new URL(event.activation.entry.url);
        if (target.origin !== location.origin) {
            event.viewTransition.skipTransition();
            return;
        }
        const path = target.pathname;
        const inContest = document.documentElement.hasAttribute('data-xmu-contest');
        const targetContest = /^\/(?:team(?:\/(?!profile|teams|manage|p\/)|$)|public(?:\/(?!team\/)|$)|practice\/\d+|virtual\/\d+|contest\/\d+)/.test(path);
        const isLogout = path === '/logout' || path.endsWith('/logout');
        if (isLogout || inContest !== targetContest) {
            event.viewTransition.skipTransition();
        }
    });

    // 为分段控件（.xmu-segmented）提供跟手、可打断的滑动激活胶囊。
    const segObservers = new WeakMap();
    const segResizeObserver = typeof ResizeObserver === 'function'
        ? new ResizeObserver(entries => {
            for (const entry of entries) positionSegmented(entry.target, false);
        })
        : null;

    function activeSegItem(root) {
        return root.querySelector(':scope > :is([aria-current="page"], [aria-pressed="true"], label:has(:checked))');
    }

    function positionSegmented(root, animate) {
        const active = activeSegItem(root);
        let thumb = root.querySelector(':scope > .xmu-seg-thumb');
        if (!active || !root.offsetWidth || !active.offsetWidth) {
            if (thumb) thumb.style.opacity = '0';
            root.classList.remove('xmu-seg-ready');
            return;
        }
        if (!thumb) {
            thumb = document.createElement('span');
            thumb.className = 'xmu-seg-thumb';
            thumb.setAttribute('aria-hidden', 'true');
            root.prepend(thumb);
        }
        const x = active.offsetLeft;
        const y = active.offsetTop;
        const w = active.offsetWidth;
        const h = active.offsetHeight;
        const shouldAnimate = animate && !isReduced() && root.classList.contains('xmu-seg-ready');
        if (!shouldAnimate) thumb.style.transition = 'none';
        thumb.style.transform = `translate3d(${x}px, ${y}px, 0)`;
        thumb.style.width = `${w}px`;
        thumb.style.height = `${h}px`;
        thumb.style.opacity = '1';
        if (!shouldAnimate) {
            void thumb.offsetWidth;
            thumb.style.transition = '';
        }
        if (!root.classList.contains('xmu-seg-ready')) root.classList.add('xmu-seg-ready');
    }

    function initSegmented(root) {
        if (segObservers.has(root)) {
            positionSegmented(root, false);
            return;
        }
        positionSegmented(root, false);
        segResizeObserver?.observe(root);
        const mo = new MutationObserver(records => {
            if (records.some(r => r.target !== root && !r.target.classList.contains('xmu-seg-thumb'))) {
                positionSegmented(root, true);
            }
        });
        mo.observe(root, {subtree: true, attributes: true, attributeFilter: ['aria-pressed', 'aria-current', 'class']});
        root.addEventListener('change', () => positionSegmented(root, true));
        segObservers.set(root, mo);
    }

    // 为水平下划线标签组（指南系统切换、赛内提交方式、评委配置标签）提供滑动下划线。
    const tabInit = new WeakSet();
    const tabResizeObserver = typeof ResizeObserver === 'function'
        ? new ResizeObserver(entries => {
            for (const entry of entries) positionTabInk(entry.target, false);
        })
        : null;

    function activeTabEl(root) {
        if (root.matches('.xmu-source-methods')) {
            const checked = root.querySelector('input:checked');
            return checked?.nextElementSibling?.matches('label') ? checked.nextElementSibling : null;
        }
        return root.querySelector('[aria-selected="true"], .nav-link.active, a[aria-current]');
    }

    function positionTabInk(root, animate) {
        const active = activeTabEl(root);
        let ink = root.querySelector(':scope > .xmu-tab-ink');
        if (!active || !root.offsetWidth || !active.offsetWidth) {
            if (ink) ink.style.opacity = '0';
            root.classList.remove('xmu-tabs-ready');
            return;
        }
        // 多行换行时不强行横跨折行绘制下划线，回退给各项自有边框。
        const siblings = [...root.querySelectorAll(':scope > :is(button, a, label, .nav-item)')]
            .filter(el => el.offsetWidth > 0);
        if (siblings.length > 1) {
            const top0 = siblings[0].offsetTop;
            if (siblings.some(el => Math.abs(el.offsetTop - top0) > 6)) {
                if (ink) ink.style.opacity = '0';
                root.classList.remove('xmu-tabs-ready');
                return;
            }
        }
        if (!ink) {
            ink = document.createElement('span');
            ink.className = 'xmu-tab-ink';
            ink.setAttribute('aria-hidden', 'true');
            root.append(ink);
        }
        const rootRect = root.getBoundingClientRect();
        const activeRect = active.getBoundingClientRect();
        const x = activeRect.left - rootRect.left + root.scrollLeft;
        const w = activeRect.width;
        const shouldAnimate = animate && !isReduced() && root.classList.contains('xmu-tabs-ready');
        if (!shouldAnimate) ink.style.transition = 'none';
        ink.style.transform = `translate3d(${x}px, 0, 0)`;
        ink.style.width = `${w}px`;
        ink.style.opacity = '1';
        if (!shouldAnimate) {
            void ink.offsetWidth;
            ink.style.transition = '';
        }
        if (!root.classList.contains('xmu-tabs-ready')) root.classList.add('xmu-tabs-ready');
    }

    function initTabBar(root) {
        if (tabInit.has(root)) {
            positionTabInk(root, false);
            return;
        }
        tabInit.add(root);
        positionTabInk(root, false);
        tabResizeObserver?.observe(root);
        const mo = new MutationObserver(records => {
            if (records.some(r => r.target !== root && !r.target.classList.contains('xmu-tab-ink'))) {
                positionTabInk(root, true);
            }
        });
        mo.observe(root, {subtree: true, attributes: true, attributeFilter: ['aria-selected', 'aria-current', 'class']});
        root.addEventListener('change', () => positionTabInk(root, true));
    }

    function syncIndicators(scope = document) {
        scope.querySelectorAll('.xmu-segmented').forEach(initSegmented);
        scope.querySelectorAll('.guide-tabs, .xmu-source-methods, #configtablist').forEach(initTabBar);
    }

    // 列表重排 / 排名上升的通用 FLIP 过渡，仅动画化视口附近元素，确保长列表满帧且可随时打断。
    function flipList(container, itemSelector, keyFn, mutateFn, opts = {}) {
        const duration = opts.duration ?? 240;
        const maxAnimated = opts.maxAnimated ?? 40;
        if (!container || isReduced()) {
            mutateFn();
            return;
        }
        const beforeRects = new Map();
        const margin = 120;
        for (const el of container.querySelectorAll(itemSelector)) {
            const rect = el.getBoundingClientRect();
            if (rect.height === 0 || rect.bottom < -margin || rect.top > window.innerHeight + margin) continue;
            const key = keyFn(el);
            if (key != null) beforeRects.set(key, rect.top);
        }
        mutateFn();
        if (!beforeRects.size) return;
        let count = 0;
        for (const el of container.querySelectorAll(itemSelector)) {
            if (count >= maxAnimated) break;
            const key = keyFn(el);
            const prevTop = key != null ? beforeRects.get(key) : undefined;
            if (prevTop === undefined) continue;
            const rect = el.getBoundingClientRect();
            if (rect.height === 0 || rect.bottom < -margin || rect.top > window.innerHeight + margin) continue;
            const dy = prevTop - rect.top;
            if (Math.abs(dy) < 1) continue;
            count++;
            el.getAnimations().forEach(anim => {
                if (anim.id === 'xmu-flip') anim.cancel();
            });
            const anim = el.animate(
                [{transform: `translate3d(0, ${dy}px, 0)`}, {transform: 'translate3d(0, 0, 0)'}],
                {duration, easing: EASE_OUT}
            );
            anim.id = 'xmu-flip';
        }
    }

    // 数值或状态微提示：轻快、克制、可打断。
    function bump(el) {
        if (!el || isReduced() || !el.animate) return;
        el.getAnimations().forEach(anim => {
            if (anim.id === 'xmu-bump') anim.cancel();
        });
        const anim = el.animate(
            [{transform: 'scale(1)'}, {transform: 'scale(1.1)', offset: 0.45}, {transform: 'scale(1)'}],
            {duration: 210, easing: EASE_SPRING}
        );
        anim.id = 'xmu-bump';
    }

    function nudge(el) {
        if (!el || isReduced() || !el.animate) return;
        el.getAnimations().forEach(anim => {
            if (anim.id === 'xmu-nudge') anim.cancel();
        });
        const anim = el.animate(
            [
                {transform: 'translateX(0)'},
                {transform: 'translateX(-3px)', offset: 0.22},
                {transform: 'translateX(3px)', offset: 0.48},
                {transform: 'translateX(-1.5px)', offset: 0.74},
                {transform: 'translateX(0)'}
            ],
            {duration: 260, easing: EASE_OUT}
        );
        anim.id = 'xmu-nudge';
    }

    window.xmuMotion = {syncIndicators, flipList, bump, nudge, isReduced};

    const boot = () => syncIndicators(document);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, {once: true});
    else boot();
    document.addEventListener('xmu:jury-content', boot);
    document.addEventListener('shown.bs.modal', event => syncIndicators(event.target));
    document.addEventListener('shown.bs.tab', event => {
        const list = event.target?.closest('#configtablist');
        if (list) positionTabInk(list, true);
    });
    document.fonts?.ready?.then(() => {
        document.querySelectorAll('.xmu-segmented').forEach(el => positionSegmented(el, false));
        document.querySelectorAll('.guide-tabs, .xmu-source-methods, #configtablist').forEach(el => positionTabInk(el, false));
    });
})();
