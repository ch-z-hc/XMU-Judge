'use strict';

window.xmuTrialAssist = (root, {collect, serialize, restore, counts, version, dirty, locked,
    requestId, updated, rejected, clearError, synced, adopted, cancelStarted}) => {
    const get = id => root.querySelector('#assist-' + id);
    const button = root.querySelector('#trial-run');
    const panel = get('panel');
    const confirm = get('confirm');
    const changes = get('changes');
    const accept = get('accept');
    const verification = get('verification');
    const confirmed = get('confirmed');
    const restart = get('restart');
    const endpoint = panel.dataset.url;
    const targets = {answers: '新增测试点的答案', statement: '题面修改', validator: '输入校验器',
        generator: '生成器和参数', trials: '对拍程序及预期结果', reference: '原有正解的独立性'};
    let job = {state: 'none'};
    let writing = '', poll, requestNumber = 0, checkTimer, loaded = false;
    let checkedDraft = null, matches = false, recovery = null, folded = false;
    const running = () => job.state === 'queued' || job.state === 'running';
    const stale = () => job.state === 'ready' && (job.stale || job.version !== version() || job.review?.policy !== 3);
    const canRevise = () => job.state === 'ready' && !stale() && job.review?.canRevise;
    const needsCheck = () => !!job.review?.confirmations?.length;
    const onlyAI = review => review.evidence === 'self_consistent_only';
    const pauseReason = () => job.state === 'ready' ? job.review?.pauseReason?.trim() : '';
    const candidate = () => job.state === 'ready' && !stale() && !!job.review?.approval && job.review.trialPassed
        && !pauseReason() && !job.review.questions?.length
        && (onlyAI(job.review) ? job.review.confirmations?.includes('answers') : job.review.passed || needsCheck());
    const hasDraft = () => candidate() || canRevise();
    const available = () => loaded && !writing && get('retry').hidden && !locked() && job.state !== 'conflict';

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
    function setFolded(value) {
        folded = value;
        get('body').hidden = folded;
        get('fold').textContent = folded ? '展开' : '收起';
        get('fold').setAttribute('aria-expanded', String(!folded));
        if (folded) confirmed.checked = false;
    }
    function reveal() {
        setFolded(false);
        panel.hidden = false;
        panel.focus({preventScroll: true});
        panel.scrollIntoView({block: 'start'});
    }

    function difference({path, label, before, after, reason, prose}) {
        const item = node('article');
        const pair = node('div', '', prose ? 'assist-pair assist-prose' : 'assist-pair');
        item.append(node('h3', label));
        if (path === 'validator' && before?.trim()) item.append(node('strong', '原校验器编译失败，请核对输入约束。'));
        if (path === 'generator' && before?.trim()) item.append(node('strong', '原生成器编译失败，请核对数据覆盖范围。'));
        item.append(node('p', reason), pair);
        if (!before) {
            const added = node('pre', after);
            added.setAttribute('aria-label', label + ' 新增内容');
            added.tabIndex = 0;
            pair.append(added);
            return item;
        }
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
        confirmed.checked = false;
        get('verify-label').textContent = review?.confirmations?.length
            ? '我已核对' + review.confirmations.map(key => targets[key]).join('、') : '';
        accept.textContent = review?.statement ? '采纳题面和草稿' : '采纳到草稿';
        changes.hidden = !review?.changes?.length;
        changes.open = false;
        if (!review) return;
        const list = values => {
            const ul = node('ul');
            for (const value of values) ul.append(node('li', value));
            return ul;
        };
        const reason = pauseReason();
        const summary = review.summary?.trim();
        if (!review.questions?.length) {
            if (reason) result.append(node('p', reason));
            if (summary && summary !== reason && (reason || review.passed || changes.hidden || candidate())) {
                result.append(node('p', summary));
            }
        }
        review.questions?.forEach((item, index) => result.append(question(item, index)));
        const records = [...(review.checks ?? []), ...(review.lint ?? [])].filter(value => value !== reason);
        const evidence = {original: '核对依据为原题正式点', manual: '核对依据为已有手填答案', reference: '已与原有正解对拍'};
        if (review.trialPassed && evidence[review.evidence]) records.push(evidence[review.evidence]);
        if (records.length) {
            const checks = node('details');
            checks.open = !review.trialPassed || !!review.lint?.length || !!reason;
            checks.append(node('summary', '复测记录'), list(records));
            result.append(checks);
        }
        if (!changes.hidden) {
            changes.querySelector('summary').textContent = '查看 ' + review.changes.length + ' 处修改';
            const priority = change => {
                const key = change.prose ? 'statement' : change.path?.startsWith('manual.') ? 'answers'
                    : change.path?.startsWith('trial.') ? 'trials' : change.path === 'validator.invalid' ? 'validator'
                    : change.path === 'seeds' ? 'generator' : change.path;
                if (!review.confirmations?.includes(key)) return 0;
                return key === 'answers' ? 2 : 1;
            };
            const ordered = [...review.changes].sort((a, b) => priority(b) - priority(a));
            for (const change of ordered) {
                const item = difference(change);
                if (priority(change)) item.classList.add('assist-priority');
                get('diffs').append(item);
            }
            changes.open = candidate() || needsCheck() || (review.statement && review.changes.every(change => change.prose));
        }
    }

    function controls() {
        const disabled = !available();
        const conflict = job.state === 'conflict';
        get('dismiss').hidden = running() || conflict || !get('retry').hidden;
        get('dismiss').textContent = job.review?.changes?.length || canRevise() ? '放弃建议' : '关闭';
        get('dismiss').disabled = !!writing;
        const revise = canRevise() && matches;
        restart.hidden = (!revise && !conflict) || !get('retry').hidden;
        restart.disabled = conflict ? !!writing : disabled;
        restart.textContent = conflict ? dirty() || locked() ? '新标签页打开最新版' : '刷新题目'
            : '生成改稿';
        restart.classList.toggle('primary', !!revise && !candidate());
        restart.classList.toggle('basic', !revise || !!candidate());
        const recover = hasDraft() && job.original && !matches && !dirty();
        get('restore').hidden = !recover;
        get('restore').disabled = disabled;
        accept.hidden = folded || !!recover || !candidate() || changes.hidden || !changes.open;
        verification.hidden = accept.hidden || !needsCheck() || !matches;
        if (verification.hidden) confirmed.checked = false;
        confirmed.disabled = verification.hidden || disabled;
        accept.disabled = accept.hidden || disabled || !matches || (needsCheck() && !confirmed.checked);
        let note = '';
        if (stale()) {
            get('progress').dataset.state = 'warning';
            text(get('progress'), '检查已失效');
        } else if (recover) note = '可恢复检查时未保存的输入。';
        else if (hasDraft() && !matches) note = '当前输入与检查时不同，请撤销修改或重新验题。';
        else if (!accept.hidden && job.review.statement) note = '采纳后立即保存题面，并用草稿重新验题。';
        text(get('notice'), note);
    }

    // 恢复前核对所有字段，临时输入只保存在当前页面内存中。
    function compareDraft() {
        matches = hasDraft() && collect() === checkedDraft;
        controls();
    }
    function onEdit() {
        if (job.state === 'conflict' || stale()) return controls();
        if (!hasDraft()) return;
        if (confirmed.checked && (locked() || collect() !== checkedDraft)) confirmed.checked = false;
        accept.disabled = true;
        restart.disabled = true;
        clearTimeout(checkTimer);
        checkTimer = setTimeout(compareDraft, 120);
    }
    // Monaco、文件导入和撤销都会更新验题操作行，即使没有原生输入事件。
    root.querySelector('#trial-fields').addEventListener('input', onEdit);
    root.addEventListener('trial-samples-saved', () => refresh());
    new MutationObserver(onEdit).observe(root.querySelector('#trial-message'), {childList: true});
    confirmed.onchange = controls;
    changes.addEventListener('toggle', () => {
        controls();
        if (!changes.open) return;
        for (const pre of get('diffs').querySelectorAll('pre')) {
            const mark = pre.querySelector('mark');
            if (mark) pre.scrollTop = mark.offsetTop - 2 * parseFloat(getComputedStyle(pre).lineHeight);
        }
    });

    function show(result, error = '') {
        loaded = true;
        recovery = null;
        const started = result.state === 'started';
        const warning = started && result.warning ? result : null;
        if (started) result = {state: 'none'};
        checkedDraft = result.original ? serialize(result.original) : null;
        if (job.id !== result.id) get('note').value = '';
        job = result;
        writing = '';
        panel.hidden = job.state === 'none' && !error;
        get('fold').hidden = running();
        setFolded(running());
        get('retry').hidden = true;
        text(get('error'), error);
        const review = job.state === 'ready' && !stale() ? job.review : null;
        let progress = job.message;
        let state = job.state === 'conflict' ? 'warning' : job.state;
        if (review) {
            const {passed, trialPassed, rounds, questions, lint, canEdit} = review;
            if (questions?.length) {
                progress = canEdit ? '题意待确认' : '题意待核对（题面只读）';
                if (!canEdit && review.changes?.length) progress += '，暂不能采纳修改';
                state = 'warning';
            } else if (pauseReason()) {
                progress = '已暂停';
            } else if (!trialPassed) {
                progress = '程序复测未通过';
            } else if (onlyAI(review)) {
                progress = '程序复测通过，AI 生成的答案待核对';
                state = 'warning';
            } else if (review.evidence === 'reference') {
                progress = '已与原有正解对拍，独立性待核对';
                state = 'warning';
            } else if (passed || candidate()) {
                progress = needsCheck() ? '改稿复测通过，修改待核对' : candidate() ? '改稿复测通过，待采纳' : '程序复测通过';
                state = needsCheck() ? 'warning' : 'review';
            } else {
                progress = '题面检查未通过';
            }
            if (!canEdit && lint?.length) {
                progress += (questions?.length ? '，另有 ' : '，只读题面有 ') + lint.length + ' 项提醒';
                if (state === 'review') state = 'warning';
            }
            if (rounds > 1) progress += '（共 ' + rounds + ' 轮）';
        }
        get('progress').dataset.state = state;
        text(get('progress'), progress);
        reviewResult(review);
        matches = false;
        compareDraft();
        updated(warning);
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
            if (response.status === 409) return {state: 'conflict', message: data.error || '检查已失效，请刷新题目后重新检查。'};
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

    function unavailable(sent, reason) {
        recovery = sent;
        panel.hidden = false;
        setFolded(false);
        text(get('error'), reason || '暂时无法获取验题状态，请检查网络和登录状态。');
        get('retry').hidden = false;
        controls();
        updated();
        if (!reason && (running() || sent)) poll = setTimeout(() => refresh(sent), 3000);
    }

    async function receive(result, sent, serial) {
        if (serial !== requestNumber) return;
        if (result.state === 'conflict') {
            await rejected(result);
            return show(result);
        }
        if (sent?.action === 'accept' && result.accepted) return finishAdoption(sent);
        if (sent?.requestId && result.id !== sent.requestId) {
            await rejected({error: '未能确认本次验题，请核对当前状态。'});
            return show(result);
        }
        const started = result.state === 'started';
        if (sent && !sent.requestId && sent.id === result.id && !started) {
            return show(result, '暂时无法确认操作结果，请核对当前状态。');
        }
        const adopting = sent?.action === 'accept' && result.state === 'none';
        const submitted = sent?.requestId && sent.requestId === result.id;
        if (adopting || (!result.stale && result.version > version())) {
            const url = new URL(root.dataset.url, location.href);
            url.searchParams.set('status', '1');
            const status = await request(url);
            if (serial !== requestNumber) return;
            if (adopting && status.lastRequest === sent.id && status.version === sent.version + 1) {
                return finishAdoption(sent);
            }
            if (status.error || adopting || status.lastRequest !== result.id || status.version < result.version
                || (!submitted && !(started && running() && job.id === result.id))) {
                if (!dirty() && !locked() && !status.error && !adopting) return location.reload();
                const message = status.error || '另一页已更新草稿，当前输入已保留。';
                return receive({state: 'conflict', message}, null, serial);
            }
            synced(status, submitted ? sent.draft : null);
            if (status.version > result.version) return refresh();
        } else if (submitted && result.version === version()) {
            synced(null, sent.draft);
        }
        show(result);
        if (started && sent?.cancel && result.id === sent.id) return cancelStarted(result);
        if (sent?.action === 'discard' && panel.hidden) button.focus();
    }

    // 回包丢失时只查询状态，绝不重发模型请求。
    async function refresh(sent = null) {
        clearTimeout(poll);
        const serial = ++requestNumber;
        try {
            const result = await request(endpoint);
            if (serial !== requestNumber) return;
            if (result.error) return unavailable(sent, result.error);
            if (sent && !sent.checked && result.state !== 'conflict'
                && (sent.requestId ? result.id !== sent.requestId : result.id === sent.id && result.state !== 'started')) {
                sent.checked = true;
                poll = setTimeout(() => refresh(sent), 1200);
                return;
            }
            await receive(result, sent, serial);
        } catch {
            if (serial === requestNumber) unavailable(sent);
        }
    }

    async function post(action) {
        if (writing || (action !== 'discard' && !available())) return;
        const sent = {action, id: job.id, version: version(), cancel: action === 'discard' && running()};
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
            sent.requestId = requestId();
            body.set('request_id', sent.requestId);
            body.set('version', sent.version);
            body.set('fingerprint', root.dataset.fingerprint);
            const selected = [...confirm.querySelectorAll('[name=generate]:checked')];
            body.set('generate', JSON.stringify(selected.map(input => input.value)));
            if (action === 'revise') {
                if (!canRevise() || stale() || sent.draft !== checkedDraft) return compareDraft();
                const choices = [...get('result').querySelectorAll('.assist-question')];
                body.set('selection', JSON.stringify(choices.map(el => Number(el.dataset.selected))));
                body.set('note', get('note').value);
            }
        }
        if (action === 'accept') {
            if (!candidate() || !changes.open || sent.draft !== checkedDraft) return compareDraft();
            if (needsCheck()) {
                if (!confirmed.checked || confirmed.disabled) return;
                body.set('confirmed', 'yes');
            }
            body.set('approval', job.review.approval);
        }
        const serial = ++requestNumber;
        clearTimeout(poll);
        clearError();
        writing = action;
        get('retry').hidden = true;
        recovery = null;
        text(get('error'), '');
        controls();
        updated();
        if (sent.requestId) {
            get('progress').dataset.state = 'queued';
            text(get('progress'), '正在提交检查…');
            reveal();
            get('fold').hidden = true;
            setFolded(true);
        }
        try {
            const result = await request(endpoint, body);
            if (serial !== requestNumber) return;
            if (result.error) {
                await rejected(result, sent.draft);
                return show(job);
            }
            await receive(result, sent, serial);
        } catch {
            if (serial !== requestNumber) return;
            text(get('progress'), '正在核对操作结果…');
            return refresh(sent);
        }
    }

    function generationOptions() {
        const group = get('generate');
        if (!group) return;
        const options = get('options');
        const {testCount, remaining, seeds} = counts();
        const {solution, generator, validator, trials, manual} = JSON.parse(collect());
        const needsAnswer = testCount && !Number(root.dataset.tests)
            && !manual.some(item => !item.sample && item.output.trim())
            && !trials.some(item => item.expected === 'ac' && item.code.trim());
        const choices = [];
        const add = (key, name, checked = false) => {
            const label = node('label');
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.name = 'generate';
            input.value = key;
            input.checked = checked;
            label.append(input, name);
            options.append(label);
            choices.push({input, name});
            return input;
        };
        options.replaceChildren();
        group.open = false;
        if (!validator.code.trim()) add('validator', targets.validator, true);
        const cost = Math.max(1, seeds);
        const gen = !generator.code.trim() && remaining >= cost
            ? add('generator', seeds ? '生成器（沿用参数）' : targets.generator, seeds > 0 || (!testCount && remaining > cost)) : null;
        const tests = remaining > 0 ? add('tests', '边界数据', !testCount && (!gen?.checked || remaining > cost)) : null;
        const extra = [];
        for (const [type, name] of [['ac', '对拍正解'], ['wa', '典型错解']]) {
            const matching = trials.filter(trial => trial.expected === type);
            if (matching.some(trial => !trial.code.trim())) add('trial.' + type, name);
            else if (!matching.length && trials.length < 5) extra.push(add('trial.' + type, name));
        }
        group.hidden = !choices.length;
        function update() {
            if (gen && tests && remaining === cost) {
                gen.disabled = tests.checked;
                tests.disabled = gen.checked;
            }
            const full = trials.length + extra.filter(input => input.checked).length >= 5;
            for (const input of extra) input.disabled = full && !input.checked;
            get('answer-hint').hidden = !needsAnswer || !tests || tests.checked || tests.disabled;
            const selected = choices.filter(item => item.input.checked);
            const needsSolution = !solution.code.trim();
            const summary = selected.length > (needsSolution ? 1 : 2) ? '已选 ' + selected.length + ' 项'
                : selected.map(item => item.name).join('、');
            get('selection').textContent = needsSolution ? (summary ? summary + '，另' : '') + '尝试补标程'
                : summary || '可选';
        }
        options.onchange = update;
        update();
    }

    function ask(revise = false) {
        if (!available() || running() || confirm.open) return;
        if (revise && (!canRevise() || !matches || collect() !== checkedDraft)) return compareDraft();
        get('confirm-title').textContent = revise ? '按建议生成改稿？' : 'AI 检查并验题？';
        confirm.querySelector('details').open = false;
        generationOptions();
        get('context').hidden = get('feedback').hidden = !revise;
        confirm.querySelector('[value=run]').textContent = revise ? '生成并复测' : '开始验题';
        get('replace').hidden = !job.review;
        confirm.returnValue = '';
        confirm.showModal();
    }
    get('fold').onclick = () => {
        setFolded(!folded);
        controls();
    };
    panel.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !event.defaultPrevented && !folded) {
            get('fold').click();
            get('fold').focus();
        }
    });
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
    restart.onclick = () => {
        if (job.state !== 'conflict') return ask(true);
        if (dirty() || locked()) window.open(location.href, '_blank', 'noopener');
        else location.reload();
    };
    get('retry').onclick = () => refresh(recovery);
    get('dismiss').onclick = () => {
        if (job.id) return post('discard');
        panel.hidden = true;
        button.focus();
    };
    accept.onclick = () => post('accept');
    refresh();
    return {
        available, running, writing: () => !!writing, start: () => ask(),
        cancel: () => { if (running()) post('discard'); },
    };
};
