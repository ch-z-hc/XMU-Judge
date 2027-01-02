(() => {
    'use strict';
    const form = document.getElementById('submit_code');
    if (!form) return;
    const language = form.querySelector('#xmu-language-select');
    const entry = form.querySelector('#xmu-entry-input');
    const code = form.querySelector('#xmu-submit-code');
    const mount = form.querySelector('#editor');
    const file = form.querySelector('#answer');
    const status = form.querySelector('#xmu-submit-error');
    const send = form.querySelector('button[type=submit]');
    const modes = form.querySelectorAll('[data-source]');
    const limit = Number(form.dataset.limit);
    let editor, loading = false;
    const activeLanguage = () => language.selectedOptions?.[0] ?? language;
    const meter = form.querySelector('#xmu-source-size');
    const encoder = new TextEncoder();

    function sourceSize() {
        if (!file.disabled) return file.files[0]?.size || 0;
        // multipart 表单将换行转成 CRLF，字节提示与提交校验使用相同口径。
        return encoder.encode(code.value.replace(/\r\n?|\n/g, '\r\n')).length;
    }

    function updateSize() {
        xmuSubmissionEdited(send);
        const size = sourceSize();
        const over = size > limit * 1024;
        const wasOver = meter.classList.contains('over-limit');
        meter.classList.toggle('over-limit', over);
        if (over && !wasOver) window.xmuMotion?.nudge(meter);
        meter.firstElementChild.textContent = size < 1024 || over
            ? size.toLocaleString('en-US') + ' B' : Number((size / 1024).toFixed(2)) + ' KiB';
        if (!status.hidden) message('');
    }
    const extLanguage = {
        cpp: 'cpp23', cc: 'cpp23', cxx: 'cpp23', c: 'c', java: 'java', py: 'py3', kt: 'kt',
    };
    file.addEventListener('change', () => {
        const picked = file.files[0];
        if (picked && language.options) {
            const match = /\.([a-zA-Z0-9]+)$/.exec(picked.name);
            const ext = match?.[1].toLowerCase();
            const wanted = ext ? extLanguage[ext] : null;
            const candidate = wanted
                ? Array.from(language.options).find(o => o.value === wanted || (wanted === 'cpp23' && o.value === 'cpp'))
                : null;
            if (candidate && language.value !== candidate.value) {
                language.value = candidate.value;
                chooseLanguage();
            }
            if (entry.required && !entry.value.trim()) {
                const stem = picked.name.replace(/\.[^.]+$/, '');
                if (/^[A-Za-z_][A-Za-z0-9_]*$/.test(stem)) {
                    entry.value = language.value === 'kt' ? stem + 'Kt' : stem;
                }
            }
        }
        updateSize();
    });
    code.addEventListener('input', updateSize);
    code.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.key === 'Enter' && !event.isComposing) {
            event.preventDefault();
            form.requestSubmit();
        }
    });
    updateSize();

    function chooseLanguage() {
        xmuSubmissionEdited(send);
        const item = activeLanguage();
        const required = item.dataset.requireEntry === '1';
        form.querySelector('#xmu-entry-field').hidden = !required;
        form.querySelector('#xmu-entry-label').textContent = item.dataset.entryDesc;
        entry.required = required;
        entry.disabled = !required;
        entry.placeholder = language.value === 'kt' ? 'MainKt' : 'Main';
        if (editor) window.monaco.editor.setModelLanguage(editor.getModel(), item.dataset.mode);
        message('');
    }
    language.addEventListener('change', chooseLanguage);
    entry.addEventListener('input', () => {
        xmuSubmissionEdited(send);
        message('');
    });
    // 表单解析时已检查历史记录。源码和入口由浏览器恢复，不写入脚本存储。
    const saved = history.state?.xmuSubmit;
    let restoring = !!saved && form.autocomplete === 'on' && saved.owner === form.dataset.owner;
    function historyFields(enable) {
        if (enable) form.autocomplete = 'on';
        for (const [input, name] of [[code, 'code'], [entry, 'entry_point']]) {
            input.name = enable ? name + '-' + form.dataset.owner : name;
            if (enable) input.disabled = false;
        }
    }
    if (restoring) historyFields(true);
    else chooseLanguage();
    window.addEventListener('pagehide', () => {
        syncCode();
        // 返回时保留提交方式，源文件始终由用户重新选择。
        file.value = '';
        if (typeof xmuPageState !== 'string') return;
        const {top, bottom} = form.getBoundingClientRect();
        const xmuSubmit = {
            login: xmuPageState, owner: form.dataset.owner, language: language.value,
            file: !file.disabled, visible: top < innerHeight && bottom > 0
        };
        try {
            history.replaceState({...history.state, xmuSubmit}, '');
            historyFields(true);
        } catch { /* 无法标记当前历史记录时保持关闭。 */ }
    });
    // 浏览器可能在 pageshow 后才回填语言和文本框，Monaco 应以恢复后的内容初始化。
    window.addEventListener('pageshow', event => requestAnimationFrame(() => {
        // 首屏图片可能晚于用户的第一次提交。仅在返回时重设表单状态。
        if (!event.persisted && !restoring) return;
        historyFields(false);
        if (restoring && Array.from(language.options || []).some(option => option.value === saved.language)) {
            language.value = saved.language;
        }
        chooseLanguage();
        if (!event.persisted && restoring) {
            restoring = false;
            if (saved.file) form.querySelector('[data-source=file]').click();
            if (saved.visible && form.getBoundingClientRect().top >= innerHeight) {
                form.scrollIntoView({block: 'start', behavior: 'instant'});
            }
            if (saved.visible || form.getBoundingClientRect().top < innerHeight) loadEditor();
        }
        code.disabled = !file.disabled;
        updateSize();
    }));

    // 慢网或编辑器加载失败时，原生文本框一直可用。用户已开始输入时不抢焦点。
    async function loadEditor() {
        if (editor || loading || code.disabled || restoring) return;
        loading = true;
        try {
            await window.xmuLoadEditor(form);
            if (code.disabled || document.activeElement === code) return;
            mount.hidden = false;
            editor = window.createCodeEditor(mount, activeLanguage().dataset.mode, code.value);
            editor.updateOptions({ariaLabel: code.getAttribute('aria-label'), minimap: {enabled: false}});
            // 一些浏览器在 pagehide 之前保存表单，编辑时就要同步原生文本框。
            editor.onDidChangeModelContent(() => {
                syncCode();
                updateSize();
            });
            if (window.monaco?.KeyMod && window.monaco?.KeyCode) {
                editor.addCommand(window.monaco.KeyMod.CtrlCmd | window.monaco.KeyCode.Enter, () => {
                    form.requestSubmit();
                });
            }
            window.editor = editor;
            code.hidden = true;
        } catch {
            editor?.dispose();
            editor = null;
            mount.hidden = true;
        } finally {
            loading = false;
        }
    }
    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver(entries => {
            if (entries.some(entry => entry.isIntersecting)) {
                observer.disconnect();
                loadEditor();
            }
        }, {rootMargin: '100px'});
        observer.observe(form);
    } else {
        loadEditor();
    }
    document.querySelector('a[href="#submit_code"]')?.addEventListener('click', loadEditor);
    code.addEventListener('blur', loadEditor);

    function syncCode() {
        if (editor) code.value = editor.getValue();
    }

    function message(text) {
        status.textContent = text;
        status.hidden = !text;
        if (text) status.scrollIntoView({block: 'nearest'});
    }

    modes.forEach(button => button.addEventListener('click', () => {
        if (button.getAttribute('aria-pressed') === 'true') return;
        const useFile = button.dataset.source === 'file';
        for (const mode of modes) {
            mode.setAttribute('aria-pressed', String(mode === button));
        }
        file.disabled = !useFile;
        updateSize();
        form.querySelector('#xmu-file-panel').hidden = !useFile;
        code.disabled = useFile;
        code.hidden = useFile || !!editor;
        mount.hidden = useFile || !editor;
        if (!useFile) {
            if (editor) editor.layout();
            else loadEditor();
        }
        message('');
    }));

    form.addEventListener('submit', event => {
        event.preventDefault();
        if (send.disabled) return;
        if (restoring) {
            restoring = false;
            historyFields(false);
            chooseLanguage();
        }
        if (entry.required && !entry.value.trim()) {
            message('请填写程序入口。');
            entry.focus();
            return;
        }
        const useFile = !file.disabled;
        syncCode();
        if (useFile ? !file.files[0]?.size : !code.value.trim()) {
            message(useFile ? '请选择非空源文件。' : '请先输入代码。');
            return;
        }
        if (sourceSize() > limit * 1024) {
            message('源代码超过 ' + limit + ' KiB，请缩小后再提交。');
            return;
        }
        xmuPostSubmission(form, send, message);
    });
})();
