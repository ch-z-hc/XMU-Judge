// 只在已解冻的赛后榜单加载。用临时行展示封榜状态，结束或跳过时恢复 DOMjudge 原表。
(() => {
    const script = document.currentScript;
    const board = script.parentElement;
    const key = 'xmu.resolved.' + script.dataset.contest;
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    try {
        if (sessionStorage.getItem(key)) return;
    } catch { return; }

    const scores = JSON.parse(script.dataset.scores);
    const tables = [...board.querySelectorAll('table.xmu-board')];
    const clock = board.querySelector('.card-header #contesttimer');
    if (!clock || !tables.length) return;
    const order = [...tables[0].querySelectorAll('tbody > tr[data-team-id]')].map(row => row.dataset.teamId);
    if (!order.length || order.some(id => !scores[id])) return;

    const views = tables.map(table => {
        const original = table.tBodies[0];
        const body = original.cloneNode(false);
        const mobile = table.classList.contains('mobile-scoreboard');
        const rows = new Map();
        for (const row of original.querySelectorAll('tr[data-team-id]')) {
            const id = row.dataset.teamId;
            if (mobile && !row.nextElementSibling?.classList.contains('xmu-mobile-results')) return null;
            const final = mobile ? [row, row.nextElementSibling] : [row];
            const frozen = final.map(tr => tr.cloneNode(true));
            const cells = mobile ? frozen[1].querySelectorAll('.xmu-grid > :not(.xmu-attempts)')
                : frozen[0].querySelectorAll('.score_cell');
            const score = scores[id];
            const solved = frozen[0].querySelector('.scorenc')?.firstChild;
            const penalty = frozen[0].querySelector('.scorett');
            if (!score || !solved || !penalty || !frozen.at(-1).querySelector('.rank')) return null;
            for (const i of score.pending) {
                if (!cells[i]) return null;
                const pending = document.createElement('span');
                pending.className = 'score_pending';
                if (mobile) {
                    const details = cells[i].nextElementSibling;
                    if (details?.classList.contains('xmu-attempts')) details.remove();
                    pending.textContent = cells[i].textContent;
                    pending.setAttribute('aria-label', pending.textContent + ' 待揭晓');
                    cells[i].replaceWith(pending);
                } else {
                    pending.textContent = '?';
                    pending.setAttribute('aria-label', '待揭晓');
                    cells[i].replaceChildren(pending);
                }
            }
            solved.textContent = score.solved;
            penalty.textContent = score.penalty;
            rows.set(id, { final, frozen });
        }
        return { original, body, rows };
    });
    if (views.some(view => !view || order.some(id => !view.rows.has(id)))) return;

    const skip = document.createElement('button');
    skip.type = 'button';
    skip.className = 'btn btn-link btn-sm py-0 ms-2 text-nowrap xmu-skip';
    skip.textContent = '跳过滚榜';
    const waiting = new Set(order.filter(id => scores[id].pending.length));
    const sortKey = id => waiting.has(id) ? scores[id].before : scores[id].after;
    let timer, finished = false, userScrolled = false;
    const markUserScroll = () => { userScrolled = true; };
    window.addEventListener('wheel', markUserScroll, {passive: true, once: true});
    window.addEventListener('touchmove', markUserScroll, {passive: true, once: true});
    function finish() {
        if (finished) return;
        finished = true;
        clearTimeout(timer);
        for (const {original, body} of views) {
            if (body.isConnected) body.replaceWith(original);
        }
        skip.remove();
        delete board._xmuFinishResolve;
    }

    function draw(animateFlip = false) {
        const ranked = order.slice().sort((a, b) => sortKey(a) < sortKey(b) ? 1 : sortKey(a) > sortKey(b) ? -1 : 0);
        const next = ranked.slice().reverse().find(id => waiting.has(id));
        const mutate = ({body, rows}) => {
            const lines = [];
            for (const [index, id] of ranked.entries()) {
                const entry = rows.get(id);
                const group = entry.frozen;
                group.at(-1).querySelector('.rank').textContent =
                    index && sortKey(id) === sortKey(ranked[index - 1]) ? '' : index + 1;
                lines.push(...group);
            }
            body.replaceChildren(...lines);
        };
        for (const view of views) {
            if (animateFlip && window.xmuMotion?.flipList && view.body.offsetHeight) {
                window.xmuMotion.flipList(
                    view.body,
                    'tr[data-team-id]',
                    row => row.dataset.teamId,
                    () => mutate(view),
                    {duration: 320, maxAnimated: 36}
                );
            } else {
                mutate(view);
            }
        }
        if (!next) return finish();
        timer = setTimeout(() => {
            waiting.delete(next);
            for (const {rows} of views) {
                const entry = rows.get(next);
                entry.frozen = entry.final.map(row => row.cloneNode(true));
            }
            draw(true);
            const flash = getComputedStyle(document.documentElement).getPropertyValue('--xmu-resolve-flash').trim() || 'rgba(255, 226, 128, 0.55)';
            for (const {rows} of views) {
                const row = rows.get(next)[waiting.size ? 'frozen' : 'final'][0];
                if (row.offsetHeight) {
                    if (!userScrolled) row.scrollIntoView({block: 'nearest', behavior: 'smooth'});
                    row.animate(
                        [{backgroundColor: flash}, {backgroundColor: 'transparent'}],
                        {duration: 680, easing: 'cubic-bezier(0.22, 1, 0.36, 1)'}
                    );
                }
            }
        }, 1100);
    }

    try { sessionStorage.setItem(key, '1'); } catch { return; }
    board._xmuFinalHtml = board.innerHTML;
    board._xmuFinishResolve = finish;
    skip.addEventListener('click', finish);
    clock.after(skip);
    for (const {original, body} of views) original.replaceWith(body);
    draw();
})();
