'use strict';

window.xmuTrialAssist = (root, {collect, serialize, restore, version, dirty, locked, adopted}) => {
    const get = id => root.querySelector('#assist-' + id);
    const button = root.querySelector('#trial-assist');
    const panel = get('panel');
    const confirm = get('confirm');
    const changes = get('changes');
    const accept = get('accept');
    const endpoint = panel.dataset.url;
    let job = {state: 'none'};
    let writing = '', poll, requestNumber = 0, checkTimer;
    let checkedDraft = null, matches = false, recovery = null, folded = false;
    const running = () => job.state === 'queued' || job.state === 'running';
    const candidate = () => job.state === 'ready' && job.review?.passed && job.review.changes.length > 0;
    const stale = () => job.stale || job.version !== version();
    const available = () => !writing && get('retry').hidden && !locked();

    function text(el, value) {
        el.hidden = !value;
        el.textContent = value || '';
    }
    function node(tag, value = '', className = '') {
        const el = document.createElement(tag);
        el.textContent = value;
        el.className = className;
        return el;
    }
    function fold() {
        folded = true;
        panel.hidden = true;
        button.focus();
    }
    function reveal() {
        folded = false;
        panel.hidden = false;
        panel.focus({preventScroll: true});
        panel.scrollIntoView({block: 'start'});
    }

    // 保留两份原文，只强调首尾相同行之间的变动区域。模型输出一律作为纯文本。
    function difference({label, before, after, reason}) {
        const item = node('article');
        const pair = node('div', '', 'assist-pair');
        const lines = [before.split('\n'), after.split('\n')];
        const [left, right] = lines;
        let start = 0, end = 0;
        const limit = Math.min(left.length, right.length);
        while (start < limit && left[start] === right[start]) ++start;
        while (end < limit - start && left.at(-1 - end) === right.at(-1 - end)) ++end;
        lines.forEach((content, index) => {
            const title = index ? '修改后' : '修改前';
            const side = node('div');
            const pre = node('pre');
            pre.tabIndex = 0;
            pre.setAttribute('aria-label', label + ' ' + title);
            if (content.length === 1 && !content[0]) {
                pre.append(node('span', '（空）'));
            } else {
                const stop = content.length - end;
                if (start) pre.append(content.slice(0, start).join('\n') + (start < content.length ? '\n' : ''));
                if (start < stop) pre.append(node('mark', content.slice(start, stop).join('\n')));
                if (end) pre.append((start < stop ? '\n' : '') + content.slice(stop).join('\n'));
            }
            side.append(node('div', title), pre);
            pair.append(side);
        });
        item.append(node('h3', label), node('p', reason), pair);
        return item;
    }
    function reviewResult(review) {
        const result = get('result');
        result.replaceChildren();
        get('diffs').replaceChildren();
        changes.hidden = !review?.changes?.length;
        changes.open = false;
        if (!review) return;
        const list = values => {
            const ul = node('ul');
            for (const value of values) ul.append(node('li', value));
            return ul;
        };
        if (review.summary) result.append(node('p', review.summary));
        if (review.concerns.length) {
            const notes = node('div', '', 'assist-concerns');
            notes.append(node('strong', '仍需确认'), list(review.concerns));
            result.append(notes);
        }
        if (review.checks.length) {
            const checks = node('details');
            checks.open = !review.passed;
            checks.append(node('summary', '复测记录'), list(review.checks));
            result.append(checks);
        }
        if (!changes.hidden) {
            changes.querySelector('summary').textContent = '查看 ' + review.changes.length + ' 处修改';
            for (const change of review.changes) get('diffs').append(difference(change));
        }
    }

    function controls() {
        const disabled = !available();
        button.textContent = running() || writing === 'start' ? '查看进度'
            : job.review ? '查看建议' : job.state === 'failed' ? '查看结果' : 'AI 检查';
        get('dismiss').textContent = running() ? '取消检查' : job.review?.changes?.length ? '放弃建议' : '关闭';
        get('dismiss').disabled = !!writing;
        get('restart').hidden = !job.id || running() || !get('retry').hidden;
        get('restart').disabled = disabled;
        const recover = candidate() && job.original && !stale() && !matches && !dirty();
        get('restore').hidden = !recover;
        get('restore').disabled = disabled;
        accept.hidden = !!recover || !candidate() || !changes.open;
        accept.disabled = accept.hidden || disabled || stale() || !matches;
        let note = '';
        if (job.state === 'ready' && stale()) note = '题目或试判草稿已更新，请重新检查。';
        else if (recover) note = '检查时还有未保存的输入。恢复后可继续核对，不会覆盖已保存的草稿。';
        else if (candidate() && !matches) note = '当前输入与检查时不同，请撤销修改或重新检查。';
        else if (!accept.hidden) note = job.review.statement
            ? '采纳会更新未发布题面、保存私人试判草稿并启动常规试判。'
            : '采纳会保存私人试判草稿并启动常规试判。';
        text(get('notice'), note);
    }

    // 恢复前核对所有字段，临时输入只保存在当前页面内存中。
    function compareDraft() {
        matches = candidate() && !stale() && collect() === checkedDraft;
        controls();
    }
    function onEdit() {
        if (!candidate()) return;
        accept.disabled = true;
        clearTimeout(checkTimer);
        checkTimer = setTimeout(compareDraft, 120);
    }
    // Monaco、文件导入和撤销都会更新试判操作行，即使没有原生输入事件。
    root.querySelector('#trial-fields').addEventListener('input', onEdit);
    new MutationObserver(onEdit).observe(root.querySelector('#trial-message'), {childList: true});
    changes.addEventListener('toggle', () => {
        controls();
        if (!changes.open) return;
        for (const pre of get('diffs').querySelectorAll('pre')) {
            const mark = pre.querySelector('mark');
            if (mark) pre.scrollTop = mark.offsetTop - 2 * parseFloat(getComputedStyle(pre).lineHeight);
        }
    });

    function show(result, error = '') {
        recovery = null;
        checkedDraft = result.original ? serialize(result.original) : null;
        job = result;
        writing = '';
        panel.hidden = folded || (job.state === 'none' && !error);
        get('retry').hidden = true;
        text(get('error'), error);
        let progress = job.message;
        if (job.review) {
            const {passed, rounds} = job.review;
            progress = (passed ? '复测通过' : '复测未通过') + (rounds > 1 ? '（共 ' + rounds + ' 轮）' : '');
        }
        get('progress').dataset.state = job.review?.passed ? 'passed' : job.state;
        text(get('progress'), progress);
        reviewResult(job.review);
        matches = false;
        compareDraft();
        if (running()) poll = setTimeout(() => refresh(), 1500);
    }
    async function request(url, body) {
        const abort = new AbortController();
        const timeout = setTimeout(() => abort.abort(), body ? 20000 : 10000);
        try {
            const response = await fetch(url, {
                method: body ? 'POST' : 'GET', body, cache: 'no-store', redirect: 'error', signal: abort.signal,
            });
            const data = await response.json();
            if (!data || (!response.ok && !(response.status === 422 && data.error))) throw new Error();
            return data;
        } finally {
            clearTimeout(timeout);
        }
    }
    function finishAdoption(sent) {
        if (collect() === sent.draft && version() === sent.version) return adopted();
        show({state: 'none'}, '已采纳建议。当前另有修改，请先复制这些内容再刷新。');
    }

    // POST 断线后只读核对，不能重复提交一次检查或采纳。
    async function refresh(sent = null, error = '') {
        clearTimeout(poll);
        const serial = ++requestNumber;
        try {
            const result = await request(endpoint);
            if (serial !== requestNumber) return;
            if (result.error) {
                recovery = sent;
                if (!sent) writing = '';
                text(get('error'), result.error);
                panel.hidden = folded;
                get('retry').hidden = false;
                controls();
                return;
            }
            if (sent?.action === 'accept' && result.state === 'none') {
                const url = new URL(root.dataset.url, location.href);
                url.searchParams.set('status', '1');
                const trial = await request(url);
                if (serial !== requestNumber) return;
                if (trial.lastRequest === sent.id && trial.version === sent.version + 1) return finishAdoption(sent);
                error = '暂时无法确认是否已采纳，请保留修改并刷新查看试判。';
            } else if (sent && (sent.action === 'start' ? !result.id || result.id === sent.id : result.id === sent.id)) {
                error = '暂时无法确认操作结果，请核对当前状态。';
            }
            show(result, error);
        } catch {
            if (serial !== requestNumber) return;
            recovery = sent;
            if (!sent) writing = '';
            panel.hidden = folded;
            text(get('error'), error || '暂时无法获取检查状态，请检查网络和登录状态。');
            get('retry').hidden = false;
            controls();
            if (running() || sent) poll = setTimeout(() => refresh(sent, error), 3000);
        }
    }

    async function post(action) {
        if (writing || (action !== 'discard' && !available())) return;
        const sent = {action, id: job.id, version: version()};
        const body = new FormData();
        body.set('_token', panel.dataset.token);
        body.set('action', action);
        if (action !== 'start') body.set('id', sent.id);
        if (action !== 'discard') {
            sent.draft = collect();
            body.set('confirm', 'yes');
            body.set('draft', sent.draft);
        }
        if (action === 'start') {
            if (running()) return;
            body.set('version', sent.version);
            body.set('fingerprint', root.dataset.fingerprint);
        }
        if (action === 'accept' && (!candidate() || stale() || !changes.open || sent.draft !== checkedDraft)) {
            return compareDraft();
        }
        ++requestNumber;
        clearTimeout(poll);
        writing = action;
        get('retry').hidden = true;
        recovery = null;
        text(get('error'), '');
        controls();
        if (action === 'start') {
            get('progress').dataset.state = 'queued';
            text(get('progress'), '正在提交检查…');
            reveal();
        }
        let result;
        try {
            result = await request(endpoint, body);
        } catch {
            text(get('progress'), '正在核对操作结果…');
            return refresh(sent);
        }
        if (result.error) return refresh(null, result.error);
        if (action === 'accept' && result.accepted) return finishAdoption(sent);
        show(result);
        if (action === 'discard' && panel.hidden) button.focus();
    }

    function ask() {
        if (!available() || running() || confirm.open) return;
        get('replace').hidden = !job.id;
        confirm.returnValue = '';
        confirm.showModal();
    }
    get('fold').onclick = fold;
    panel.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !event.defaultPrevented) fold();
    });
    const initial = refresh();
    button.onclick = async () => {
        await initial;
        if (job.id || writing || !get('retry').hidden) {
            if (!changes.hidden) changes.open = true;
            reveal();
        } else ask();
    };
    confirm.onclose = () => { if (confirm.returnValue === 'run') post('start'); };
    get('restore').onclick = () => {
        if (!available() || dirty() || stale() || !job.original) return;
        restore(job.original);
        compareDraft();
        changes.open = true;
        reveal();
    };
    get('restart').onclick = ask;
    get('retry').onclick = () => refresh(recovery);
    get('dismiss').onclick = () => {
        if (job.id) return post('discard');
        fold();
    };
    accept.onclick = () => post('accept');
};
