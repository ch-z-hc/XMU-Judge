(() => {
    'use strict';

    const form = document.getElementById('problem_edit_form');
    const edit = form.querySelector('#edit_tab');
    const preview = form.querySelector('#preview_tab');
    const panel = form.querySelector('#problem-editor');
    const fields = [...form.querySelectorAll('.xmu-markdown-field')].map(row => {
        const input = row.querySelector('textarea');
        return {
            input,
            label: row.querySelector('label'),
            mount: row.querySelector('.editor'),
            output: form.querySelector('[data-preview="' + input.name + '"]'),
        };
    });

    // 浏览器只滚动到输入光标，切换字段时一并露出字段名和编辑区域。
    form.addEventListener('keydown', event => {
        if (event.key !== 'Tab') return;
        requestAnimationFrame(() => {
            const field = document.activeElement.closest('.xmu-markdown-field');
            if (field && form.contains(field) && document.activeElement !== event.target) {
                field.scrollIntoView({block: 'nearest', behavior: 'instant'});
            }
        });
    }, true);

    function initEditors() {
        if (panel.hidden || !window.createMarkdownEditor) return;
        for (const field of fields) {
            if (field.editor) {
                field.editor.layout();
                continue;
            }
            const {input, mount, label} = field;
            if (input === document.activeElement) continue;
            mount.hidden = false;
            try {
                field.editor = window.createMarkdownEditor(mount, input.value, input);
                field.editor.updateOptions({ariaLabel: label.textContent});
                label.addEventListener('click', () => field.editor.focus());
                input.hidden = true;
            } catch {
                mount.hidden = true;
            }
        }
    }

    function value(field) {
        return field.editor ? field.editor.getValue() : field.input.value;
    }

    async function render(field, text, signal) {
        const output = field.output;
        output.classList.remove('xmu-preview-failure');
        output.textContent = '正在预览…';
        try {
            const response = await fetch(form.dataset.previewUrl, {
                method: 'POST', redirect: 'error', signal,
                body: new URLSearchParams({_token: form.dataset.previewToken, s: text}),
            });
            if (!response.ok) throw new Error();
            const html = await response.text();
            if (signal.aborted) return;
            output.innerHTML = html;
            output.querySelectorAll('pre').forEach(pre => {
                if (pre.closest('.ui.existing.segment')) return;
                const segment = document.createElement('div');
                segment.className = 'ui existing segment';
                pre.replaceWith(segment);
                segment.append(pre);
            });
            window.xmuRenderMath?.(output);
        } catch {
            if (signal.aborted) return;
            output.textContent = '预览加载失败';
            output.classList.add('xmu-preview-failure');
            const retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'ui small button';
            retry.textContent = '重试';
            retry.setAttribute('aria-label', '重试预览' + field.label.textContent);
            retry.addEventListener('click', () => {
                output.tabIndex = -1;
                output.focus({preventScroll: true});
                render(field, text, signal);
            });
            output.append(retry);
        }
    }

    async function runLint(signal) {
        const box = form.querySelector('#pv-lint');
        if (!box || !form.dataset.lintUrl) return;
        box.hidden = false;
        box.className = 'ui message xmu-statement-lint';
        box.textContent = '正在检查题面规范…';
        const body = new URLSearchParams({_token: form.dataset.previewToken});
        for (const field of fields) {
            body.set(field.input.name, value(field));
        }
        try {
            const response = await fetch(form.dataset.lintUrl, {
                method: 'POST', redirect: 'error', signal, body,
            });
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (signal.aborted) return;
            const errors = Array.isArray(data.errors) ? data.errors : [];
            box.replaceChildren();
            const header = document.createElement('div');
            header.className = 'header';
            if (errors.length === 0) {
                box.className = 'ui positive message xmu-statement-lint';
                header.textContent = '题面规范检查通过';
                box.append(header);
            } else {
                box.className = 'ui warning message xmu-statement-lint';
                header.textContent = '题面规范检查未通过（' + errors.length + ' 项）';
                const list = document.createElement('ul');
                list.className = 'list';
                for (const err of errors) {
                    const li = document.createElement('li');
                    li.textContent = err;
                    list.append(li);
                }
                box.append(header, list);
            }
        } catch {
            if (signal.aborted) return;
            box.className = 'ui warning message xmu-statement-lint';
            box.textContent = '题面规范检查加载失败';
        }
    }

    // 切回编辑时中止旧请求，晚到的响应不能覆盖下一版预览。
    let current;
    preview.addEventListener('click', () => {
        current?.abort();
        current = new AbortController();
        const title = form.querySelector('#pv-title');
        title.textContent = form.querySelector('#title').value.trim();
        title.hidden = !title.textContent;
        let empty = true;
        for (const field of fields) {
            const text = value(field);
            const section = field.output.closest('section');
            section.hidden = !text.trim();
            if (!section.hidden) {
                empty = false;
                render(field, text, current.signal);
            }
        }
        form.querySelector('#pv-empty').hidden = !empty;
        runLint(current.signal);
    });
    edit.addEventListener('click', () => {
        current?.abort();
        requestAnimationFrame(initEditors);
    });
    form.addEventListener('invalid', () => {
        if (panel.hidden) edit.click();
    }, true);
    window.addEventListener('pagehide', () => {
        current?.abort();
        for (const field of fields) field.input.value = value(field);
    });

    window.addEventListener('pageshow', event => {
        if (event.persisted && panel.hidden) preview.click();
    });

    // 初始化失败时继续使用可直接提交的文本框。
    window.xmuLoadEditor(form).then(initEditors).catch(() => {});
})();
