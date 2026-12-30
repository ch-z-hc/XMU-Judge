(() => {
    'use strict';
    const root = document.getElementById('trial');
    const get = id => document.getElementById('trial-' + id);
    const all = selector => [...root.querySelectorAll(selector)];
    const src = role => root.querySelector('[data-source="' + role + '"]');
    const node = (tag, value, className = '') => {
        const el = document.createElement(tag);
        el.textContent = value;
        el.className = className;
        return el;
    };
    const url = (name, value) => {
        const target = new URL(root.dataset.url, location.href);
        target.searchParams.set(name, value);
        return target.pathname + target.search;
    };
    const error = message => {
        get('error').hidden = !message;
        get('error').textContent = message;
    };
    const fields = get('fields');
    const actions = root.querySelector('.trial-actions');
    const runGroup = actions.querySelector(':scope > div');
    const run = get('run');
    const append = get('append');
    const officialChecker = root.dataset.officialChecker === '1';
    const requestId = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');
    const badge = get('state');
    const labels = JSON.parse(badge.dataset.labels);
    let samples = Number(root.dataset.samples);
    const tests = Number(root.dataset.tests);
    const timeLimit = Number(root.dataset.timelimit || 0);
    let linked = root.dataset.linked === '1';
    const editors = new Map();
    const languages = {cpp: 'cpp', cpp23: 'cpp', py3: 'python'};
    const roles = {AC: '正解', WA: '错解', TLE: '慢解'};
    let job = JSON.parse(get('job').textContent);
    let draft = job.draft ?? {};
    let checker, removedChecker;
    let last, saved, poll, verify, recheck, assist, reviewWarning, preparing;
    let currentLint = [];
    let pending = false;
    let dirty = false;
    let sampleDirty = false;
    let conflict = false;
    const busy = () => ['running', 'queued'].includes(job.state);
    const checking = () => assist?.running() || assist?.writing();
    const completed = () => ['ready', 'applied'].includes(job.state);
    const blocked = () => completed() && (checking() || (assist?.blocksPrevious() ?? !!job.blockPrevious));
    const current = () => last && !dirty && !sampleDirty && !conflict && !job.stale && !blocked() && last.version === job.version;
    const valid = () => current() && completed();
    const canAppend = () => current() && job.state === 'ready' && !checker
        && job.append?.count > 0 && !!job.append.approval && !job.append.reason;

    // 折叠时保留模型和光标，首次展开再挂载。加载失败或正在输入时沿用原生文本框。
    const editorReady = window.xmuLoadEditor(root).then(() => true, () => false);
    let tabModeSet = false;
    const code = block => editors.get(block)?.getValue() ?? block.querySelector('.trial-fallback').value;
    function resizeText(input, minRows = 3, maxRows = 12) {
        if (!input) return;
        const lines = input.value ? input.value.split('\n').length : 1;
        input.rows = Math.max(minRows, Math.min(maxRows, lines));
    }
    function fitCode(block) {
        const box = block?.querySelector('.trial-code');
        if (!box) return;
        const editor = editors.get(block);
        const model = editor?.getModel();
        const value = model ? model.getValueLength() : code(block);
        const lines = value ? (model?.getLineCount() ?? code(block).split('\n').length) : 1;
        const isSolution = block.dataset.source === 'solution';
        const minLines = isSolution ? 12 : 10;
        const capLines = isSolution ? 32 : 26;
        const toggle = block.querySelector('[data-expand]');
        const canExpand = lines > capLines;
        if (!canExpand) delete block.dataset.expanded;
        const expanded = canExpand && block.dataset.expanded === '1';
        if (toggle) {
            toggle.hidden = !canExpand;
            toggle.textContent = expanded ? '收起高度' : '展开全部';
            toggle.setAttribute('aria-expanded', String(expanded));
        }
        const shown = expanded ? Math.min(lines, 160) : Math.max(minLines, Math.min(lines, capLines));
        box.style.height = (shown * 22 + 16) + 'px';
        editor?.layout();
    }
    function describe(block) {
        const lang = block.querySelector('[data-language]');
        const editor = editors.get(block);
        const model = editor?.getModel();
        const value = model ? model.getValueLength() : code(block);
        const state = block.querySelector('[data-code-state]');
        if (block.dataset.source !== 'generator') {
            state.textContent = value ? (model?.getLineCount() ?? value.split('\n').length) + ' 行' : '';
        }
        const language = block.querySelector('[data-lang-name]');
        if (language) language.textContent = value ? lang.selectedOptions[0].textContent : '';
        fitCode(block);
    }
    async function mount(block) {
        if (!(await editorReady) || block.matches('details:not([open])') || fields.hidden || !block.isConnected) return;
        const fallback = block.querySelector('.trial-fallback');
        if (editors.has(block)) return editors.get(block).layout();
        if (document.activeElement === fallback) return;
        const target = block.querySelector('.editor');
        target.hidden = false;
        try {
            const lang = block.querySelector('[data-language]').value;
            const editor = window.createCodeEditor(target, languages[lang], fallback.value);
            if (!tabModeSet) {
                // Monaco 0.16 的 Tab 行为由所有编辑器共享。保留 Ctrl+M 手动切换。
                if (!editor.getConfiguration().tabFocusMode) editor.trigger('trial', 'editor.action.toggleTabFocusMode');
                tabModeSet = true;
            }
            editor.updateOptions({ariaLabel: fallback.getAttribute('aria-label'), minimap: {enabled: false},
                lineNumbersMinChars: 3, lineDecorationsWidth: 6,
                readOnly: fields.disabled, scrollBeyondLastLine: false, renderLineHighlight: 'none',
                scrollbar: {alwaysConsumeMouseWheel: false, verticalScrollbarSize: 8, horizontalScrollbarSize: 8}});
            const box = target.parentElement;
            box.onmousedown = event => {
                if (event.target === box) {
                    event.preventDefault();
                    editor.focus();
                }
            };
            editors.set(block, editor);
            fallback.hidden = true;
            fitCode(block);
            editor.onDidChangeModelContent(() => { describe(block); changed(); });
        } catch {
            target.hidden = true;
            fallback.hidden = false;
        }
    }
    function focusCode(block) {
        if (block.matches('details')) block.open = true;
        mount(block);
        requestAnimationFrame(() => {
            block.querySelector('.trial-code').scrollIntoView({block: 'nearest'});
            (editors.get(block) ?? block.querySelector('.trial-fallback')).focus();
        });
    }
    function disposeEditor(block) {
        const editor = editors.get(block);
        if (!editor) return;
        const model = editor.getModel();
        editor.dispose();
        model?.dispose();
        editors.delete(block);
    }
    function setup(block, value = {}) {
        const lang = block.querySelector('[data-language]');
        const fallback = block.querySelector('.trial-fallback');
        const expected = block.querySelector('[data-expected]');
        lang.value = value.lang ?? 'cpp';
        fallback.value = value.code ?? '';
        describe(block);
        if (expected) expected.value = value.expected ?? 'wa';
        fallback.addEventListener('input', () => describe(block));
        fallback.addEventListener('blur', () => mount(block));
        lang.addEventListener('change', () => {
            const editor = editors.get(block);
            if (editor) monaco.editor.setModelLanguage(editor.getModel(), languages[lang.value]);
            describe(block);
        });
        block.addEventListener('toggle', () => { fitCode(block); mount(block); });
        const expandBtn = block.querySelector('[data-expand]');
        if (expandBtn) {
            expandBtn.onclick = () => {
                block.dataset.expanded = block.dataset.expanded === '1' ? '0' : '1';
                fitCode(block);
            };
        }
        const file = block.querySelector('[type=file]');
        block.querySelector('[data-load]').onclick = () => file.click();
        file.addEventListener('change', async () => {
            const selected = file.files[0];
            file.value = '';
            if (!selected) return;
            if (selected.size > 131072) return error('每份源码最多 128 KiB。');
            try {
                const value = new TextDecoder('utf-8', {fatal: true}).decode(await selected.arrayBuffer());
                if (fields.disabled || !block.isConnected) return;
                if (code(block) && !confirm('用文件内容替换这份代码吗？')) return;
                if (/\.py$/i.test(selected.name)) lang.value = 'py3';
                else if (/\.(cpp|cc|cxx)$/i.test(selected.name) && lang.value === 'py3') lang.value = 'cpp';
                lang.dispatchEvent(new Event('change'));
                if (editors.has(block)) editors.get(block).setValue(value);
                else fallback.value = value;
                describe(block);
                changed();
                error('');
            } catch {
                error('无法读取源码，请选择 UTF-8 文本文件。');
            }
        });
    }

    function showSamples(open) {
        get('preview').hidden = !open;
        get('toggle-samples').setAttribute('aria-expanded', String(open));
    }
    function focusSample(index, field) {
        showSamples(true);
        const pair = get('preview').children[index - 1];
        const target = pair?.querySelectorAll('textarea')[field === 'output' ? 1 : 0];
        if (!target) return get('toggle-samples').focus();
        target.focus({preventScroll: true});
        target.select();
        target.scrollIntoView({block: 'center'});
    }
    function sampleError(message) {
        const alert = get('sample-error');
        alert.hidden = !message;
        alert.textContent = message;
        if (message) alert.scrollIntoView({block: 'nearest'});
    }
    function setupSamples() {
        const form = get('samples');
        const preview = get('preview');
        const toggle = get('toggle-samples');
        const addButton = get('add-sample');
        const pairs = () => [...preview.querySelectorAll('[data-sample-pair]')];
        const original = pairs();
        const dialog = get('sample-confirm');
        function resize(input) {
            input.rows = Math.max(2, input.value.split('\n', 8).length);
        }
        function checkChanges(rows) {
            sampleError('');
            // 展开空列表会提供一个输入框。和保存时一样，忽略尚未填写的新增行。
            rows = rows.filter(row => original.includes(row)
                || [...row.querySelectorAll('textarea')].some(area => area.value.trim()));
            toggle.querySelector('span').textContent = rows.length + ' 组';
            const modified = rows.length !== original.length || rows.some((row, index) => row !== original[index]
                || [...row.querySelectorAll('textarea')].some(area => area.value !== area.defaultValue));
            if (sampleDirty === modified) return;
            sampleDirty = modified;
            get('sample-actions').hidden = !modified;
            controls();
        }
        function update() {
            const rows = pairs();
            rows.forEach((row, index) => {
                const title = '样例 ' + (index + 1);
                row.querySelectorAll('textarea').forEach((area, col) => {
                    const name = col ? '输出' : '输入';
                    area.setAttribute('aria-label', title + ' ' + name);
                    area.previousElementSibling.textContent = rows.length > 1 ? name + ' ' + (index + 1) : name;
                    resize(area);
                });
                const remove = row.querySelector('[data-sample-remove]');
                if (remove) {
                    remove.hidden = false;
                    remove.setAttribute('aria-label', '移除' + title);
                }
            });
            if (!addButton) return;
            addButton.hidden = rows.length >= 100;
            checkChanges(rows);
        }
        toggle.onclick = () => {
            if (preview.hidden && addButton && !preview.childElementCount && !sampleDirty) return addButton.click();
            showSamples(preview.hidden);
        };
        update();
        if (!addButton) return;
        addButton.onclick = () => {
            preview.append(get('sample-template').content.cloneNode(true));
            update();
            focusSample(pairs().length, 'input');
        };
        preview.onclick = event => {
            const remove = event.target.closest('[data-sample-remove]');
            if (!remove) return;
            const row = remove.closest('[data-sample-pair]');
            const next = row.nextElementSibling ?? row.previousElementSibling;
            row.remove();
            update();
            (next?.querySelector('[data-sample-remove]') ?? addButton).focus();
        };
        preview.oninput = event => {
            resize(event.target);
            checkChanges(pairs());
        };
        get('cancel-samples').onclick = () => {
            preview.replaceChildren(...original);
            form.reset();
            update();
            if (!original.length) showSamples(false);
            toggle.focus();
        };
        form.onsubmit = event => {
            event.preventDefault();
            if (pending || !sampleDirty || conflict || busy() || checking() || verify || dialog.open) return;
            const removed = original.filter(row => !row.isConnected ||
                [...row.querySelectorAll('textarea')].every(area => !area.value.trim())
                && [...row.querySelectorAll('textarea')].some(area => area.defaultValue.trim())).length;
            if (!removed && dialog.dataset.impact !== '1') return saveSamples();
            const note = dialog.querySelector('[data-sample-removals]');
            note.hidden = !removed;
            note.textContent = '将移除 ' + removed + ' 组公开样例。';
            dialog.returnValue = '';
            dialog.showModal();
        };
        dialog.onclose = () => { if (dialog.returnValue === 'save') saveSamples(); };
    }

    async function saveSamples() {
        if (pending || !sampleDirty || conflict || busy() || checking() || verify) return;
        const form = get('samples');
        const body = new FormData(form);
        body.set('action', 'samples');
        body.set('confirm', 'yes');
        body.set('_token', root.dataset.token);
        body.set('revision', form.dataset.revision);
        body.set('version', job.version);
        body.set('impact', root.dataset.impact);
        body.set('fingerprint', root.dataset.fingerprint);
        body.set('count', body.getAll('sample_input[]').length);
        pending = true;
        controls();
        sampleError('');
        let result;
        try {
            result = await request(root.dataset.url, {method: 'POST', body});
            if (result.error) {
                await checkVersion();
                sampleError(result.error);
                const number = /样例 (\d+)/.exec(result.error);
                if (number) {
                    const index = Number(number[1]);
                    const areas = get('preview').children[index - 1]?.querySelectorAll('textarea');
                    const missingOutput = areas?.[0].value.trim() && !areas[1].value.trim();
                    requestAnimationFrame(() => focusSample(index, missingOutput ? 'output' : 'input'));
                }
                return;
            }
            const response = await fetch(root.dataset.url, {cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(15000)});
            if (!response.ok) throw new Error();
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const fresh = page.getElementById('trial');
            const state = JSON.parse(page.getElementById('trial-job').textContent);
            if (fresh.dataset.fingerprint !== result.fingerprint || state.version !== result.version
                || fresh.dataset.impact !== root.dataset.impact) throw new Error();
            updateSamples(fresh, state);
        } catch {
            conflict = true;
            sampleError(result ? '样例已保存，页面内容已变化，请保留修改后刷新。' : '未能确认样例是否保存，请保留修改后刷新。');
        } finally {
            pending = false;
            controls();
            if (!sampleDirty) {
                get('toggle-samples').focus();
                root.dispatchEvent(new Event('trial-samples-saved'));
            }
        }
    }
    function updateSamples(fresh, state) {
        // 只替换与样例有关的控件，保留当前代码、光标、生成参数及手填数据。
        const local = JSON.parse(collect());
        const baseline = JSON.parse(saved);
        const relinked = state.version !== job.version;
        job = state;
        draft = job.draft ?? {};
        Object.assign(root.dataset, fresh.dataset);
        samples = Number(root.dataset.samples);
        linked = root.dataset.linked === '1';
        for (const selector of ['#trial-data > header', '#trial-samples', '#trial-sample-confirm']) {
            const replacement = fresh.querySelector(selector);
            if (replacement) root.querySelector(selector).replaceWith(replacement);
        }
        get('release')?.remove();
        get('confirm')?.remove();
        const release = fresh.querySelector('#trial-release');
        if (release) append.before(release);
        const dialog = fresh.querySelector('#trial-confirm');
        if (dialog) root.append(dialog);
        setupApply();
        const keep = get('keep');
        const validKeep = value => {
            if (!keep) return (tests || samples) ? 'all' : 'none';
            return [...keep.options].some(option => option.value === value) ? value : 'all';
        };
        if (keep) keep.value = validKeep(local.keep);
        baseline.keep = validKeep(baseline.keep);
        baseline.base = baseline.keep === 'previous' ? draft.base : undefined;
        if (relinked) {
            // 旧题首次关联时，服务端会清理草稿里已写入题面的样例副本。
            if (JSON.stringify(local.manual) === JSON.stringify(baseline.manual)) {
                get('manual').replaceChildren();
                for (const pair of draft.manual) add('manual', pair);
                if (get('inputs').open) openManual();
                numberBlocks();
            }
            baseline.manual = draft.manual;
        }
        saved = serialize(baseline);
        dirty = collect() !== saved;
        sampleDirty = false;
        setupSamples();
        showSamples(!!get('preview').childElementCount);
        renderLint(job.initialLint ?? job.report?.lint ?? []);
    }

    function openManual() {
        const inputs = get('inputs');
        if (!inputs.open) inputs.open = true;
        if (!get('manual').childElementCount) {
            add('manual');
            numberBlocks();
        }
    }
    const legacySample = block => block.dataset.sample === '1';
    function numberBlocks() {
        const trials = all('[data-source=trial]');
        const pairs = all('.trial-pair');
        root.querySelector('[data-add=trial]').hidden = trials.length >= 5;
        root.querySelector('[data-add=validator]').hidden = !!src('validator');
        root.querySelector('[data-add=manual]').hidden = pairs.length >= 100;
        trials.forEach((block, i) => {
            const select = block.querySelector('[data-expected]');
            const name = roles[select.value.toUpperCase()] + ' ' + (i + 1);
            block.querySelector('[data-name]').textContent = name;
            select.setAttribute('aria-label', '对拍程序 ' + (i + 1) + ' 预期结果');
            block.querySelector('[data-language]').setAttribute('aria-label', name + ' 语言');
            block.querySelector('.trial-fallback').setAttribute('aria-label', name + ' 代码');
            editors.get(block)?.updateOptions({ariaLabel: name + ' 代码'});
            block.querySelector('[data-load]').setAttribute('aria-label', '导入' + name);
            block.querySelector('[data-remove]').setAttribute('aria-label', '移除' + name);
        });
        pairs.forEach((block, i) => {
            const name = '手填数据 ' + (i + 1) + (legacySample(block) ? '（公开样例草稿）' : '');
            block.querySelector('[data-name]').textContent = name;
            block.querySelector('[data-remove]').setAttribute('aria-label', '移除' + name);
        });
    }
    function add(kind, value = {}, focus = false) {
        const block = get(kind + '-template').content.firstElementChild.cloneNode(true);
        const manual = kind === 'manual';
        get(manual ? 'manual' : 'extra').append(block);
        if (manual) {
            const [input, output] = block.querySelectorAll('textarea');
            input.value = value.input ?? '';
            output.value = value.output ?? '';
            resizeText(input, 3, 12);
            resizeText(output, 3, 12);
            if (value.sample === true) block.dataset.sample = '1';
        } else {
            setup(block, value);
        }
        block.querySelector('[data-remove]').onclick = () => {
            const filled = manual ? [...block.querySelectorAll('textarea')].some(t => t.value) : code(block);
            if (filled && !confirm('移除这一项及其内容吗？')) return;
            disposeEditor(block);
            block.remove();
            numberBlocks();
            changed();
            if (manual && !get('manual').childElementCount) {
                get('inputs').open = false;
                get('inputs').querySelector('summary').focus();
            } else {
                root.querySelector('[data-add="' + kind + '"]').focus();
            }
        };
        if (focus) {
            numberBlocks();
            changed();
            if (manual) block.querySelector('textarea').focus();
            else focusCode(block);
        }
    }
    // 空白行不会随草稿提交，回到错误点时也按同一规则找对应输入框。
    function manualRows() {
        return all('.trial-pair').filter(block => legacySample(block) ||
            [...block.querySelectorAll('textarea')].some(input => input.value));
    }
    function manualData() {
        return manualRows().map(block => {
            const [input, output] = block.querySelectorAll('textarea');
            return {input: input.value, output: output.value, sample: legacySample(block)};
        });
    }
    function showChecker(value, removed) {
        checker = value;
        removedChecker = removed;
        const panel = get('checker');
        panel.hidden = !checker;
        panel.open = !!checker && officialChecker;
        get('undo-checker').hidden = !removedChecker;
        get('checker-code').textContent = checker?.code ?? '';
        const tests = get('checker-tests');
        tests.replaceChildren();
        if (!checker) return;
        get('checker-info').textContent = 'C++17　' + checker.tests.length + ' 组自测';
        for (const [index, test] of checker.tests.entries()) {
            const item = node('details');
            item.append(node('summary', '自测 ' + (index + 1)), node('p', test.reason));
            for (const [key, name] of Object.entries({input: '输入', answer: '参考答案', alternative: '另一种合法输出', wrong: '应拒绝的输出'})) {
                const pre = node('pre', test[key]);
                pre.tabIndex = 0;
                pre.setAttribute('aria-label', name);
                item.append(node('strong', name), pre);
            }
            tests.append(item);
        }
    }
    get('remove-checker').onclick = () => {
        if (!checker || !confirm('移除草稿判题器及其自测？下次验题时保存。')) return;
        showChecker(undefined, checker);
        changed();
        controls();
        get('undo-checker').focus();
    };
    get('undo-checker').onclick = () => {
        showChecker(removedChecker);
        changed();
        controls();
        get('checker').querySelector('summary').focus();
    };
    function serialize({solution, generator, validator, seeds, keep, base, trials, manual, checker}) {
        return JSON.stringify({solution, generator, validator, seeds, keep, base, trials, manual, checker});
    }
    function collect() {
        const program = block => ({
            lang: block?.querySelector('[data-language]').value ?? 'cpp', code: block ? code(block) : '',
        });
        const keep = get('keep')?.value ?? ((tests || samples) ? 'all' : 'none');
        return serialize({
            solution: program(src('solution')), generator: program(src('generator')),
            validator: program(src('validator')), seeds: get('seeds').value, keep,
            base: keep === 'previous' ? draft.base : undefined,
            trials: all('[data-source=trial]').map(block => ({
                ...program(block), expected: block.querySelector('[data-expected]').value,
            })),
            manual: manualData(), checker,
        });
    }

    function counts() {
        const kept = get('keep')?.selectedOptions[0].dataset;
        const oldSamples = Number(kept?.samples ?? samples);
        const oldTests = Number(kept?.tests ?? tests);
        const manual = manualData();
        const addedSamples = manual.filter(row => row.sample).length;
        const seeds = get('seeds').value.split('\n').filter(line => line.trim()).length;
        const generator = !!code(src('generator')).trim();
        const generated = generator ? Math.max(seeds, 1) : 0;
        const sampleCount = oldSamples + addedSamples;
        const testCount = oldTests + manual.length - addedSamples + generated;
        const added = manual.length + generated;
        const limit = Math.max(100, oldSamples + oldTests);
        const remaining = kept?.tests === '' ? 0 : Math.max(0, 100 - testCount - sampleCount);
        get('manual-count').textContent = manual.length ? manual.length + ' 组' : '';
        src('generator').querySelector('[data-code-state]').textContent = generated
            ? generated + ' 个正式点' : seeds ? '待补代码' : '';
        const summary = get('data-summary');
        summary.hidden = !dirty || !added || kept?.tests === '';
        summary.textContent = '本次验题含 ' + sampleCount + ' 组样例、' + testCount + ' 个正式点。';
        const warning = get('data-warning');
        warning.textContent = kept?.tests === '' ? '上次沿用的数据已变化，请重新选择范围。'
            : sampleCount + testCount > limit ? '样例和正式点合计不能超过 ' + limit + ' 组。'
            : !generator && seeds > remaining ? '生成参数有 ' + seeds + ' 组，只能再加 ' + remaining + ' 个测试点。'
            : get('keep')?.value === 'all' && added && (job.state === 'applied' || draft.base)
                ? '若原有数据已包含本次手填或生成的测试点，请调整沿用范围，避免重复。' : '';
        warning.hidden = !warning.textContent;
    }

    function renderLint(items) {
        currentLint = items ?? [];
        const area = get('issues');
        if (!currentLint.length) {
            area.replaceChildren();
            area.hidden = true;
            return;
        }
        const details = document.createElement('details');
        details.open = location.hash === '#trial-issues' || !!area.querySelector('details[open]');
        const list = document.createElement('ul');
        for (const item of currentLint) list.append(node('li', item));
        details.append(node('summary', '题面检查（' + currentLint.length + ' 项）'), list);
        area.replaceChildren(details);
        area.hidden = root.classList.contains('trial-has-checklist');
    }

    // 一个测试点和它的详情共用 tbody，筛选时保留各点的展开状态。
    function renderRow(body, row, programs, expandFailure) {
        const tr = body.insertRow();
        if (row.sample) tr.classList.add('trial-row-sample');
        const toggle = node('button', row.label, 'trial-link');
        toggle.type = 'button';
        const heading = node('th', '');
        heading.scope = 'row';
        heading.append(toggle);
        tr.append(heading);
        const extra = body.insertRow();
        extra.id = 'trial-detail-' + extra.rowIndex;
        toggle.setAttribute('aria-controls', extra.id);
        const cell = extra.insertCell();
        cell.colSpan = programs.length + 1;
        const detail = node('div', '', 'trial-detail');
        cell.append(detail);
        const io = node('div', '', 'trial-io');
        for (const [label, value] of [['输入', row.input], ['答案', row.output]]) {
            const box = node('div', '', 'trial-io-box');
            box.append(node('strong', label), node('pre', value));
            io.append(box);
        }
        detail.append(io);
        const usage = node('div', '', 'trial-usage');
        let rowFailed = false;
        let rowHit = false;
        row.results.forEach((result, i) => {
            const {name, expected} = programs[i];
            const verdict = result.verdict;
            const td = tr.insertCell();
            const hit = verdict === expected;
            const good = hit && (!row.sample || expected === 'AC');
            const bad = !hit && verdict !== 'AC' && (!row.sample || expected === 'AC');
            const expectedHit = hit && expected !== 'AC' && !row.sample;
            if (bad) rowFailed = true;
            if (expectedHit) rowHit = true;
            const wrap = node('div', '', 'trial-cell');
            const tone = good ? (expectedHit ? 'trial-pass trial-hit' : 'trial-pass') : bad ? 'trial-fail' : 'trial-neutral';
            wrap.append(node('span', verdict, 'trial-verdict-badge ' + tone));
            if (hit && expected !== 'AC') wrap.append(node('small', row.sample ? '样例不计入' : '符合预期'));
            wrap.append(node('span', result.ms + ' ms', 'trial-stat'));
            td.append(wrap);
            const stat = result.ms + ' ms · ' + result.kb + ' KiB';
            td.title = stat;
            usage.append(node('span', name + ' ' + result.ms + ' ms / ' + result.kb + ' KiB'));
            if (result.detail || result.difference) {
                const extraBox = node('div', '', 'trial-detail-extra');
                extraBox.append(node('strong', name + (verdict === 'WA' ? ' 的实际输出' : ' 的错误信息')));
                if (result.difference) extraBox.append(node('p', result.difference));
                if (result.detail) extraBox.append(node('pre', result.detail));
                detail.append(extraBox);
            }
        });
        if (rowFailed) tr.classList.add('trial-row-fail');
        else if (rowHit) tr.classList.add('trial-row-hit');
        detail.append(usage);
        function expand(open) {
            extra.hidden = !open;
            toggle.setAttribute('aria-expanded', String(open));
        }
        expand(expandFailure && rowFailed);
        toggle.onclick = () => {
            expand(extra.hidden);
            if (!extra.hidden) extra.scrollIntoView({block: 'nearest', inline: 'nearest'});
        };
        return rowFailed;
    }

    const filter = get('filter').querySelector('input');
    filter.onchange = () => {
        for (const group of get('table').tBodies) {
            group.hidden = filter.checked && !group.querySelector('.trial-row-fail');
        }
        get('table').parentElement.scrollTo(0, 0);
    };

    function formatMem(kb) {
        if (!Number.isFinite(kb) || kb <= 0) return '—';
        return kb >= 1024 ? (kb / 1024).toFixed(1) + ' MiB' : kb + ' KiB';
    }

    function openPointRow(rowIndex) {
        const points = get('points');
        if (points) points.open = true;
        if (filter.checked) {
            filter.checked = false;
            filter.onchange();
        }
        const body = get('table').tBodies[rowIndex];
        const toggle = body?.querySelector('th[scope="row"] button');
        if (!toggle) return;
        if (toggle.getAttribute('aria-expanded') !== 'true') toggle.click();
        toggle.scrollIntoView({block: 'center', behavior: 'smooth'});
    }

    function renderSummary(programs, rows, bounds) {
        const host = get('summary');
        if (!host) return;
        host.replaceChildren();
        const list = document.createElement('ul');
        list.className = 'trial-checklist';
        list.setAttribute('aria-label', '验题清单');

        const addRow = (status, name, expectTag, statusNodes, metricsParts = []) => {
            const li = document.createElement('li');
            li.className = 'trial-check-item';
            li.dataset.status = status;
            const icon = node('span', '', 'trial-check-icon');
            icon.setAttribute('aria-hidden', 'true');
            const nameWrap = node('span', '', 'trial-check-name');
            nameWrap.append(node('strong', name));
            if (expectTag) nameWrap.append(node('span', expectTag, 'trial-check-expect'));
            const statusWrap = node('span', '', 'trial-check-status');
            for (const part of statusNodes) statusWrap.append(part);
            li.append(icon, nameWrap, statusWrap);
            if (metricsParts.length) {
                const metrics = node('span', '', 'trial-check-metrics');
                for (const part of metricsParts) metrics.append(node('span', part));
                li.append(metrics);
            }
            list.append(li);
            return li;
        };

        // 1. 题面检查
        const lintItems = currentLint ?? [];
        if (!lintItems.length) {
            addRow('pass', '题面检查', '', [node('span', '通过', 'trial-check-ok')]);
        } else {
            const details = document.createElement('details');
            details.className = 'trial-check-lint';
            details.append(node('summary', lintItems.length + ' 项提醒'));
            const ul = document.createElement('ul');
            for (const item of lintItems) ul.append(node('li', item));
            details.append(ul);
            addRow('warn', '题面检查', '', [details]);
        }

        // 2. 各程序检查结果
        const officialRows = rows.map((row, idx) => ({row, idx})).filter(({row}) => !row.sample);
        programs.forEach(({name, expected}, i) => {
            const results = rows.map(r => r.results[i]).filter(Boolean);
            const maxMs = results.length ? Math.max(...results.map(r => Number(r.ms) || 0)) : null;
            const maxKb = results.length ? Math.max(...results.map(r => Number(r.kb) || 0)) : null;
            const parts = [];
            let status = 'pass';

            if (expected === 'AC') {
                const failIdx = rows.findIndex(r => r.results[i]?.verdict !== 'AC');
                if (failIdx < 0) {
                    parts.push(node('span', rows.length + '/' + rows.length + ' 通过', 'trial-check-ok'));
                } else {
                    status = 'fail';
                    const failRow = rows[failIdx];
                    const failVerdict = failRow.results[i]?.verdict ?? 'FAIL';
                    const jump = node('button', failRow.label, 'trial-link trial-sum-jump');
                    jump.type = 'button';
                    jump.onclick = () => openPointRow(failIdx);
                    parts.push(jump, node('span', ' ' + failVerdict, 'trial-check-err'));
                }
            } else {
                const hits = officialRows.filter(({row}) => row.results[i]?.verdict === expected);
                const badSample = rows.findIndex(r => r.sample && r.results[i]?.verdict !== 'AC' && r.results[i]?.verdict !== expected);
                if (hits.length) {
                    const label = hits.length === 1
                        ? '命中 ' + expected
                        : '命中 ' + hits.length + '/' + officialRows.length + ' 正式点';
                    const jump = node('button', hits[0].row.label, 'trial-link trial-sum-jump');
                    jump.type = 'button';
                    jump.onclick = () => openPointRow(hits[0].idx);
                    parts.push(node('span', label, 'trial-check-ok'), document.createTextNode(' '), jump);
                } else {
                    status = 'fail';
                    const allAC = officialRows.every(({row}) => row.results[i]?.verdict === 'AC');
                    const text = allAC ? '全部通过（未命中 ' + expected + '）' : '未命中 ' + expected;
                    parts.push(node('span', text, 'trial-check-err'));
                    if (badSample >= 0) {
                        const jump = node('button', rows[badSample].label, 'trial-link trial-sum-jump');
                        jump.type = 'button';
                        jump.onclick = () => openPointRow(badSample);
                        parts.push(document.createTextNode(' '), jump);
                    }
                }
            }

            const metricsParts = [];
            if (maxMs !== null) metricsParts.push(maxMs + ' ms');
            const mem = formatMem(maxKb);
            if (mem !== '—') metricsParts.push(mem);
            const rowEl = addRow(status, name, i ? '预期 ' + expected : '', parts, metricsParts);
            if (expected === 'AC' && timeLimit > 0 && maxMs !== null && maxMs >= timeLimit * 0.5) {
                rowEl.querySelector('.trial-check-metrics')?.classList.add(maxMs >= timeLimit ? 'trial-check-err' : 'trial-check-warn');
            }
        });

        // 3. 边界覆盖（仅未覆盖全时提示）
        if (bounds?.variables > 0 && (bounds.min < bounds.variables || bounds.max < bounds.variables)) {
            addRow('warn', '边界覆盖', '', [
                node('span', '下界 ' + bounds.min + '/' + bounds.variables + '   上界 ' + bounds.max + '/' + bounds.variables, 'trial-check-warn'),
            ]);
        }

        host.append(list);
        host.hidden = false;
    }

    function renderResult() {
        const {state, report, message} = last;
        const table = get('table');
        const verdict = get('verdict');
        const summary = get('summary');
        const points = get('points');
        table.replaceChildren();
        verdict.replaceChildren();
        if (summary) {
            summary.replaceChildren();
            summary.hidden = true;
        }
        filter.checked = false;
        get('filter').hidden = true;
        get('report').hidden = false;
        const hasRows = !!report?.rows?.length;
        if (points) {
            points.hidden = !hasRows;
            points.open = state === 'failed';
        }
        const pointFailure = state === 'failed' && report?.rows?.length === 1 && report.rows[0].results[0]?.verdict !== 'AC';
        if (state === 'failed' && (pointFailure || !report?.issues?.length || !hasRows)) {
            verdict.append(node('pre', message, 'trial-fail'));
        }
        if (!hasRows) return;
        const programs = report.programs.map((title, i) => {
            const expected = report.expected?.[i] ?? title.match(/预期\s*(AC|WA|TLE)/)?.[1] ?? 'AC';
            const name = i ? roles[expected] + ' ' + i : '标程';
            return {name, expected};
        });
        table.style.setProperty('--cols', String(programs.length));
        table.dataset.wide = programs.length > 5 ? '1' : '0';
        const header = table.createTHead().insertRow();
        header.append(node('th', '测试点'));
        const official = report.rows.filter(row => !row.sample);
        last.tests = official.length;
        last.samples = report.rows.length - last.tests;
        if (!pointFailure) renderSummary(programs, report.rows, report.bounds);
        if (get('points-summary')) {
            const parts = [];
            if (last.samples) parts.push(last.samples + ' 组样例');
            if (last.tests) parts.push(last.tests + ' 个正式点');
            get('points-summary').textContent = '逐点明细（' + (parts.join('、') || report.rows.length + ' 组') + '）';
        }
        // 已有清单时，不再重复在 verdict 堆叠通过文案或边界行。
        programs.forEach(({name, expected}, i) => {
            const column = node('th', '');
            column.append(node('span', name, 'trial-col-name'));
            if (i) column.append(node('span', '预期 ' + expected, 'trial-col-expect'));
            header.append(column);
        });
        for (const cell of header.cells) cell.scope = 'col';
        let failures = 0;
        for (const row of report.rows) {
            if (renderRow(table.createTBody(), row, programs, state === 'failed' && !failures)) ++failures;
        }
        get('filter').hidden = !failures || failures === report.rows.length;
        // 长表内定位已展开的异常点，给固定表头留出空间。
        const scroll = table.parentElement;
        const first = state === 'failed' && table.querySelector('.trial-row-fail');
        scroll.scrollTo(0, first && first.offsetTop > scroll.clientHeight / 2 ? first.offsetTop - table.tHead.offsetHeight : 0);
    }

    // 错误位置取自本次验题，修改草稿后不再依赖旧编号定位程序。
    function correction() {
        const target = last.report?.target;
        if (target) return target;
        // 升级前已保存的结果没有来源信息。
        const message = last.message;
        const sample = /^样例 (\d+)/.exec(message);
        if (sample && Number(sample[1]) <= samples && message.includes('答案与标程')) {
            return {source: 'sample', index: Number(sample[1]), field: 'output'};
        }
        if (message.includes('生成器')) return {source: 'generator'};
        if (message.includes('校验器') && src('validator')) return {source: 'validator'};
        if (message.startsWith('标程') || message.includes('的标程')) return {source: 'solution'};
        const match = /对拍程序 (\d+)/.exec(last.report?.issues?.[0] ?? message);
        if (match && !last.report?.issues?.[0]?.includes('未在任何正式点')) {
            return {source: 'trial', index: Number(match[1])};
        }
        return {source: 'data'};
    }
    function showFields(open) {
        fields.hidden = !open;
        if (open) all('[data-source]').forEach(mount);
    }
    function focusCorrection({source, index, field} = {}) {
        if (source === 'manual') {
            openManual();
            const row = manualRows()[index - 1];
            const input = row?.querySelectorAll('textarea')[field === 'output' ? 1 : 0];
            if (input) {
                input.focus({preventScroll: true});
                input.select();
                input.closest('label').scrollIntoView({block: 'center'});
                return;
            }
        }
        if (source === 'seeds') {
            src('generator').open = true;
            const input = get('seeds');
            input.focus({preventScroll: true});
            if (index) {
                const text = input.value;
                let start = 0;
                for (let line = 1; line < index; ++line) {
                    const nl = text.indexOf('\n', start);
                    if (nl < 0) {
                        start = text.length;
                        break;
                    }
                    start = nl + 1;
                }
                const end = text.indexOf('\n', start);
                input.setSelectionRange(start, end < 0 ? text.length : end);
                // setSelectionRange 不保证文本框自己滚到选区，长参数列表需单独定位。
                const lineHeight = parseFloat(getComputedStyle(input).lineHeight);
                if (Number.isFinite(lineHeight)) {
                    input.scrollTop = (index - .5) * lineHeight - input.clientHeight / 2;
                }
                input.scrollLeft = 0;
            }
            input.scrollIntoView({block: 'center'});
            return;
        }
        if (source === 'keep' && get('keep')) return get('keep').focus();
        if (source === 'checker' && checker) {
            get('checker').open = true;
            return get('checker-code').focus();
        }
        if (source === 'sample') return focusSample(index, field);
        if (['data', 'manual', 'keep'].includes(source)) {
            openManual();
            const target = get('manual').querySelector('textarea');
            target.focus();
            target.scrollIntoView({block: 'center'});
            return;
        }
        const block = source === 'trial' ? all('[data-source=trial]')[index - 1] : source && src(source);
        focusCode(block || src('solution'));
    }
    get('change').onclick = () => {
        const fix = current() && last.state === 'failed' ? correction() : undefined;
        showFields(!!fix || fields.hidden);
        controls();
        if (fields.hidden) return get('report').focus();
        if (fix) focusCorrection(fix);
        else {
            src('solution').querySelector('summary')?.focus({preventScroll: true});
            fields.scrollIntoView({block: 'nearest'});
        }
    };

    function controls() {
        const locked = pending || busy() || !!checking();
        const reviewing = !!assist?.reviewing();
        root.classList.toggle('trial-reviewing', reviewing);
        root.classList.toggle('trial-checking', !!assist?.running());
        const active = current();
        const ready = valid();
        const offer = canAppend();
        const release = ready && !checker && !job.report?.reportOnly && !!get('release');
        const state = last && (conflict || job.stale || dirty || sampleDirty) ? 'stale'
            : blocked() ? 'review'
            : completed() ? job.verification?.state ?? 'unverified' : job.state;
        const unverified = state === 'unverified';
        const needsApply = state === 'ready' || (unverified && job.state === 'ready' && !job.report?.currentData);
        if (badge.dataset.state !== state) {
            badge.dataset.state = state;
            badge.hidden = !labels[state];
            [badge.textContent, badge.title] = labels[state] ?? ['', ''];
        }
        if (fields.disabled !== locked) {
            fields.disabled = locked;
            fields.setAttribute('aria-busy', String(locked));
            for (const editor of editors.values()) editor.updateOptions({readOnly: locked});
        }
        const disabled = pending || !!verify || conflict || sampleDirty || !!checking();
        counts();
        if (get('save-samples')) get('save-samples').disabled = locked || !!verify || conflict;
        run.disabled = disabled || busy() || (officialChecker && !!checker) || !assist?.available();
        run.title = !assist ? run.dataset.reason || 'AI 检查暂不可用。' : '';
        run.hidden = busy() || !!assist?.running() || reviewing
            || (fields.hidden && !unverified && (release || offer || (ready && job.state === 'applied')));
        const secondaryRun = !!offer || (ready && !unverified);
        run.classList.toggle('basic', secondaryRun);
        run.classList.toggle('primary', !secondaryRun);
        run.textContent = offer || unverified || ready || assist?.hasReview() ? '重新验题'
            : assist && !code(src('solution')).trim() ? 'AI 补全并验题' : '开始验题';
        get('publish').hidden = !offer && (disabled || !release);
        append.hidden = !offer;
        append.disabled = disabled;
        if (offer) append.textContent = '追加 ' + job.append.count + ' 个正式点';
        get('cancel').textContent = job.preparing ? '取消复核' : '取消验题';
        get('cancel').hidden = !busy() && !assist?.running();
        get('cancel').disabled = busy() ? disabled : !!assist?.writing();
        if (get('release')) {
            get('release').hidden = disabled || !release;
            if (get('apply')) {
                get('apply').hidden = !needsApply;
            } else {
                get('download').classList.toggle('primary', !offer);
                get('download').classList.toggle('basic', !!offer);
            }
            if (release && !disabled) get('download').href = url('download', job.version);
            else get('download').removeAttribute('href');
        }
        const warning = get('review-warning');
        if (warning) {
            warning.hidden = !reviewWarning || reviewWarning.id !== job.lastRequest || reviewWarning.version !== job.version
                || !!job.stale || conflict || dirty || sampleDirty || !!checking();
            warning.textContent = warning.hidden ? '' : reviewWarning.warning;
        }

        const heading = root.querySelector('.trial-heading h1');
        const headActions = get('head-actions');
        const editStmt = get('edit-statement');
        const placeEditStmt = inReportBar => {
            if (!editStmt) return;
            if (inReportBar) {
                const reportActions = get('report')?.querySelector('.trial-report-actions');
                editStmt.className = 'trial-link trial-ico-edit';
                if (reportActions && editStmt.parentElement !== reportActions) reportActions.prepend(editStmt);
            } else if (headActions) {
                editStmt.className = 'trial-ghost trial-ico-edit';
                if (editStmt.parentElement !== headActions) headActions.append(editStmt);
            }
        };
        if (last) {
            const report = get('report');
            const inReport = fields.hidden && !reviewing && !assist?.running();
            if (inReport !== (actions.parentElement === report)) {
                (inReport ? report.querySelector('header') : report).after(actions);
            }
            if (inReport) {
                if (runGroup.parentElement !== get('publish').parentElement) get('publish').before(runGroup);
            } else if (runGroup.parentElement !== actions) {
                actions.append(runGroup);
            }
            const target = active && last.state === 'failed' ? correction() : null;
            const fix = target?.source;
            report.hidden = !fields.hidden && last.state !== 'failed' && !busy();
            placeEditStmt(!report.hidden);
            const hasChecklist = !get('summary').hidden && !report.hidden;
            root.classList.toggle('trial-has-checklist', hasChecklist);
            get('issues').hidden = hasChecklist || !currentLint.length;
            const titleGroup = report.querySelector('.trial-report-title-group');
            if (!report.hidden && titleGroup) {
                if (badge.parentElement !== titleGroup) get('report-title').after(badge);
            } else if (heading && badge.parentElement !== heading) {
                heading.append(badge);
            }
            get('report').classList.toggle('trial-stale', !active || unverified);
            get('report').dataset.state = !active ? 'stale' : unverified ? 'unverified' : last.state;
            get('report-title').textContent = !active || unverified || state === 'review' || job.preparing
                ? '上次验题' : '验题结果';
            const missing = job.verification?.missing;
            get('missing').hidden = !unverified;
            get('missing').textContent = !unverified ? '' : missing?.length ? '缺少' + missing.join('、') : '请重新验题。';
            get('comparison').textContent = !active ? '' : job.report?.privateChecker ? '草稿特判' : '';
            get('edit-sample').hidden = fix !== 'sample';
            get('edit-sample').textContent = get('save-samples') ? '修改样例' : '查看样例';
            get('edit-sample').disabled = locked || sampleDirty;
            const change = get('change');
            change.disabled = locked || sampleDirty;
            change.hidden = fix === 'sample' || busy();
            change.setAttribute('aria-expanded', String(!fields.hidden));
            change.dataset.mode = (!fields.hidden && !fix) ? 'close' : 'open';
            change.textContent = fix ? ({data: '修改数据', manual: '修改数据', keep: '调整沿用范围',
                seeds: '修改生成参数', generator: '修改生成器', validator: '修改校验器',
                checker: '查看判题器', solution: '修改标程'}[fix] ?? '修改对拍程序') : fields.hidden ? '修改程序和数据' : '返回验题结果';
            const fieldsBar = get('fields-bar');
            const showTopBack = !fields.hidden && !fix && !busy();
            if (fieldsBar) {
                fieldsBar.hidden = !showTopBack;
                if (showTopBack) {
                    if (change.parentElement !== fieldsBar) fieldsBar.append(change);
                } else {
                    const reportActions = report.querySelector('.trial-report-actions');
                    if (reportActions && change.parentElement !== reportActions) {
                        if (editStmt && editStmt.parentElement === reportActions) editStmt.after(change);
                        else reportActions.prepend(change);
                    }
                }
            }
            const backReport = get('back-report');
            if (backReport) {
                backReport.hidden = fields.hidden || busy() || !!reviewing;
                backReport.disabled = locked || sampleDirty;
            }
        } else {
            placeEditStmt(false);
            root.classList.remove('trial-has-checklist');
            get('issues').hidden = !currentLint.length;
            if (heading && badge.parentElement !== heading) heading.append(badge);
            if (get('fields-bar')) get('fields-bar').hidden = true;
            if (get('back-report')) get('back-report').hidden = true;
        }
        const msg = get('message');
        msg.dataset.state = unverified || dirty || sampleDirty || conflict || job.stale || blocked()
            || (ready && (checker || job.report?.prepareError || job.append?.reason || job.verification?.reason)) ? 'draft' : job.state;
        if (verify) msg.textContent = '正在核对操作结果…';
        else if (pending || assist?.writing()) msg.textContent = '正在提交…';
        else if (busy()) msg.textContent = job.preparing && job.state === 'running' ? '复核新增点，' + job.message : job.message;
        else if (assist?.running()) msg.textContent = 'AI 检查中…';
        else if (conflict) msg.textContent = '请保留当前修改再刷新。';
        else if (sampleDirty) msg.textContent = '样例未保存';
        else if (officialChecker && checker) msg.textContent = '本题已启用正式判题规则，请先移除草稿判题器。';
        else if (ready && job.report?.prepareError) msg.textContent = job.report.prepareError;
        else if (ready && job.append?.reason) msg.textContent = job.append.reason;
        else if (ready && job.verification?.reason) msg.textContent = job.verification.reason;
        else if (offer) msg.textContent = '当前 ' + tests + ' 个正式点，追加后 ' + (tests + job.append.count) + ' 个。';
        else if (job.state === 'applied' && ready) msg.textContent = job.report.appended
            ? '已追加 ' + job.report.appended + ' 个正式点，现有 ' + tests + ' 个。' : '数据已应用';
        else if (job.stale) msg.textContent = last ? '题目已更改，请重新验题。' : '题目已更改，请核对草稿。';
        else if (dirty) msg.textContent = last ? '内容已变更，请重新验题。' : '有未保存的修改';
        else if (blocked()) msg.textContent = '本次验题未完成';
        else if (ready && checker) msg.textContent = '判题器仅在草稿生效，正式启用需管理员审核。';
        else if (ready && job.report?.reportOnly && !job.report.currentData && tests && get('keep')?.value !== 'all') {
            msg.textContent = '追加正式点需沿用全部原数据，请调整沿用范围后重新验题。';
        } else if (ready) msg.textContent = !needsApply ? ''
            : release && get('apply') ? '草稿已通过，尚未应用到题目。' : '';
        else if (!assist) msg.textContent = run.title;
        else if (job.state === 'failed') msg.textContent = '验题未通过，请根据结果修改后重试。';
        else msg.textContent = job.message;
    }
    function changed() {
        if (!verify && !conflict) error('');
        if (!dirty) {
            dirty = true;
            controls();
        }
        // 先停用旧题包，暂停输入时再比较完整草稿，撤销到原内容可恢复对应结果。
        clearTimeout(recheck);
        recheck = setTimeout(() => {
            dirty = collect() !== saved;
            controls();
        }, 220);
    }

    function display() {
        if (job.report?.lint && !job.stale) renderLint(job.report.lint);
        if (job.preparing && !last && job.report?.rows?.length) {
            last = {state: 'ready', report: job.report};
            renderResult();
            showFields(false);
        }
        if (['ready', 'applied', 'failed'].includes(job.state) && job.version !== last?.version) {
            last = {version: job.version, state: job.state, message: job.message, report: job.report};
            renderResult();
            showFields(!valid() || !!checker);
        }
        controls();
        clearTimeout(poll);
        if (busy()) poll = setTimeout(refresh, 1000);
    }

    async function request(target, options = {}) {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), options.body ? 15000 : 8000);
        try {
            const response = await fetch(target, {...options, signal: controller.signal, cache: 'no-store'});
            if (response.redirected || [401, 403, 404, 409].includes(response.status)) {
                return {error: '登录或题目权限已变化，请先保留当前修改再刷新。'};
            }
            const data = await response.json();
            if (response.status >= 500 || (!response.ok && !data.error)) throw new Error();
            return data;
        } finally {
            clearTimeout(timeout);
        }
    }
    // 表单校验失败和版本冲突都返回 422。只核对版本，保留本页输入和原错误。
    async function checkVersion() {
        try {
            const status = await request(url('status', 1));
            if (!status.error && status.version === job.version && status.append?.approval === job.append?.approval
                && (!status.blockPrevious || assist?.blocksPrevious())
                && (!job.fingerprint || busy() || status.stale === !!job.stale)) return;
        } catch {
            // 无法核实时也不能继续使用旧结果。
        }
        conflict = true;
    }
    async function rejected(result, content) {
        pending = true;
        if (result.state === 'conflict') conflict = true;
        else await checkVersion();
        pending = false;
        error(result.error || result.message);
        controls();
        if (result.target && content === collect()) {
            showFields(true);
            focusCorrection(result.target);
        } else get('error').scrollIntoView({block: 'nearest'});
    }
    function accept(result, sent) {
        verify = null;
        error('');
        job = result;
        if (sent?.content) {
            saved = sent.content;
            if (removedChecker) showChecker(undefined);
            dirty = collect() !== saved;
        }
        if (sent?.action === 'prepare') preparing = sent;
        if (sent?.action === 'apply' || sent?.action === 'append') {
            if (!dirty) return location.reload();
            conflict = true;
            error('数据已应用，当前输入已保留。请先复制修改再刷新。');
        }
        const previous = last;
        display();
        if (preparing && !busy()) {
            const prepared = confirmed(preparing, job) && job.append?.prepared;
            preparing = null;
            if (prepared && canAppend()) return confirmAppend();
        }
        if (last !== previous && current()) {
            get('report').focus({preventScroll: true});
            get('report').scrollIntoView({block: 'start'});
            if (last.state === 'failed') queueMicrotask(() => assist?.checkFailure());
        }
    }
    const confirmed = (sent, result) => result.version === sent.version + 1 && result.lastRequest === sent.id;

    // POST 已提交但回包丢失时只查询状态，不重复写入。恢复时保留核对期间的新修改。
    async function refresh() {
        if (pending || (!verify && !busy())) return;
        const before = job;
        const sent = verify;
        try {
            const result = await request(url('status', 1));
            if (pending || job !== before || sent !== verify) return;
            if (result.error) {
                verify = null;
                conflict = true;
                error(result.error);
                controls();
                return;
            }
            if (sent && confirmed(sent, result)) return accept(result, sent);
            if (result.version !== before.version) {
                if (!sent && !dirty) return location.reload();
                verify = null;
                conflict = true;
                error('另一页已更新草稿，当前输入已保留。');
                controls();
                return;
            }
            if (sent && !sent.checked) {
                sent.checked = true;
                poll = setTimeout(refresh, 1200);
                return;
            }
            accept(result);
            if (sent) error('服务端尚未确认这次操作，当前输入已保留，请重试。');
        } catch {
            if (!pending && job === before && sent === verify) {
                error(sent ? '暂时无法核对操作结果，输入已保留，正在重试。' : '暂时无法获取进度，正在重试。');
                poll = setTimeout(refresh, 4000);
            }
        }
    }
    async function post(action) {
        if (pending || sampleDirty || verify || conflict || checking()
            || (action === 'apply' && (!valid() || checker || job.report?.reportOnly || job.state !== 'ready'))
            || (['prepare', 'append'].includes(action) && (!canAppend() || (action === 'append') !== job.append.prepared))) return;
        const id = requestId();
        const sent = {id, action, version: job.version};
        const body = new FormData();
        body.set('_token', root.dataset.token);
        body.set('request_id', id);
        body.set('version', job.version);
        body.set('fingerprint', root.dataset.fingerprint);
        body.set('action', action);
        if (action === 'cancel') preparing = null;
        if (action === 'apply' || action === 'append') body.set('confirm', 'yes');
        if (['apply', 'prepare', 'append'].includes(action)) body.set('impact', root.dataset.impact);
        if (action === 'prepare' || action === 'append') {
            body.set('approval', job.append.approval);
            body.set('count', job.append.count);
        }
        pending = true;
        clearTimeout(poll);
        clearTimeout(recheck);
        controls();
        error('');
        let result;
        try {
            result = await request(root.dataset.url, {method: 'POST', body});
        } catch {
            // 连接中断也可能发生在数据库已写入之后。
        }
        pending = false;
        if (result?.error) {
            await rejected(result);
            if (busy()) poll = setTimeout(refresh, 1000);
        } else if (result && confirmed(sent, result)) {
            accept(result, sent);
        } else {
            verify = sent;
            controls();
            refresh();
        }
    }

    function fillData(source) {
        showChecker(source.checker);
        get('seeds').value = source.seeds ?? '';
        resizeText(get('seeds'), 3, 10);
        const keep = get('keep');
        if (keep && source.keep) {
            const value = source.keep === 'none' ? 'none' : 'all';
            if ([...keep.options].some(option => option.value === value)) keep.value = value;
        }
        for (const pair of source.manual ?? []) add('manual', pair);
        if (source.validator?.code || (source.validator && source.validator.lang !== 'cpp')) add('validator', source.validator);
        for (const program of source.trials ?? []) add('trial', program);
        src('solution').open = false;
        src('generator').open = false;
        get('inputs').open = false;
        numberBlocks();
    }
    function restore(source) {
        if (dirty || sampleDirty || conflict || pending || verify || busy()) return;
        for (const role of ['solution', 'generator']) {
            const block = src(role);
            const lang = block.querySelector('[data-language]');
            lang.value = source[role].lang;
            lang.dispatchEvent(new Event('change'));
            block.querySelector('.trial-fallback').value = source[role].code;
            editors.get(block)?.setValue(source[role].code);
            describe(block);
        }
        all('#trial-extra [data-source]').forEach(disposeEditor);
        get('extra').replaceChildren();
        get('manual').replaceChildren();
        fillData(source);
        showFields(true);
        changed();
    }

    setup(src('solution'), draft.solution);
    setup(src('generator'), draft.generator);
    get('inputs').addEventListener('toggle', () => {
        if (get('inputs').open) openManual();
    });
    fillData(draft);
    saved = collect();
    setupSamples();
    get('edit-sample').onclick = () => {
        showFields(true);
        focusCorrection(correction());
    };
    for (const button of all('[data-add]')) button.onclick = () => add(button.dataset.add, {}, true);
    fields.addEventListener('input', event => {
        if (event.target.closest('.editor, #trial-samples') || event.target.type === 'file') return;
        if (event.target.matches('.trial-pair textarea')) resizeText(event.target, 3, 12);
        else if (event.target.id === 'trial-seeds') resizeText(event.target, 3, 10);
        if (event.target.matches('[data-expected]')) numberBlocks();
        changed();
    });
    run.onclick = () => assist?.start();
    get('cancel').onclick = () => busy() ? post('cancel') : assist?.cancel();
    if (get('back-report')) {
        get('back-report').onclick = () => {
            showFields(false);
            controls();
            get('report').focus({preventScroll: true});
            get('report').scrollIntoView({block: 'start'});
        };
    }
    function setupApply() {
        if (!get('apply')) return;
        const dialog = get('confirm');
        get('apply').onclick = () => {
            dialog.querySelector('[data-new-samples]').textContent = last.samples;
            dialog.querySelector('[data-new-tests]').textContent = last.tests;
            dialog.returnValue = '';
            dialog.showModal();
        };
        dialog.onclose = () => { if (dialog.returnValue === 'apply') post('apply'); };
    }
    setupApply();
    function confirmAppend() {
        const dialog = get('append-confirm');
        const reviewed = job;
        get('append-count').textContent = job.append.count;
        get('append-after').textContent = tests + job.append.count;
        const history = get('append-history');
        history.hidden = !job.append.history;
        if (!history.hidden) history.textContent = job.append.historyCount + ' 条历史提交不重判，成绩不变。';
        append.focus({preventScroll: true});
        dialog.returnValue = '';
        dialog.onclose = () => {
            if (dialog.returnValue === 'append' && job === reviewed) post('append');
        };
        dialog.showModal();
    }
    append.onclick = () => {
        if (!canAppend()) return;
        if (job.append.prepared) confirmAppend();
        else post('prepare');
    };
    window.addEventListener('beforeunload', e => {
        if (dirty || sampleDirty) { e.preventDefault(); e.returnValue = ''; }
    });
    window.addEventListener('pageshow', e => {
        if (!e.persisted || dirty || sampleDirty) return;
        conflict = true;
        controls();
        location.reload();
    });
    // 其他标签页可发起同一版本的检查。仅在输入未变且没有操作进行时更新旧结果。
    document.addEventListener('visibilitychange', async () => {
        const before = job;
        const idle = () => !document.hidden && job === before && valid() && !pending && !verify && !root.querySelector('dialog[open]');
        if (!idle()) return;
        try {
            const status = await request(url('status', 1));
            if (!idle()) return;
            if (status.error) throw new Error();
            if (status.version !== before.version || status.stale || status.blockPrevious
                || status.verification?.state !== before.verification?.state) location.reload();
        } catch {
            if (!idle()) return;
            conflict = true;
            controls();
            error('暂时无法核对验题结果，请刷新后重试。');
        }
    });
    renderLint(job.initialLint ?? job.report?.lint ?? []);
    display();
    if (!fields.hidden) all('[data-source]').forEach(mount);
    if (location.hash === '#trial-issues') {
        const target = !get('issues').hidden ? get('issues') : get('summary');
        const lintDetails = target?.querySelector('details');
        if (lintDetails) lintDetails.open = true;
        target?.scrollIntoView({block: 'center'});
    }
    if (root.querySelector('#assist-panel') && window.xmuTrialAssist) {
        assist = window.xmuTrialAssist(root, {
            collect, serialize, restore, version: () => job.version, dirty: () => dirty || sampleDirty,
            locked: () => pending || sampleDirty || !!verify || conflict || busy() || (officialChecker && !!checker),
            removeChecker: () => !!removedChecker,
            requestId, rejected, clearError: () => error(''),
            updated: (warning = reviewWarning, edit = false) => {
                reviewWarning = warning;
                if (edit) showFields(true);
                else if (root.classList.contains('trial-reviewing') && valid() && !assist.hasReview() && !checker) {
                    showFields(false);
                }
                controls();
            },
            synced: (status, content) => accept(status ?? job, {content}),
            adopted: () => { dirty = false; location.reload(); },
            cancelStarted: result => {
                if (busy() && result.version === job.version && job.lastRequest === result.id) return post('cancel');
            },
        });
        controls();
    }
})();
