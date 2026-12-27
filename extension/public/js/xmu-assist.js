'use strict';

window.xmuTrialAssist = (root, {collect, serialize, restore, version, dirty, locked, adopted}) => {
    const get = id => root.querySelector('#assist-' + id);
    const button = root.querySelector('#trial-assist');
    const panel = get('panel');
    const confirm = get('confirm');
    const changes = get('changes');
    const accept = get('accept');
    const restart = get('restart');
    const endpoint = panel.dataset.url;
    let job = {state: 'none'};
    let writing = '', poll, requestNumber = 0, checkTimer;
    let checkedDraft = null, matches = false, recovery = null, folded = false;
    const running = () => job.state === 'queued' || job.state === 'running';
    const canRevise = () => job.state === 'ready' && job.review?.canRevise;
    const candidate = () => job.state === 'ready' && job.review?.passed === true && !!job.review.approval;
    const pauseReason = () => job.state === 'ready' && !job.review?.passed ? job.review?.pauseReason?.trim() : '';
    const hasDraft = () => candidate() || canRevise();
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

    function difference({label, before, after, reason, prose}) {
        const item = node('article');
        const pair = node('div', '', prose ? 'assist-pair assist-prose' : 'assist-pair');
        const lines = [before, after].map(s => prose ? Array.from(s) : s.split('\n'));
        const joiner = prose ? '' : '\n';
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
                if (start) pre.append(content.slice(0, start).join(joiner) + (start < content.length ? joiner : ''));
                if (start < stop) pre.append(node('mark', content.slice(start, stop).join(joiner)));
                if (end) pre.append((start < stop ? joiner : '') + content.slice(stop).join(joiner));
            }
            side.append(node('div', title), pre);
            pair.append(side);
        });
        item.append(node('h3', label), node('p', reason), pair);
        return item;
    }
    function question({section, question, options}, index) {
        const group = node('fieldset', '', 'assist-question');
        const choices = node('div', '', 'assist-choices');
        const copy = node('button', '复制改句', 'trial-link');
        const wording = node('p', '', 'assist-wording');
        const impact = node('p', '', 'assist-impact');
        const select = i => {
            group.dataset.selected = String(i);
            wording.textContent = options[i].wording;
            impact.textContent = options[i].impact;
            copy.textContent = '复制改句';
        };
        group.append(node('legend', question));
        if (options.length > 1) {
            options.forEach((option, i) => {
                const label = node('label');
                const radio = node('input');
                radio.type = 'radio';
                radio.name = 'assist-choice-' + index;
                radio.checked = i === 0;
                radio.onchange = () => select(i);
                label.append(radio, option.label + (i ? '' : '（推荐）'));
                choices.append(label);
            });
        }
        copy.type = 'button';
        copy.onclick = async () => {
            try {
                await navigator.clipboard.writeText(wording.textContent);
                copy.textContent = '已复制';
            } catch {
                window.getSelection().selectAllChildren(wording);
                copy.textContent = '请手动复制';
            }
        };
        choices.append(node('span', section), copy);
        select(0);
        group.append(choices, wording, impact);
        return group;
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
        const reason = pauseReason();
        if (reason) {
            if (!review.questions?.length) result.append(node('p', reason));
        } else if (review.summary && (review.passed || changes.hidden)) {
            result.append(node('p', review.summary));
        }
        const concerns = review.concerns?.filter(value => value !== reason);
        if (concerns?.length) {
            const notes = node('div', '', 'assist-concerns');
            notes.append(list(concerns));
            result.append(notes);
        }
        review.questions?.forEach((item, index) => result.append(question(item, index)));
        const records = [...(review.checks ?? []), ...(review.lint ?? [])].filter(value => value !== reason);
        if (records.length) {
            const checks = node('details');
            checks.open = !review.passed;
            checks.append(node('summary', '复测记录'), list(records));
            result.append(checks);
        }
        if (!changes.hidden) {
            changes.querySelector('summary').textContent = '查看 ' + review.changes.length + ' 处修改';
            for (const change of review.changes) get('diffs').append(difference(change));
            if (review.statement && review.changes.every(change => change.prose)) changes.open = true;
        }
    }

    function controls() {
        const disabled = !available();
        button.textContent = running() || writing === 'start' || writing === 'revise' ? '查看进度'
            : pauseReason() || job.state === 'failed' ? '查看结果' : job.review ? '查看建议' : 'AI 检查';
        get('dismiss').textContent = running() ? '取消检查' : job.review?.changes?.length || canRevise() ? '放弃建议' : '关闭';
        get('dismiss').disabled = !!writing;
        const revise = canRevise() && !stale() && matches;
        restart.hidden = !job.id || running() || !get('retry').hidden;
        restart.disabled = disabled;
        restart.textContent = revise ? '生成改稿' : '重新检查';
        restart.classList.toggle('primary', !!revise && !candidate());
        restart.classList.toggle('basic', !revise || !!candidate());
        const recover = hasDraft() && job.original && !stale() && !matches && !dirty();
        get('restore').hidden = !recover;
        get('restore').disabled = disabled;
        accept.hidden = !!recover || !!pauseReason() || changes.hidden || !changes.open
            || !!(canRevise() && job.review.questions?.length);
        accept.disabled = accept.hidden || !candidate() || disabled || stale() || !matches;
        let note = '';
        if (job.state === 'ready' && stale()) note = '题目或试判草稿已更新，请重新检查。';
        else if (recover) note = '检查时还有未保存的输入。恢复后可继续核对，不会覆盖已保存的草稿。';
        else if (hasDraft() && !matches) note = '当前输入与检查时不同，请撤销修改或重新检查。';
        else if (!accept.hidden && !candidate()) note = job.review.trialPassed
            ? '题面检查未通过，暂不能采纳。' : '程序复测未通过，暂不能采纳。';
        else if (!accept.hidden) note = job.review.statement
            ? '采纳后将更新题面和试判草稿，并重新试判。'
            : '采纳后将保存试判草稿并重新试判。';
        text(get('notice'), note);
    }

    // 恢复前核对所有字段，临时输入只保存在当前页面内存中。
    function compareDraft() {
        matches = hasDraft() && !stale() && collect() === checkedDraft;
        controls();
    }
    function onEdit() {
        if (!hasDraft()) return;
        accept.disabled = true;
        restart.disabled = true;
        clearTimeout(checkTimer);
        checkTimer = setTimeout(compareDraft, 120);
    }
    // Monaco、文件导入和撤销都会更新试判操作行，即使没有原生输入事件。
    root.querySelector('#trial-fields').addEventListener('input', onEdit);
    root.addEventListener('trial-samples-saved', () => refresh());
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
        if (job.id !== result.id) get('note').value = '';
        job = result;
        writing = '';
        panel.hidden = folded || (job.state === 'none' && !error);
        get('retry').hidden = true;
        text(get('error'), error);
        const review = job.state === 'ready' ? job.review : null;
        let progress = job.message;
        if (review) {
            const {passed, trialPassed, rounds} = review;
            progress = (passed ? '复测通过' : pauseReason() ? '已暂停' : trialPassed ? '题面检查未通过' : '程序复测未通过')
                + (rounds > 1 ? '（共 ' + rounds + ' 轮）' : '');
        }
        get('progress').dataset.state = review?.passed ? 'passed' : job.state;
        text(get('progress'), progress);
        reviewResult(review);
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
            } else if (sent && (result.id === sent.id || (!result.id && ['start', 'revise'].includes(sent.action)))) {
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
        if (action === 'start' || action === 'revise') {
            if (running()) return;
            body.set('version', sent.version);
            body.set('fingerprint', root.dataset.fingerprint);
            if (action === 'revise') {
                if (!canRevise() || stale() || sent.draft !== checkedDraft) return compareDraft();
                const choices = [...get('result').querySelectorAll('.assist-question')];
                body.set('selection', JSON.stringify(choices.map(el => Number(el.dataset.selected))));
                body.set('note', get('note').value);
            }
        }
        if (action === 'accept') {
            if (!candidate() || stale() || !changes.open || sent.draft !== checkedDraft) return compareDraft();
            body.set('approval', job.review.approval);
        }
        ++requestNumber;
        clearTimeout(poll);
        writing = action;
        get('retry').hidden = true;
        recovery = null;
        text(get('error'), '');
        controls();
        if (action === 'start' || action === 'revise') {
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
        const revise = !!canRevise() && matches && !stale();
        get('confirm-title').textContent = revise ? '按建议生成改稿？' : '检查并修复这道题？';
        get('context').hidden = get('feedback').hidden = !revise;
        confirm.querySelector('[value=run]').textContent = revise ? '生成并复测' : '开始检查';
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
    confirm.onclose = () => {
        if (confirm.returnValue === 'run') post(get('feedback').hidden ? 'start' : 'revise');
    };
    get('restore').onclick = () => {
        if (!available() || dirty() || stale() || !job.original) return;
        restore(job.original);
        compareDraft();
        changes.open = true;
        reveal();
    };
    restart.onclick = ask;
    get('retry').onclick = () => refresh(recovery);
    get('dismiss').onclick = () => {
        if (job.id) return post('discard');
        fold();
    };
    accept.onclick = () => post('accept');
};
