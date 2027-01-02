(() => {
    'use strict';
    const form = document.getElementById('problem_edit_form');
    const panel = form.querySelector('#problem-editor');
    const preview = form.querySelector('#preview');
    const showPreview = form.querySelector('#preview_tab');
    const showEdit = form.querySelector('#edit_tab');
    const heading = document.getElementById('statement-heading');
    const editTitle = heading.textContent;
    const samples = form.querySelector('#samples');
    const pairs = form.querySelector('#sample-pairs');
    const addSample = form.querySelector('[data-sample-add]');
    const fields = [...form.querySelectorAll('.xmu-markdown-field')].map(row => ({
        input: row.querySelector('textarea'),
        label: row.querySelector('label'),
        mount: row.querySelector('.editor'),
    }));

    const inputs = () => [...panel.querySelectorAll('input[name]:not([type=hidden]), textarea[name]')];
    const initial = inputs().map(el => el.defaultValue);
    // 成功保存会跳转。提交失败后回显的是未保存稿，不能拿它当作已保存基线。
    const unsaved = form.hasAttribute('data-unsaved');
    let submitting = false;
    function sync() {
        for (const {input, editor} of fields) {
            if (editor) input.value = editor.getValue();
        }
    }
    function protect(event) {
        if (submitting) return;
        sync();
        const current = inputs();
        if (!unsaved && initial.length === current.length && current.every((el, i) => el.value === initial[i])) return;
        event.preventDefault();
        event.returnValue = '';
    }
    const changed = () => window.addEventListener('beforeunload', protect);
    if (unsaved) changed();
    panel.addEventListener('input', changed);
    form.addEventListener('submit', event => {
        if (submitting) {
            event.preventDefault();
            return;
        }
        sync();
        if (event.defaultPrevented) return;
        submitting = true;
        const submitter = event.submitter || form.querySelector('button[type=submit]');
        if (submitter) {
            submitter.dataset.originalLabel ??= submitter.textContent;
            submitter.disabled = true;
            submitter.textContent = '正在保存…';
        }
    });
    window.addEventListener('pageshow', () => {
        submitting = false;
        for (const btn of form.querySelectorAll('button[type=submit]')) {
            btn.disabled = false;
            if (btn.dataset.originalLabel) btn.textContent = btn.dataset.originalLabel;
        }
    });

    // 原生文本框既是无脚本入口，也是编辑器加载期间的输入区。
    const autoSize = CSS.supports('field-sizing: content');
    function fitText(input) {
        if (autoSize || !input.clientWidth) return;
        input.style.height = '0px';
        input.style.height = input.scrollHeight + 2 + 'px';
    }
    panel.addEventListener('input', event => {
        if (event.target.matches('textarea[name]')) fitText(event.target);
    });

    // Monaco 0.16 无内容高度事件。末行末列的位置包含软换行，长文的上限由样式控制。
    let frame;
    function fitEditors() {
        if (frame) return;
        frame = requestAnimationFrame(() => {
            frame = null;
            if (panel.hidden) return;
            for (const {editor, mount} of fields) {
                if (!editor || !mount.clientWidth) continue;
                const model = editor.getModel();
                const line = model.getLineCount();
                const top = editor.getTopForPosition(line, model.getLineMaxColumn(line));
                const height = top + editor.getConfiguration().lineHeight + 18 + 'px';
                if (mount.style.height !== height) {
                    mount.style.height = height;
                    editor.layout();
                }
            }
        });
    }
    let tabModeSet = false;
    function layout() {
        if (panel.hidden) return;
        if (!autoSize) panel.querySelectorAll('textarea[name], .statement-pair textarea[readonly]').forEach(fitText);
        for (const field of fields) {
            const {input, label, mount} = field;
            if (field.editor) {
                if (mount.clientWidth) field.editor.layout();
                continue;
            }
            if (!window.createMarkdownEditor || input === document.activeElement || !input.clientWidth) continue;
            mount.hidden = false;
            try {
                const editor = window.createMarkdownEditor(mount, input.value, input);
                if (!tabModeSet) {
                    // 同页编辑器共用 Tab 设置。默认切换字段，仍可用 Ctrl+M 切换缩进。
                    if (!editor.getConfiguration().tabFocusMode) editor.trigger('edit', 'editor.action.toggleTabFocusMode');
                    tabModeSet = true;
                }
                editor.updateOptions({
                    ariaLabel: label.textContent, lineHeight: 21, scrollBeyondLastLine: false,
                    scrollbar: {alwaysConsumeMouseWheel: false},
                });
                field.editor = editor;
                input.hidden = true;
                label.addEventListener('click', () => editor.focus());
                editor.onDidChangeModelContent(() => { changed(); fitEditors(); });
                editor.onDidLayoutChange(fitEditors);
            } catch {
                mount.hidden = true;
                input.hidden = false;
            }
        }
        fitEditors();
    }
    // 加载完成时仍在原生框内输入，等用户离开该框再切换，以免打断中文输入。
    panel.addEventListener('focusout', event => {
        if (event.target.matches('.markdown-edit')) requestAnimationFrame(layout);
    });
    window.addEventListener('resize', layout);
    window.xmuLoadEditor?.(form).then(layout).catch(() => {});

    // 浏览器只保证输入光标可见。切换字段时还要避开固定导航与底部操作栏。
    panel.addEventListener('focusin', event => {
        const field = event.target.closest('.xmu-markdown-field, label, button');
        if (field) requestAnimationFrame(() => {
            if (field.contains(document.activeElement)) field.scrollIntoView({block: 'nearest', behavior: 'instant'});
        });
    });

    function numberPairs() {
        addSample.disabled = pairs.children.length >= 100;
        addSample.title = addSample.disabled ? '公开样例最多 100 组' : '';
        [...pairs.children].forEach((pair, index) => {
            const name = '样例 ' + (index + 1);
            const remove = pair.querySelector('[data-sample-remove]');
            remove.hidden = false;
            remove.setAttribute('aria-label', '移除' + name);
            pair.querySelectorAll('label').forEach((label, i) => {
                const caption = i ? '输出' : '输入';
                label.querySelector('span').textContent = pairs.children.length > 1 ? name + ' ' + caption : caption;
                label.querySelector('textarea').setAttribute('aria-label', name + ' ' + caption);
            });
        });
    }
    if (addSample) {
        const blankPair = () => form.querySelector('#sample-template').content.firstElementChild.cloneNode(true);
        numberPairs();
        addSample.hidden = false;
        addSample.addEventListener('click', () => {
            const pair = blankPair();
            pairs.append(pair);
            numberPairs();
            pair.querySelector('textarea').focus();
            changed();
        });
        pairs.addEventListener('click', event => {
            const pair = event.target.closest('[data-sample-remove]')?.closest('[data-sample-pair]');
            if (!pair) return;
            if ([...pair.querySelectorAll('textarea')].some(el => el.value) && !confirm('移除这组公开样例吗？')) return;
            const target = pair.nextElementSibling || pair.previousElementSibling || blankPair();
            pair.remove();
            if (!pairs.children.length) pairs.append(target);
            numberPairs();
            target.querySelector('textarea').focus();
            changed();
        });
    }

    const body = preview.querySelector('[data-preview-body]');
    const title = preview.querySelector('#pv-title');
    const status = preview.querySelector('#pv-status');
    const failure = preview.querySelector('.xmu-preview-failure');
    const retry = preview.querySelector('#pv-retry');
    let request, editPosition;

    async function render() {
        request?.abort();
        request = new AbortController();
        const {signal} = request;
        sync();
        const data = new FormData(form, form.querySelector('#submit_button'));
        data.set('_token', form.dataset.previewToken);
        data.set('preview_form', '1');
        title.textContent = form.querySelector('#title').value.trim();
        title.hidden = !title.textContent;
        failure.hidden = true;
        status.textContent = '正在预览…';
        body.replaceChildren();
        try {
            const response = await fetch(form.dataset.previewUrl, {
                method: 'POST', redirect: 'error', body: data, signal,
            });
            const html = await response.text();
            if (signal.aborted) return;
            if (!response.ok) {
                if (response.status !== 422) throw new Error();
                failure.querySelector('span').textContent = html;
                status.textContent = '';
                retry.hidden = true;
                failure.hidden = false;
                return;
            }
            body.innerHTML = html;
            status.textContent = body.childElementCount || body.textContent.trim() ? '' : '暂无题面内容';
            window.xmuPrepareStatement?.(preview);
        } catch {
            if (signal.aborted) return;
            status.textContent = '';
            failure.querySelector('span').textContent = '预览加载失败';
            retry.hidden = false;
            failure.hidden = false;
        }
    }
    showPreview.hidden = false;
    showPreview.addEventListener('click', () => {
        editPosition = {body: document.body.scrollTop, top: window.scrollY};
        panel.hidden = showPreview.hidden = true;
        preview.hidden = showEdit.hidden = false;
        heading.textContent = '题面预览';
        preview.focus({preventScroll: true});
        document.body.scrollTop = 0;
        window.scrollTo({top: 0, behavior: 'instant'});
        render();
    });
    retry.addEventListener('click', () => {
        preview.focus({preventScroll: true});
        render();
    });
    function returnToEdit() {
        request?.abort();
        preview.hidden = showEdit.hidden = true;
        panel.hidden = showPreview.hidden = false;
        heading.textContent = editTitle;
        layout();
        document.body.scrollTop = editPosition.body;
        window.scrollTo({top: editPosition.top, behavior: 'instant'});
        showPreview.focus({preventScroll: true});
    }
    showEdit.addEventListener('click', returnToEdit);
    form.addEventListener('invalid', () => {
        if (panel.hidden) returnToEdit();
    }, true);

    function focusSample(target) {
        target.focus({preventScroll: true});
        target.select();
        target.closest('label').scrollIntoView({block: 'center', behavior: 'instant'});
    }
    function visitSamples() {
        const match = /^#sample-(\d+)-(input|output)$/.exec(location.hash);
        if (!match && location.hash !== '#samples') return;
        if (panel.hidden) returnToEdit();
        if (match && pairs) {
            const pair = pairs.children[Number(match[1]) - 1];
            if (pair) return focusSample(pair.querySelectorAll('textarea')[match[2] === 'output' ? 1 : 0]);
        }
        (pairs?.querySelector('textarea') ?? samples).focus({preventScroll: true});
        samples.scrollIntoView({block: 'start', behavior: 'instant'});
    }
    window.addEventListener('hashchange', visitSamples);
    window.addEventListener('pagehide', () => {
        request?.abort();
        sync();
    });
    window.addEventListener('pageshow', event => {
        submitting = false;
        if (event.persisted && panel.hidden) render();
        else layout();
        if (event.persisted) return;
        if (unsaved && addSample) {
            for (const pair of pairs.children) {
                const [input, output] = pair.querySelectorAll('textarea');
                if (!!input.value.trim() === !!output.value.trim()) continue;
                const missing = input.value.trim() ? output : input;
                missing.setAttribute('aria-invalid', 'true');
                pair.addEventListener('input', () => missing.removeAttribute('aria-invalid'), {once: true});
                return focusSample(missing);
            }
        }
        visitSamples();
    });
    layout();
})();
