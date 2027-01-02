'use strict';

window.xmuTrialAssist = (root, {collect, serialize, restore, version, dirty, locked, removeChecker,
    requestId, updated, rejected, clearError, synced, adopted, cancelStarted}) => {
    const get = id => root.querySelector('#assist-' + id);
    const button = root.querySelector('#trial-run');
    const panel = get('panel');
    const confirm = get('confirm');
    const disclosureWrap = get('disclosure-wrap');
    const disclosure = get('disclosure').textContent;
    const apiBar = get('api-bar');
    const apiSummary = get('api-summary');
    const apiToggle = get('api-toggle');
    const settingsDialog = get('settings-dialog');
    const settingsClose = get('settings-close');
    const settingsForm = get('settings-form');
    const settingsSave = get('settings-save');
    const providerList = get('provider-list');
    const paneTitle = get('pane-title');
    const paneBadge = get('pane-badge');
    const codexNote = get('codex-note');
    const apiForm = get('api-form');
    const protocolWrap = get('api-protocol-wrap');
    const protocolTabs = get('api-protocol-tabs');
    const apiUrl = get('api-url');
    const apiUrlReset = get('api-url-reset');
    const apiModel = get('api-model');
    const modelList = get('model-list');
    const modelStatus = get('model-status');
    const fetchModelsBtn = get('fetch-models');
    const apiKey = get('api-key');
    const apiEye = get('api-eye');
    const apiClear = get('api-clear');
    const apiError = get('api-error');
    const settingsButton = root.querySelector('#assist-settings');
    const configUrl = panel.dataset.configUrl || '';
    const configToken = panel.dataset.configToken || '';
    let config = {};
    try {
        config = JSON.parse(root.querySelector('#assist-config')?.textContent || '{}') || {};
    } catch {
        config = {};
    }
    let activeProvider = '', activeProtocol = 'openai';
    let savingConfig = false, fetchingModels = false, pendingResume = null;
    const fetchedModels = new Map();
    const changes = get('changes');
    const accept = get('accept');
    const verification = get('verification');
    const confirmed = get('confirmed');
    const restart = get('restart');
    const endpoint = panel.dataset.url;
    const targets = {answers: '新增测试点的答案', statement: '题面修改', meaning: '题意选择', validator: '输入校验器',
        generator: '生成器和参数', trials: '对拍程序及预期结果', checker: '判题器和正反例', reference: '原有正解的独立性'};
    let job = {state: 'none'};
    let writing = '', poll, requestNumber = 0, checkTimer, loaded = false;
    let checkedDraft = null, matches = false, recovery = null, folded = false;
    const running = () => job.state === 'queued' || job.state === 'running';
    const stale = () => job.state === 'ready' && (job.stale || job.version !== version() || job.review?.policy !== Number(panel.dataset.policy));
    const canRevise = () => job.state === 'ready' && !stale() && job.review?.canRevise;
    const canRepair = () => canRevise() && job.review.canRepair && !job.review.questions?.length;
    const needsMaterials = () => canRepair() && job.review.repair?.source === 'materials';
    const draftOnly = () => canRevise() && !job.review.canEdit && !!job.review.questions?.length;
    const needsCheck = () => !!job.review?.confirmations?.length;
    const onlyAI = review => review.evidence === 'self_consistent_only';
    const pauseReason = () => job.state === 'ready' ? (job.review?.pauseReason || job.review?.missing || '').trim() : '';
    const reviewing = () => job.state === 'ready' && !stale() && !!job.review;
    const canRetry = () => reviewing() && job.review.canRetry === true && !canRevise() && !job.review.approval
        && !job.review.changes?.length && !job.review.questions?.length;
    const candidate = () => reviewing() && !!job.review.changes?.length && !!job.review.approval && job.review.trialPassed
        && !pauseReason() && !job.review.questions?.length
        && (onlyAI(job.review) ? job.review.confirmations?.includes('answers') : job.review.passed || needsCheck());
    const repaired = () => candidate() && job.review.changes?.some(change => change.repaired);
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
        get('fold').textContent = reviewing() ? folded ? '查看建议' : '编辑原稿' : folded ? '展开' : '收起';
        get('fold').setAttribute('aria-expanded', String(!folded));
        if (folded) confirmed.checked = false;
    }
    function reveal() {
        setFolded(false);
        panel.hidden = false;
        panel.focus({preventScroll: true});
        panel.scrollIntoView({block: 'start'});
    }

    function difference({label, before, after, reason, prose, repaired, previous}, open) {
        const prior = repaired && !before && previous;
        const item = node('article');
        const pair = node('div', '', prose ? 'assist-pair assist-prose' : 'assist-pair');
        const details = node('details');
        const title = node('summary');
        title.append(node('h3', label));
        if (repaired && !prior) title.append(node('strong', '本轮修复'));
        details.open = open;
        details.append(title, node('p', reason), pair);
        details.ontoggle = () => { if (details.open) locateChanges(details); };
        item.append(details);
        if (!before && !prior) {
            const added = node('pre', after);
            added.setAttribute('aria-label', label + ' 新增内容');
            added.tabIndex = 0;
            pair.append(added);
            return item;
        }
        const titles = prior ? ['上轮建议', '本轮修复'] : ['修改前', '修改后'];
        const lines = [prior || before, after].map(s => prose ? Array.from(s) : s.split('\n'));
        const joiner = prose ? '' : '\n';
        const [left, right] = lines;
        let start = 0, end = 0;
        const limit = Math.min(left.length, right.length);
        while (start < limit && left[start] === right[start]) ++start;
        while (end < limit - start && left.at(-1 - end) === right.at(-1 - end)) ++end;
        lines.forEach((content, index) => {
            const title = titles[index];
            const side = node('div');
            const pre = node('pre');
            pre.tabIndex = 0;
            pre.setAttribute('aria-label', label + ' ' + title);
            if (content.length === 1 && !content[0]) {
                pre.append(node('span', '（空）'));
            } else {
                const stop = content.length - end;
                if (start) pre.append(content.slice(0, start).join(joiner) + (start < content.length ? joiner : ''));
                if (!prose && left.length === right.length && stop - start <= 256) {
                    for (let i = start; i < stop; i++) {
                        if (i > start) pre.append('\n');
                        pre.append(left[i] === right[i] ? content[i] : node('mark', content[i]));
                    }
                } else if (start < stop) pre.append(node('mark', content.slice(start, stop).join(joiner)));
                if (end) pre.append((start < stop ? joiner : '') + content.slice(stop).join(joiner));
            }
            side.append(node('div', title), pre);
            pair.append(side);
        });
        return item;
    }
    function selection() {
        const groups = [...get('result').querySelectorAll('.assist-question')];
        if (groups.length !== (job.review.questions?.length ?? 0) || groups.some(group => !group.dataset.selected)) return null;
        return JSON.stringify(groups.map(group => Number(group.dataset.selected)));
    }
    function question({section, question, options}, index) {
        const group = node('fieldset', '', 'assist-question');
        const choices = node('div', '', 'assist-choices');
        const copy = node('button', '复制改句', 'trial-link');
        const wording = node('p', '', 'assist-wording');
        const impact = node('p', '', 'assist-impact');
        const manual = draftOnly();
        wording.hidden = impact.hidden = manual;
        const select = i => {
            group.dataset.selected = String(i);
            wording.hidden = impact.hidden = false;
            wording.textContent = options[i].wording;
            impact.textContent = options[i].impact;
            clearTimeout(copy._copyTimer);
            copy.textContent = '复制改句';
        };
        group.append(node('legend', question));
        if (manual || options.length > 1) {
            options.forEach((option, i) => {
                const label = node('label');
                const radio = node('input');
                radio.type = 'radio';
                radio.name = 'assist-choice-' + index;
                radio.autocomplete = 'off';
                radio.checked = !manual && i === 0;
                radio.onchange = () => { select(i); controls(); };
                label.append(radio, option.label + (manual || i ? '' : '（推荐）'));
                choices.append(label);
            });
        }
        copy.type = 'button';
        copy.onclick = async () => {
            let copied = false;
            try {
                await navigator.clipboard.writeText(wording.textContent);
                copied = true;
            } catch {
                window.getSelection().selectAllChildren(wording);
                try { copied = document.execCommand('copy'); } catch { /* 保留选区供手动复制。 */ }
                if (copied) window.getSelection().removeAllRanges();
            }
            copy.textContent = copied ? '已复制' : '请手动复制';
            clearTimeout(copy._copyTimer);
            copy._copyTimer = setTimeout(() => { copy.textContent = '复制改句'; }, 1800);
        };
        if (!manual) {
            choices.append(node('span', section), copy);
            select(0);
        }
        group.append(choices, wording, impact);
        return group;
    }
    function reviewResult(review) {
        const result = get('result');
        result.replaceChildren();
        const readOnlyQuestions = !review?.canEdit && !!review?.questions?.length;
        const comparison = canRetry() || readOnlyQuestions ? null : review?.comparison;
        const decision = {standard: '普通判题', existing: '沿用已有判题规则', custom: '需要特判',
            uncertain: '判题规则待确认', unsupported: '暂不支持此判题方式'}[comparison?.mode];
        const why = comparison?.reason?.trim();
        const comparisonText = decision && (why && why !== pauseReason() ? decision + '。' + why : decision);
        const repair = canRepair();
        const compact = repair || candidate();
        const foldComparison = (compact || pauseReason()) && ['standard', 'existing'].includes(comparison?.mode);
        text(get('comparison'), !foldComparison && comparisonText);
        get('diffs').replaceChildren();
        confirmed.checked = false;
        get('verify-label').textContent = review?.confirmations?.length
            ? '我已核对' + review.confirmations.map(key => targets[key]).join('、') : '';
        accept.textContent = review?.statement ? '采纳题面和草稿' : '采纳到草稿';
        changes.hidden = readOnlyQuestions || !review?.changes?.length;
        changes.open = false;
        if (!review) return;
        if (canRetry()) {
            result.append(node('p', pauseReason()));
            return;
        }
        if (readOnlyQuestions) {
            if (canRevise()) review.questions.forEach((item, index) => result.append(question(item, index)));
            else result.append(node('p', pauseReason() || '请在「编辑原稿」中重新验题。'));
            return;
        }
        for (const {question, answer} of review.meaning ?? []) {
            const chosen = node('p', '', 'assist-wording');
            chosen.append(node('strong', question), node('br'), answer);
            result.append(chosen);
        }
        const list = values => {
            const ul = node('ul');
            for (const value of values) ul.append(node('li', value));
            return ul;
        };
        const reason = pauseReason() || (repair && review.checks?.find(value => /未通过|失败/.test(value)));
        const summary = review.summary?.trim();
        if (!review.questions?.length) {
            if (reason && !review.recheckFirst) result.append(node('p', reason));
            if (!compact && summary && summary !== reason && summary !== why && (reason || review.passed || changes.hidden || candidate())) {
                result.append(node('p', summary));
            }
        }
        review.questions?.forEach((item, index) => result.append(question(item, index)));
        const records = [...(review.checks ?? []), ...(review.lint ?? [])].filter(value =>
            !reason || (!reason.startsWith(value) && !(repair && value.endsWith(reason))));
        if (review.recheckFirst && reason) records.unshift(reason);
        if (compact) {
            if (review.rounds > 1) records.unshift('共复测 ' + review.rounds + ' 轮');
            if (summary && summary !== reason && summary !== why && !records.includes(summary)) records.push(summary);
        }
        if (foldComparison && comparisonText) records.push(comparisonText);
        const evidence = {original: '核对依据为原题正式点', manual: '核对依据为已有手填答案', reference: '已与原有正解对拍'};
        if (review.trialPassed && evidence[review.evidence]) records.push(evidence[review.evidence]);
        if (records.length) {
            const checks = node('details');
            checks.open = !compact && !reason && !!review.lint?.length;
            checks.append(node('summary', '复测记录'), list(records));
            result.append(checks);
        }
        if (!changes.hidden) {
            const priority = change => {
                const key = change.path === 'checker.tests' ? 'checker'
                    : change.prose ? 'statement' : change.path?.startsWith('manual.') ? 'answers'
                    : change.path?.startsWith('trial.') ? 'trials' : change.path === 'validator.invalid' ? 'validator'
                    : change.path === 'seeds' ? 'generator' : change.path;
                if (!review.confirmations?.includes(key)) return 0;
                return key === 'answers' ? 2 : 1;
            };
            const ordered = [...review.changes].sort((a, b) => Number(!!b.repaired) - Number(!!a.repaired) || priority(b) - priority(a));
            const fixed = ordered.filter(change => change.repaired).length;
            const rest = ordered.length - fixed;
            const other = candidate() && fixed && rest > 1 ? node('details') : null;
            changes.querySelector('summary').textContent = other ? '本轮修复 ' + fixed + ' 处' : '查看 ' + ordered.length + ' 处修改';
            if (other) {
                other.id = 'assist-other';
                other.append(node('summary', '其余 ' + rest + ' 处修改'));
                other.ontoggle = () => { if (other.open) locateChanges(other); };
                accept.textContent = '采纳全部 ' + ordered.length + ' 处修改';
            }
            for (const change of ordered) {
                const item = difference(change, ordered.length === 1 || !!change.repaired);
                if (priority(change)) item.classList.add('assist-priority');
                (other && !change.repaired ? other : get('diffs')).append(item);
            }
            if (other) get('diffs').append(other);
            changes.open = !repair && !reason && (candidate() || needsCheck() || (review.statement && review.changes.every(change => change.prose)));
        }
    }

    function controls() {
        const disabled = !available();
        const conflict = job.state === 'conflict';
        get('dismiss').hidden = running() || conflict || !get('retry').hidden;
        get('dismiss').textContent = candidate() ? '不采纳' : job.review?.changes?.length || job.review?.questions?.length ? '放弃建议' : '关闭';
        get('dismiss').disabled = !!writing;
        const revise = canRevise() && matches;
        const retry = canRetry();
        const primary = (revise || retry) && !candidate();
        restart.hidden = !(revise || conflict || (retry && !dirty())) || !get('retry').hidden;
        restart.disabled = conflict ? !!writing : disabled || (draftOnly() && !selection());
        restart.textContent = conflict ? dirty() || locked() ? '新标签页打开最新版' : '刷新题目'
            : retry ? '重新验题' : needsMaterials() ? '让 AI 补全' : canRepair() ? (job.review.recheckFirst ? '复测并修复' : '让 AI 修复')
            : draftOnly() ? '生成并复测草稿' : '生成修订稿';
        restart.classList.toggle('primary', primary);
        restart.classList.toggle('basic', !primary);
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
        } else if (retry && dirty()) note = '有未保存的修改，请在「编辑原稿」中核对后重新验题。';
        else if (recover) note = '可恢复检查时未保存的输入。';
        else if (hasDraft() && !matches) note = '当前输入与检查时不同，请撤销修改或重新验题。';
        else if (canRevise()) {
            note = job.review.retryNotice;
            if (job.review.recheckFirst && note === '本次修改未完成。已保留上次建议。') note = '';
        }
        else if (candidate() && !changes.open) note = '展开修改清单后可核对并采纳。';
        else if (!accept.hidden) note = job.review.statement ? '采纳后立即保存题面，并用草稿重新验题。'
            : '采纳后自动验题，正式数据不变。';
        if (!accept.hidden && matches && job.review?.confirmations?.includes('checker')) {
            note += '判题器仅在草稿生效，正式启用需管理员审核。';
        }
        text(get('notice'), note);
    }

    // 恢复前核对所有字段，临时输入只保存在当前页面内存中。
    function compareDraft() {
        matches = hasDraft() && collect() === checkedDraft;
        controls();
    }
    function onEdit() {
        if (job.state === 'conflict' || stale() || canRetry()) return controls();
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
    function locateChanges(container) {
        for (const pre of container.querySelectorAll('pre')) {
            const mark = pre.querySelector('mark');
            if (mark && pre.offsetHeight) pre.scrollTop = mark.offsetTop - 2 * parseFloat(getComputedStyle(pre).lineHeight);
        }
    }
    changes.addEventListener('toggle', () => {
        controls();
        if (changes.open) locateChanges(changes);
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
        if (canRetry()) {
            progress = '已暂停';
        } else if (review) {
            const {trialPassed, rounds, questions, lint, canEdit} = review;
            if (questions?.length) {
                progress = canEdit ? '题意待确认' : canRevise() ? '题意待确认（题面只读）' : '已暂停';
                state = 'warning';
            } else if (canRepair() && review.recheckFirst) {
                progress = '验题上限已调整，可复测原建议。';
                state = 'warning';
            } else if (needsMaterials()) {
                progress = '待补全';
                state = 'warning';
            } else if (canRepair()) {
                progress = trialPassed ? '待修复' : '复测未通过';
            } else if (pauseReason()) {
                progress = '已暂停';
            } else if (!trialPassed) {
                progress = '程序复测未通过';
            } else if (!candidate()) {
                progress = '暂不能采纳，请修改原稿后重新验题';
                state = 'warning';
            } else if (onlyAI(review)) {
                progress = '程序复测通过，AI 生成的答案待核对';
                state = 'warning';
            } else if (review.evidence === 'reference') {
                progress = '已与原有正解对拍，独立性待核对';
                state = 'warning';
            } else if (repaired()) {
                progress = '复测通过，待确认';
                state = 'warning';
            } else {
                progress = needsCheck() ? '修订稿复测通过，待核对' : '修订稿复测通过，待采纳';
                state = needsCheck() ? 'warning' : 'review';
            }
            if (review.styleOnly && lint?.length && candidate()) {
                progress += '，有排版提醒';
            } else if (!canEdit && !questions?.length && lint?.length) {
                progress += '，只读题面有 ' + lint.length + ' 项提醒';
                if (state === 'review') state = 'warning';
            }
            if (rounds > 1 && !canRepair() && !repaired()) progress += '（共 ' + rounds + ' 轮）';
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
                || (!submitted && !((started || result.review?.canRepair) && running() && job.id === result.id))) {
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
        if (sent?.action === 'discard' && panel.hidden) {
            (button.hidden ? root.querySelector('#trial-report') : button).focus();
        }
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

    async function post(action, choices) {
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
            if (removeChecker()) body.set('remove_checker', 'yes');
            if (action === 'revise') {
                if (!canRevise() || !choices || sent.draft !== checkedDraft) return compareDraft();
                body.set('selection', choices);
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

    function providerMeta(id) {
        return (config.providers ?? []).find(item => item.id === id) || null;
    }
    function normalizeUrl(url) {
        return (url || '').trim().replace(/\/+$/, '');
    }
    function resetKeyVisibility() {
        apiKey.type = 'password';
        apiEye.textContent = '显示';
        apiEye.setAttribute('aria-pressed', 'false');
    }
    function effectiveSavedBaseUrl() {
        if (config.baseUrl) return normalizeUrl(config.baseUrl);
        return normalizeUrl(providerMeta(config.provider)?.defaultBaseUrl || '');
    }
    function sameSavedTarget(providerId, rawUrl) {
        if (!config.hasKey || config.provider !== providerId) return false;
        const target = normalizeUrl(rawUrl) || normalizeUrl(providerMeta(providerId)?.defaultBaseUrl || '');
        return target !== '' && target === effectiveSavedBaseUrl();
    }
    function targetSummary(providerId, modelName, customUrl, hint) {
        if (providerId === 'codex') return '本机 Codex';
        const meta = providerMeta(providerId);
        const label = meta?.label || config.providerLabel || '自定义接口';
        const details = [];
        if (customUrl) {
            try { details.push(new URL(customUrl).host); } catch { /* 忽略未填完的地址。 */ }
        }
        if (modelName) details.push(modelName);
        if (hint) details.push(hint);
        return details.length ? `${label}（${details.join('，')}）` : label;
    }
    function disclosureText(recheck) {
        if (config.provider === 'codex') {
            return recheck
                ? '先在本机复测。仍失败时才将题目和草稿发给 OpenAI，使用本站 Codex 额度，最多一次。'
                : disclosure;
        }
        const meta = providerMeta(config.provider);
        const label = meta?.label || config.providerLabel || '自定义接口';
        let host = '';
        if (config.baseUrl) {
            try { host = new URL(config.baseUrl).host; } catch { /* 忽略无效地址。 */ }
        }
        const desc = [host, (config.model || '').trim()].filter(Boolean).join(' / ');
        const target = desc ? `${label}（${desc}）` : label;
        return recheck
            ? `先在本机复测。仍失败时才将题目和草稿发给 ${target}，使用你配置的 API 密钥，最多一次。`
            : `将题目和草稿发给 ${target}，使用你配置的 API 密钥。`;
    }
    function renderApiSummary() {
        if (settingsButton) {
            const value = config.configured
                ? (config.provider === 'codex' ? '本机 Codex' : (config.providerLabel || '自定义'))
                : '待配置';
            settingsButton.textContent = config.configured ? 'AI 接口' : 'AI 接口（待配置）';
            settingsButton.title = '当前 AI 接口：' + value;
            settingsButton.dataset.configured = config.configured ? '1' : '0';
        }
        if (!config.configured) {
            apiBar.hidden = true;
            return;
        }
        apiSummary.textContent = '接口：' + targetSummary(config.provider, config.model, config.baseUrl, config.keyHint);
        apiToggle.textContent = config.provider === 'codex' ? '切换接口' : '修改接口';
        apiBar.hidden = false;
    }
    function currentModelsForProvider(id) {
        if (fetchedModels.has(id)) return fetchedModels.get(id);
        return providerMeta(id)?.models ?? [];
    }
    function renderModelList(filterQuery = '') {
        const id = activeProvider;
        const all = currentModelsForProvider(id);
        const selected = apiModel.value.trim();
        const query = filterQuery.trim().toLowerCase();
        const items = query ? all.filter(item => item.toLowerCase().includes(query)) : all;
        modelList.replaceChildren();
        if (!all.length) {
            if (!selected) {
                const hint = node('div', '点击右上角「获取模型」拉取列表，或直接输入模型 ID。', 'assist-model-empty');
                modelList.append(hint);
            }
            return;
        }
        if (!items.length) {
            modelList.append(node('div', `未匹配到预设，保存时将直接使用「${selected}」。`, 'assist-model-empty'));
            return;
        }
        for (const item of items) {
            const row = document.createElement('button');
            row.type = 'button';
            row.className = 'assist-model-option';
            row.setAttribute('role', 'option');
            row.setAttribute('aria-selected', String(item === selected));
            row.append(node('span', item));
            if (item === selected) row.append(node('em', '已选'));
            row.onclick = () => {
                apiModel.value = item;
                renderModelList('');
            };
            modelList.append(row);
        }
    }
    function renderProtocolTabs() {
        protocolTabs.replaceChildren();
        for (const [id, label] of Object.entries(config.protocols ?? {})) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.textContent = label;
            btn.setAttribute('role', 'radio');
            btn.setAttribute('aria-checked', String(id === activeProtocol));
            btn.setAttribute('aria-pressed', String(id === activeProtocol));
            btn.onclick = () => {
                activeProtocol = id;
                paneBadge.textContent = config.protocols?.[id] || id;
                renderProtocolTabs();
            };
            protocolTabs.append(btn);
        }
    }
    function renderProviderSidebar() {
        providerList.replaceChildren();
        for (const item of config.providers ?? []) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'assist-provider-item';
            btn.setAttribute('aria-current', String(item.id === activeProvider));
            btn.append(node('span', item.label));
            if (config.configured && config.provider === item.id) {
                btn.append(node('span', '', 'assist-provider-dot'));
            }
            btn.onclick = () => selectProvider(item.id);
            providerList.append(btn);
            if (item.id === 'codex') {
                providerList.append(node('div', '', 'assist-provider-sep'));
            }
        }
    }
    function updateUrlResetVisibility() {
        const meta = providerMeta(activeProvider);
        const def = normalizeUrl(meta?.defaultBaseUrl || '');
        const cur = normalizeUrl(apiUrl.value);
        apiUrlReset.hidden = !def || !cur || cur === def;
        if (sameSavedTarget(activeProvider, apiUrl.value)) {
            apiKey.placeholder = `已保存（${config.keyHint || '已保存'}），留空沿用`;
        } else {
            apiKey.placeholder = '粘贴 API Key';
        }
    }
    function selectProvider(id) {
        activeProvider = id;
        const meta = providerMeta(id);
        const isCodex = id === 'codex';
        const isCustom = id === 'custom';
        paneTitle.textContent = meta?.label || '自定义接口';
        activeProtocol = isCustom
            ? (config.provider === 'custom' && config.protocols?.[config.protocol] ? config.protocol : 'openai')
            : (meta?.protocol || 'openai');
        paneBadge.textContent = isCodex ? '本机账号' : (config.protocols?.[activeProtocol] || activeProtocol);
        codexNote.hidden = !isCodex;
        apiForm.hidden = isCodex;
        protocolWrap.hidden = !isCustom;
        if (isCustom) renderProtocolTabs();

        if (!isCodex) {
            const defaultBase = meta?.defaultBaseUrl || '';
            apiUrl.value = config.provider === id && config.baseUrl ? config.baseUrl : defaultBase;
            apiUrl.placeholder = defaultBase || 'https://api.example.com/v1';
            apiModel.placeholder = meta?.placeholder || '选择下方模型或输入模型 ID';
            const live = fetchedModels.get(id);
            if (config.provider === id && config.model) {
                apiModel.value = config.model;
            } else if (live?.length) {
                apiModel.value = live[0];
            } else {
                apiModel.value = meta?.defaultModel || '';
            }
            apiKey.value = '';
            resetKeyVisibility();
            updateUrlResetVisibility();
            text(modelStatus, live ? `已同步 ${live.length} 个模型` : '');
            renderModelList('');
        }
        apiClear.hidden = !(config.hasKey && config.provider === id);
        if (!apiClear.hidden) apiClear.textContent = `清除 ${meta?.label || '已保存'} 密钥`;
        text(apiError, '');
        renderProviderSidebar();
    }
    async function fetchLiveModels() {
        if (fetchingModels || !configUrl || activeProvider === 'codex') return;
        const body = new FormData();
        body.set('_token', configToken);
        body.set('action', 'models');
        body.set('provider', activeProvider);
        if (activeProvider === 'custom') body.set('protocol', activeProtocol);
        body.set('base_url', apiUrl.value.trim());
        body.set('api_key', apiKey.value.trim());
        fetchingModels = true;
        fetchModelsBtn.disabled = true;
        fetchModelsBtn.textContent = '获取中…';
        text(apiError, '');
        text(modelStatus, '');
        try {
            const result = await request(configUrl, body);
            if (result.error) {
                text(apiError, result.error);
                return;
            }
            const models = Array.isArray(result.models) ? result.models : [];
            fetchedModels.set(activeProvider, models);
            text(modelStatus, `已同步 ${models.length} 个模型`);
            if (models.length && !apiModel.value.trim()) {
                apiModel.value = models[0];
            }
            renderModelList('');
        } catch {
            text(apiError, '暂时无法获取模型列表，请检查网络或直接输入模型 ID。');
        } finally {
            fetchingModels = false;
            fetchModelsBtn.disabled = false;
            fetchModelsBtn.textContent = '获取模型';
        }
    }
    async function saveApiConfig() {
        if (savingConfig || !configUrl) return false;
        const body = new FormData();
        body.set('_token', configToken);
        body.set('action', 'save');
        body.set('provider', activeProvider);
        if (activeProvider === 'custom') body.set('protocol', activeProtocol);
        if (activeProvider !== 'codex') {
            body.set('base_url', apiUrl.value.trim());
            body.set('model', apiModel.value.trim());
            body.set('api_key', apiKey.value.trim());
        }
        savingConfig = true;
        const prevSaveText = settingsSave.textContent;
        settingsSave.disabled = true;
        settingsSave.textContent = '保存中…';
        apiClear.disabled = true;
        text(apiError, '');
        try {
            const result = await request(configUrl, body);
            if (result.error) {
                text(apiError, result.error);
                return false;
            }
            config = result;
            apiKey.value = '';
            resetKeyVisibility();
            renderApiSummary();
            return true;
        } catch {
            text(apiError, '暂时无法保存 AI 接口配置，请检查网络和登录状态。');
            return false;
        } finally {
            savingConfig = false;
            settingsSave.disabled = false;
            settingsSave.textContent = prevSaveText;
            apiClear.disabled = false;
        }
    }
    async function clearApiConfig() {
        if (savingConfig || !configUrl) return;
        const label = providerMeta(config.provider)?.label || '已保存';
        if (!window.confirm(`确定清除 ${label} 的已保存密钥及配置吗？密钥清除后无法找回。`)) return;
        const body = new FormData();
        body.set('_token', configToken);
        body.set('action', 'clear');
        savingConfig = true;
        apiClear.disabled = true;
        text(apiError, '');
        try {
            const result = await request(configUrl, body);
            if (result.error) {
                text(apiError, result.error);
                return;
            }
            config = result;
            fetchedModels.clear();
            const preferred = config.provider && providerMeta(config.provider)
                ? config.provider
                : (config.canCodex ? 'codex' : (config.providers?.[0]?.id || 'openai'));
            selectProvider(preferred);
            renderApiSummary();
            text(modelStatus, '已清除已保存密钥');
        } catch {
            text(apiError, '暂时无法清除已保存密钥，请稍后重试。');
        } finally {
            savingConfig = false;
            apiClear.disabled = false;
        }
    }
    function openSettings(resume = null) {
        if (!configUrl || settingsDialog.open) return;
        pendingResume = resume;
        const preferred = config.provider && providerMeta(config.provider)
            ? config.provider
            : (config.canCodex ? 'codex' : (config.providers?.[0]?.id || 'openai'));
        selectProvider(preferred);
        settingsSave.textContent = resume ? '保存并继续' : '保存设置';
        settingsDialog.returnValue = '';
        settingsDialog.onclose = () => {
            const next = pendingResume;
            pendingResume = null;
            apiKey.value = '';
            resetKeyVisibility();
            renderApiSummary();
            if (settingsDialog.returnValue === 'saved' && next) {
                ask(next.revise);
            }
        };
        settingsDialog.showModal();
    }
    settingsClose.onclick = () => settingsDialog.close('cancel');
    apiUrl.oninput = () => {
        if (activeProvider === 'custom') fetchedModels.delete('custom');
        updateUrlResetVisibility();
    };
    apiUrlReset.onclick = () => {
        const def = providerMeta(activeProvider)?.defaultBaseUrl || '';
        apiUrl.value = def;
        updateUrlResetVisibility();
    };
    apiModel.oninput = () => renderModelList(apiModel.value);
    fetchModelsBtn.onclick = fetchLiveModels;
    apiEye.onclick = () => {
        const show = apiKey.type === 'password';
        apiKey.type = show ? 'text' : 'password';
        apiEye.textContent = show ? '隐藏' : '显示';
        apiEye.setAttribute('aria-pressed', String(show));
    };
    apiClear.onclick = clearApiConfig;
    apiForm.addEventListener('keydown', event => {
        if (event.key === 'Enter' && event.target.tagName === 'INPUT') {
            event.preventDefault();
            settingsForm.requestSubmit(settingsSave);
        }
    });
    settingsForm.addEventListener('submit', async event => {
        const submitter = event.submitter;
        if (submitter && submitter.value === 'cancel') return;
        event.preventDefault();
        if (await saveApiConfig()) {
            settingsDialog.close('saved');
        }
    });
    if (settingsButton) settingsButton.onclick = () => openSettings(null);
    const navSettings = document.querySelector('[data-assist-settings]');
    if (navSettings) {
        navSettings.addEventListener('click', event => {
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return;
            event.preventDefault();
            navSettings.closest('details')?.removeAttribute('open');
            openSettings(null);
        });
    }
    renderApiSummary();

    function ask(revise = false) {
        if (!available() || running() || confirm.open || settingsDialog.open) return;
        if (configUrl && !config.configured) {
            return openSettings({revise});
        }
        const reviewed = job;
        const wasFolded = folded;
        const input = collect();
        const choices = revise && canRevise() && selection();
        if (revise && (!choices || !matches || input !== checkedDraft)) return compareDraft();
        const retry = canRetry() && !folded;
        if (retry && dirty()) return controls();
        const repair = revise && canRepair();
        const recheck = repair && job.review.recheckFirst;
        const supplement = repair && needsMaterials();
        const generate = revise && draftOnly();
        renderApiSummary();
        apiToggle.onclick = () => {
            confirm.close('switch');
            openSettings({revise});
        };
        disclosureWrap.hidden = false;
        get('confirm-title').textContent = recheck ? '复测并按需修复？' : supplement ? '让 AI 补全并复测？'
            : repair ? '让 AI 修复并复测？' : generate ? '按所选题意生成草稿？'
            : revise ? '按建议生成修订稿？' : 'AI 检查并验题？';
        get('disclosure').textContent = disclosureText(recheck);
        get('context').textContent = repair ? '，以及上次建议、失败类型和补充要求' : '，以及上次建议、本次选择和补充要求';
        disclosureWrap.open = false;
        get('context').hidden = get('feedback').hidden = !revise;
        confirm.querySelector('[value=run]').textContent = recheck ? '开始复测' : supplement ? '补全并复测'
            : repair ? '修复并复测' : revise ? '生成并复测' : '开始验题';
        get('replace').textContent = generate ? '将替换上次建议，题面不变。' : '将替换上次建议。';
        get('replace').hidden = repair || !job.review || canRetry();
        confirm.returnValue = '';
        confirm.onclose = () => {
            if (confirm.returnValue !== 'run') return;
            if (job !== reviewed || folded !== wasFolded || collect() !== input || (revise && choices !== selection())
                || (retry && (!canRetry() || dirty()))) {
                if (canRetry() && !folded) get('fold').click();
                const error = root.querySelector('#trial-error');
                text(error, '内容已变化，未发送。请核对后重试。');
                error.scrollIntoView({block: 'nearest'});
                return;
            }
            post(revise ? 'revise' : 'start', choices);
        };
        confirm.showModal();
    }
    get('fold').onclick = () => {
        setFolded(!folded);
        compareDraft();
        updated(undefined, folded && reviewing());
    };
    panel.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !event.defaultPrevented && !folded) {
            get('fold').click();
            get('fold').focus();
        }
    });
    get('restore').onclick = () => {
        if (!available() || dirty() || stale() || !job.original) return;
        restore(job.original);
        compareDraft();
        changes.open = !canRepair();
        reveal();
    };
    restart.onclick = () => {
        if (job.state !== 'conflict') return ask(!canRetry());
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
        hasReview: reviewing, reviewing: () => reviewing() && !folded,
        blocksPrevious: () => loaded ? !!job.blockPrevious && job.version === version() : undefined,
        async checkFailure() {
            if (!writing && job.state === 'none') await refresh();
            if (canRepair() && matches && !dirty()) reveal();
        },
        cancel: () => { if (running()) post('discard'); },
    };
};

// 独立「AI 接口设置」页面（从顶栏账号菜单进入）复用同一套服务商/模型/密钥交互逻辑。
(() => {
    const page = document.getElementById('assist-settings-page');
    if (!page) return;
    const get = id => page.querySelector('#assist-' + id);
    const node = (tag, value, className = '') => {
        const el = document.createElement(tag);
        el.textContent = value;
        el.className = className;
        return el;
    };
    const text = (el, value) => {
        if (!el) return;
        el.hidden = !value;
        el.textContent = value || '';
    };
    const configUrl = page.dataset.configUrl || '';
    const configToken = page.dataset.configToken || '';
    let config = {};
    try {
        config = JSON.parse(page.querySelector('#assist-config')?.textContent || '{}') || {};
    } catch {
        config = {};
    }
    const providerList = get('provider-list');
    const paneTitle = get('pane-title');
    const paneBadge = get('pane-badge');
    const codexNote = get('codex-note');
    const apiForm = get('api-form');
    const protocolWrap = get('api-protocol-wrap');
    const protocolTabs = get('api-protocol-tabs');
    const apiUrl = get('api-url');
    const apiUrlReset = get('api-url-reset');
    const apiModel = get('api-model');
    const modelList = get('model-list');
    const modelStatus = get('model-status');
    const fetchModelsBtn = get('fetch-models');
    const apiKey = get('api-key');
    const apiEye = get('api-eye');
    const apiClear = get('api-clear');
    const apiError = get('api-error');
    const settingsForm = get('settings-form');
    const settingsSave = get('settings-save');
    const saveStatus = get('save-status');

    let activeProvider = '', activeProtocol = 'openai';
    let saving = false, fetching = false;
    const fetchedModels = new Map();

    const providerMeta = id => (config.providers ?? []).find(item => item.id === id) || null;
    const normalizeUrl = url => (url || '').trim().replace(/\/+$/, '');
    const resetKeyVisibility = () => {
        apiKey.type = 'password';
        apiEye.textContent = '显示';
        apiEye.setAttribute('aria-pressed', 'false');
    };
    const effectiveSavedBaseUrl = () => config.baseUrl
        ? normalizeUrl(config.baseUrl)
        : normalizeUrl(providerMeta(config.provider)?.defaultBaseUrl || '');
    const sameSavedTarget = (providerId, rawUrl) => {
        if (!config.hasKey || config.provider !== providerId) return false;
        const target = normalizeUrl(rawUrl) || normalizeUrl(providerMeta(providerId)?.defaultBaseUrl || '');
        return target !== '' && target === effectiveSavedBaseUrl();
    };
    const currentModelsForProvider = id => fetchedModels.has(id)
        ? fetchedModels.get(id) : (providerMeta(id)?.models ?? []);

    function renderModelList(filterQuery = '') {
        const all = currentModelsForProvider(activeProvider);
        const selected = apiModel.value.trim();
        const query = filterQuery.trim().toLowerCase();
        const items = query ? all.filter(item => item.toLowerCase().includes(query)) : all;
        modelList.replaceChildren();
        if (!all.length) {
            if (!selected) modelList.append(node('div', '点击右上角「获取模型」拉取列表，或直接输入模型 ID。', 'assist-model-empty'));
            return;
        }
        if (!items.length) {
            modelList.append(node('div', `未匹配到预设，保存时将直接使用「${selected}」。`, 'assist-model-empty'));
            return;
        }
        for (const item of items) {
            const row = document.createElement('button');
            row.type = 'button';
            row.className = 'assist-model-option';
            row.setAttribute('role', 'option');
            row.setAttribute('aria-selected', String(item === selected));
            row.append(node('span', item));
            if (item === selected) row.append(node('em', '已选'));
            row.onclick = () => {
                apiModel.value = item;
                renderModelList('');
            };
            modelList.append(row);
        }
    }
    function renderProtocolTabs() {
        protocolTabs.replaceChildren();
        for (const [id, label] of Object.entries(config.protocols ?? {})) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.textContent = label;
            btn.setAttribute('role', 'radio');
            btn.setAttribute('aria-checked', String(id === activeProtocol));
            btn.setAttribute('aria-pressed', String(id === activeProtocol));
            btn.onclick = () => {
                activeProtocol = id;
                paneBadge.textContent = config.protocols?.[id] || id;
                renderProtocolTabs();
            };
            protocolTabs.append(btn);
        }
    }
    function renderProviderSidebar() {
        providerList.replaceChildren();
        for (const item of config.providers ?? []) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'assist-provider-item';
            btn.setAttribute('aria-current', String(item.id === activeProvider));
            btn.append(node('span', item.label));
            if (config.configured && config.provider === item.id) btn.append(node('span', '', 'assist-provider-dot'));
            btn.onclick = () => selectProvider(item.id);
            providerList.append(btn);
            if (item.id === 'codex') providerList.append(node('div', '', 'assist-provider-sep'));
        }
    }
    function updateUrlResetVisibility() {
        const meta = providerMeta(activeProvider);
        const def = normalizeUrl(meta?.defaultBaseUrl || '');
        const cur = normalizeUrl(apiUrl.value);
        apiUrlReset.hidden = !def || !cur || cur === def;
        apiKey.placeholder = sameSavedTarget(activeProvider, apiUrl.value)
            ? `已保存（${config.keyHint || '已保存'}），留空沿用` : '粘贴 API Key';
    }
    function selectProvider(id) {
        activeProvider = id;
        const meta = providerMeta(id);
        const isCodex = id === 'codex';
        const isCustom = id === 'custom';
        paneTitle.textContent = meta?.label || '自定义接口';
        activeProtocol = isCustom
            ? (config.provider === 'custom' && config.protocols?.[config.protocol] ? config.protocol : 'openai')
            : (meta?.protocol || 'openai');
        paneBadge.textContent = isCodex ? '本机账号' : (config.protocols?.[activeProtocol] || activeProtocol);
        codexNote.hidden = !isCodex;
        apiForm.hidden = isCodex;
        protocolWrap.hidden = !isCustom;
        if (isCustom) renderProtocolTabs();
        if (!isCodex) {
            const defaultBase = meta?.defaultBaseUrl || '';
            apiUrl.value = config.provider === id && config.baseUrl ? config.baseUrl : defaultBase;
            apiUrl.placeholder = defaultBase || 'https://api.example.com/v1';
            apiModel.placeholder = meta?.placeholder || '选择下方模型或输入模型 ID';
            const live = fetchedModels.get(id);
            apiModel.value = config.provider === id && config.model ? config.model
                : (live?.length ? live[0] : (meta?.defaultModel || ''));
            apiKey.value = '';
            resetKeyVisibility();
            updateUrlResetVisibility();
            text(modelStatus, live ? `已同步 ${live.length} 个模型` : '');
            renderModelList('');
        }
        apiClear.hidden = !(config.hasKey && config.provider === id);
        if (!apiClear.hidden) apiClear.textContent = `清除 ${meta?.label || '已保存'} 密钥`;
        text(apiError, '');
        text(saveStatus, '');
        renderProviderSidebar();
    }
    async function postConfig(body) {
        const response = await fetch(configUrl, {
            method: 'POST', body, credentials: 'same-origin',
            headers: {Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
        });
        const data = await response.json();
        if (!response.ok && !data?.error) throw new Error();
        return data;
    }
    fetchModelsBtn.onclick = async () => {
        if (fetching || !configUrl || activeProvider === 'codex') return;
        const body = new FormData();
        body.set('_token', configToken);
        body.set('action', 'models');
        body.set('provider', activeProvider);
        if (activeProvider === 'custom') body.set('protocol', activeProtocol);
        body.set('base_url', apiUrl.value.trim());
        body.set('api_key', apiKey.value.trim());
        fetching = true;
        fetchModelsBtn.disabled = true;
        fetchModelsBtn.textContent = '获取中…';
        text(apiError, '');
        text(modelStatus, '');
        try {
            const result = await postConfig(body);
            if (result.error) return text(apiError, result.error);
            const models = Array.isArray(result.models) ? result.models : [];
            fetchedModels.set(activeProvider, models);
            text(modelStatus, `已同步 ${models.length} 个模型`);
            if (models.length && !apiModel.value.trim()) apiModel.value = models[0];
            renderModelList('');
        } catch {
            text(apiError, '暂时无法获取模型列表，请检查网络或直接输入模型 ID。');
        } finally {
            fetching = false;
            fetchModelsBtn.disabled = false;
            fetchModelsBtn.textContent = '获取模型';
        }
    };
    settingsForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (saving || !configUrl) return;
        const body = new FormData();
        body.set('_token', configToken);
        body.set('action', 'save');
        body.set('provider', activeProvider);
        if (activeProvider === 'custom') body.set('protocol', activeProtocol);
        if (activeProvider !== 'codex') {
            body.set('base_url', apiUrl.value.trim());
            body.set('model', apiModel.value.trim());
            body.set('api_key', apiKey.value.trim());
        }
        saving = true;
        const prevSaveText = settingsSave.textContent;
        settingsSave.disabled = true;
        settingsSave.textContent = '保存中…';
        apiClear.disabled = true;
        text(apiError, '');
        text(saveStatus, '');
        try {
            const result = await postConfig(body);
            if (result.error) return text(apiError, result.error);
            config = result;
            apiKey.value = '';
            resetKeyVisibility();
            updateUrlResetVisibility();
            apiClear.hidden = !(config.hasKey && config.provider === activeProvider);
            if (!apiClear.hidden) apiClear.textContent = `清除 ${providerMeta(activeProvider)?.label || '已保存'} 密钥`;
            renderProviderSidebar();
            text(saveStatus, '已保存');
        } catch {
            text(apiError, '暂时无法保存 AI 接口配置，请检查网络和登录状态。');
        } finally {
            saving = false;
            settingsSave.disabled = false;
            settingsSave.textContent = prevSaveText;
            apiClear.disabled = false;
        }
    });
    apiClear.onclick = async () => {
        if (saving || !configUrl) return;
        const label = providerMeta(config.provider)?.label || '已保存';
        if (!window.confirm(`确定清除 ${label} 的已保存密钥及配置吗？密钥清除后无法找回。`)) return;
        const body = new FormData();
        body.set('_token', configToken);
        body.set('action', 'clear');
        saving = true;
        apiClear.disabled = true;
        text(apiError, '');
        text(saveStatus, '');
        try {
            const result = await postConfig(body);
            if (result.error) return text(apiError, result.error);
            config = result;
            fetchedModels.clear();
            const preferred = config.provider && providerMeta(config.provider)
                ? config.provider
                : (config.canCodex ? 'codex' : (config.providers?.[0]?.id || 'openai'));
            selectProvider(preferred);
            text(saveStatus, '已清除');
        } catch {
            text(apiError, '暂时无法清除已保存密钥，请稍后重试。');
        } finally {
            saving = false;
            apiClear.disabled = false;
        }
    };
    apiUrl.oninput = () => {
        if (activeProvider === 'custom') fetchedModels.delete('custom');
        text(saveStatus, '');
        updateUrlResetVisibility();
    };
    apiUrlReset.onclick = () => {
        apiUrl.value = providerMeta(activeProvider)?.defaultBaseUrl || '';
        text(saveStatus, '');
        updateUrlResetVisibility();
    };
    apiModel.oninput = () => {
        text(saveStatus, '');
        renderModelList(apiModel.value);
    };
    apiKey.oninput = () => text(saveStatus, '');
    apiEye.onclick = () => {
        const show = apiKey.type === 'password';
        apiKey.type = show ? 'text' : 'password';
        apiEye.textContent = show ? '隐藏' : '显示';
        apiEye.setAttribute('aria-pressed', String(show));
    };
    apiForm.addEventListener('keydown', event => {
        if (event.key === 'Enter' && event.target.tagName === 'INPUT') {
            event.preventDefault();
            settingsForm.requestSubmit(settingsSave);
        }
    });

    const initial = config.provider && providerMeta(config.provider)
        ? config.provider
        : (config.canCodex ? 'codex' : (config.providers?.[0]?.id || 'openai'));
    selectProvider(initial);
})();
