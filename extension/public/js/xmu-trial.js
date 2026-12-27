(() => {
    'use strict';
    const root = document.getElementById('trial');
    const get = id => document.getElementById('trial-' + id);
    const all = selector => [...root.querySelectorAll(selector)];
    const editors = new Map();
    const languages = {cpp: 'cpp', cpp23: 'cpp', py3: 'python'};
    const src = role => root.querySelector('[data-source="' + role + '"]');
    const text = (tag, value) => {
        const node = document.createElement(tag);
        node.textContent = value;
        return node;
    };
    let job = JSON.parse(get('job').textContent);
    const initialLint = job.initialLint ?? job.report?.lint ?? [];
    let pending = false;
    let dirty = false;
    let tabModeSet = false;
    let poll;
    let fingerprint = root.dataset.fingerprint;
    const busy = () => ['running', 'queued'].includes(job.state);
    const error = message => {
        get('error').hidden = !message;
        get('error').textContent = message;
    };
    const controls = () => {
        const locked = busy() || pending;
        get('fields').disabled = locked;
        get('fields').setAttribute('aria-busy', String(locked));
        get('save').disabled = locked || !dirty;
        get('run').disabled = get('cancel').disabled = pending;
        get('run').hidden = get('save').hidden = busy();
        get('cancel').hidden = !busy();
        for (const editor of editors.values()) editor.updateOptions({readOnly: locked});
        get('release').hidden = dirty || locked || job.stale || !['ready', 'applied'].includes(job.state);
        if (get('apply')) get('apply').hidden = job.state !== 'ready';
    };
    const changed = () => {
        if (dirty) return;
        dirty = true;
        get('message').dataset.state = 'draft';
        get('message').textContent = '有未保存的修改';
        get('report').hidden = true;
        controls();
    };

    function code(block) {
        return editors.get(block)?.getValue() ?? block.querySelector('textarea').value;
    }
    const editorReady = window.xmuLoadEditor(root).then(() => true, () => false);
    function setup(block, value = {}) {
        const lang = block.querySelector('[data-language]');
        const fallback = block.querySelector('textarea');
        const mount = block.querySelector('.editor');
        const hint = block.querySelector('.trial-code');
        const update = () => hint.classList.toggle('has-code', !!code(block));
        lang.value = value.lang ?? 'cpp';
        fallback.value = value.code ?? '';
        update();
        fallback.addEventListener('input', update);
        lang.addEventListener('change', () => {
            const editor = editors.get(block);
            if (editor) monaco.editor.setModelLanguage(editor.getModel(), languages[lang.value]);
        });
        if (block.dataset.source === 'trial') block.querySelector('[data-expected]').value = value.expected ?? 'wa';
        const file = block.querySelector('[type=file]');
        block.querySelector('[data-load]').onclick = () => file.click();
        file.addEventListener('change', async () => {
            const selected = file.files[0];
            file.value = '';
            if (!selected) return;
            if (selected.size > 131072) return error('每份源码最多 128 KiB。');
            try {
                const value = new TextDecoder('utf-8', {fatal: true}).decode(await selected.arrayBuffer());
                if (pending || busy() || !block.isConnected) return;
                if (code(block) && !confirm('用文件内容替换这份代码吗？')) return;
                if (/\.py$/i.test(selected.name)) lang.value = 'py3';
                else if (/\.(cpp|cc|cxx)$/i.test(selected.name) && lang.value === 'py3') lang.value = 'cpp';
                lang.dispatchEvent(new Event('change'));
                if (editors.has(block)) editors.get(block).setValue(value);
                else fallback.value = value;
                update();
                changed();
                error('');
            } catch {
                error('无法读取源码，请选择 UTF-8 文本文件。');
            }
        });
        // 低速网络或编辑器资源加载失败时，原生文本框仍可用。
        editorReady.then(ready => {
            if (!ready || !block.isConnected || document.activeElement === fallback) return;
            mount.hidden = false;
            const editor = window.createCodeEditor(mount, languages[lang.value], fallback.value);
            if (!tabModeSet) {
                // Monaco 0.16 的 Tab 行为由所有编辑器共享。保留 Ctrl+M 手动切换。
                if (!editor.getConfiguration().tabFocusMode) editor.trigger('trial', 'editor.action.toggleTabFocusMode');
                tabModeSet = true;
            }
            editor.updateOptions({ariaLabel: fallback.getAttribute('aria-label'), minimap: {enabled: false},
                readOnly: pending || busy(), scrollBeyondLastLine: false, renderLineHighlight: 'none'});
            editors.set(block, editor);
            fallback.hidden = true;
            editor.onDidChangeModelContent(() => { update(); changed(); });
        }).catch(() => { mount.hidden = true; fallback.hidden = false; });
    }

    function limitExtras() {
        root.querySelector('[data-add=trial]').hidden = all('[data-source=trial]').length >= 5;
        root.querySelector('[data-add=validator]').hidden = !!src('validator');
        root.querySelector('[data-add=manual]').hidden = all('.trial-pair').length >= 100;
        all('[data-source=trial]').forEach((block, i) => {
            block.querySelector('h2').textContent = '对拍程序 ' + (i + 1);
        });
        all('.trial-pair').forEach((block, i) => {
            block.querySelector('h2').textContent = '手填数据 ' + (i + 1);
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
            block.querySelector('input').checked = !!value.sample;
        } else {
            setup(block, value);
        }
        block.querySelector('[data-remove]').onclick = () => {
            const filled = manual ? [...block.querySelectorAll('textarea')].some(t => t.value) : code(block);
            if (filled && !confirm('移除这一项及其内容吗？')) return;
            const editor = editors.get(block);
            if (editor) {
                const model = editor.getModel();
                editor.dispose();
                model?.dispose();
                editors.delete(block);
            }
            block.remove();
            limitExtras();
            changed();
            root.querySelector('[data-add="' + kind + '"]').focus();
        };
        limitExtras();
        if (focus) {
            changed();
            block.scrollIntoView({block: 'nearest'});
            requestAnimationFrame(() => {
                if (editors.has(block)) editors.get(block).focus();
                else block.querySelector('textarea').focus();
            });
        }
    }
    function collect() {
        const program = block => ({
            lang: block?.querySelector('[data-language]').value ?? 'cpp', code: block ? code(block) : '',
        });
        return {
            solution: program(src('solution')), generator: program(src('generator')),
            validator: program(src('validator')), seeds: get('seeds').value, keep: get('keep')?.value ?? 'none',
            base: d.base,
            trials: all('[data-source=trial]').map(block => ({
                ...program(block), expected: block.querySelector('[data-expected]').value,
            })),
            manual: all('.trial-pair').map(block => {
                const [input, output] = block.querySelectorAll('textarea');
                return {input: input.value, output: output.value, sample: block.querySelector('input').checked};
            }),
        };
    }

    function renderReport(report) {
        const table = get('table');
        const issues = get('issues');
        table.replaceChildren();
        issues.replaceChildren();
        get('report').hidden = !report?.rows && !report?.lint;
        if (get('report').hidden) return;
        for (const issue of report.issues ?? []) issues.append(text('p', issue));
        if (report.lint?.length) {
            const details = document.createElement('details');
            details.open = location.hash === '#trial-issues';
            const list = document.createElement('ul');
            for (const item of report.lint) list.append(text('li', item));
            const edit = text('a', '编辑题面');
            edit.href = root.dataset.edit;
            details.append(text('summary', '题面检查（' + report.lint.length + ' 项）'), list, edit);
            issues.append(details);
        } else if (report.lint) {
            const ok = text('span', '题面检查通过');
            ok.className = 'trial-pass';
            issues.append(ok);
        }
        table.parentElement.hidden = !report.rows;
        if (!report.rows) return;
        get('download').href = root.dataset.url + '?download=' + job.version;
        const header = table.createTHead().insertRow();
        for (const name of ['测试点', ...report.programs]) header.append(text('th', name));
        const body = table.createTBody();
        for (const row of report.rows) {
            const tr = body.insertRow();
            const toggle = text('button', row.label);
            toggle.type = 'button';
            toggle.setAttribute('aria-expanded', 'false');
            tr.insertCell().append(toggle);
            const extra = body.insertRow();
            extra.hidden = true;
            const detail = extra.insertCell();
            detail.colSpan = header.cells.length;
            for (const [label, value] of [['输入', row.input], ['答案', row.output]]) {
                detail.append(text('strong', label), text('pre', value));
            }
            const usage = text('div', '');
            usage.className = 'trial-usage';
            row.results.forEach((result, i) => {
                const cell = tr.insertCell();
                cell.className = result.verdict === 'AC' ? 'trial-pass' : 'trial-fail';
                cell.append(text('strong', result.verdict), text('small', result.ms + ' ms'));
                cell.title = result.kb + ' KiB';
                const name = report.programs[i].split('（')[0];
                usage.append(text('span', name + '  ' + result.ms + ' ms  ' + result.kb + ' KiB'));
                if (result.detail) {
                    const label = name + (result.verdict === 'WA' ? ' 的实际输出' : ' 的错误信息');
                    detail.append(text('strong', label), text('pre', result.detail));
                }
            });
            detail.append(usage);
            toggle.onclick = () => {
                extra.hidden = !extra.hidden;
                toggle.setAttribute('aria-expanded', String(!extra.hidden));
            };
        }
    }

    function display() {
        const msg = get('message');
        msg.dataset.state = job.state;
        msg.textContent = job.stale ? '题目已更改，请重新试判。' : job.message;
        const report = job.stale ? null : job.report;
        renderReport(report ?? (initialLint.length ? {lint: initialLint} : null));
        controls();
        clearTimeout(poll);
        if (busy()) poll = setTimeout(refresh, 1000);
    }

    async function refresh() {
        if (pending || !busy()) return;
        const current = job;
        const abort = new AbortController();
        const timeout = setTimeout(() => abort.abort(), 10000);
        try {
            const response = await fetch(root.dataset.url + '?status=1', {signal: abort.signal, cache: 'no-store'});
            if (pending || job !== current) return;
            if (response.redirected || [401, 403, 404, 409].includes(response.status)) {
                error('登录或题目权限已变化，请刷新后查看。');
                return;
            }
            const result = await response.json();
            if (pending || job !== current) return;
            if (!response.ok) throw new Error();
            if (result.version !== job.version) return location.reload();
            job = result;
            error('');
            display();
        } catch {
            if (!pending && job === current) {
                error('暂时无法获取进度，正在重试。');
                poll = setTimeout(refresh, 4000);
            }
        } finally {
            clearTimeout(timeout);
        }
    }
    async function post(action) {
        if (pending || (action === 'apply' && dirty)) return;
        const body = new FormData();
        body.set('_token', root.dataset.token);
        body.set('version', job.version);
        body.set('fingerprint', fingerprint);
        body.set('action', action);
        if (action === 'apply') body.set('confirm', 'yes');
        if (action === 'run' || action === 'save') body.set('draft', JSON.stringify(collect()));
        pending = true;
        clearTimeout(poll);
        controls();
        error('');
        try {
            const response = await fetch(root.dataset.url, {method: 'POST', redirect: 'error', body});
            const result = await response.json();
            if (!response.ok) {
                error(result.error ?? '操作未完成，请刷新页面检查。');
                return;
            }
            dirty = false;
            job = result;
            if (action === 'apply') return location.reload();
            if (action === 'run') fingerprint = job.fingerprint;
        } catch {
            error('未能确认操作结果，请先保留代码再刷新查看。');
        } finally {
            pending = false;
            if (!dirty) display();
            else controls();
            if (busy() && !poll) poll = setTimeout(refresh, 1000);
        }
    }

    const d = job.draft ?? {};
    setup(src('solution'), d.solution);
    setup(src('generator'), d.generator);
    get('seeds').value = d.seeds ?? '';
    if (d.keep && get('keep')?.querySelector('option[value="' + d.keep + '"]')) get('keep').value = d.keep;
    for (const pair of d.manual ?? []) add('manual', pair);
    if (d.validator?.code) add('validator', d.validator);
    for (const program of d.trials ?? []) add('trial', program);
    all('[data-add]').forEach(button => { button.onclick = () => add(button.dataset.add, {}, true); });
    get('fields').addEventListener('input', event => {
        if (!event.target.closest('.editor') && event.target.type !== 'file') changed();
    });
    get('save').onclick = () => post('save');
    get('run').onclick = () => post('run');
    get('cancel').onclick = () => post('cancel');
    if (get('apply')) {
        const dialog = get('confirm');
        get('apply').onclick = () => {
            get('count').textContent = job.report.rows.length;
            dialog.returnValue = '';
            dialog.showModal();
        };
        dialog.onclose = () => { if (dialog.returnValue === 'apply') post('apply'); };
    }
    window.addEventListener('beforeunload', e => {
        if (dirty) { e.preventDefault(); e.returnValue = ''; }
    });
    window.addEventListener('pageshow', e => {
        if (e.persisted && !dirty) location.reload();
    });
    display();
    if (location.hash === '#trial-issues') get('issues').scrollIntoView({block: 'center'});
})();
