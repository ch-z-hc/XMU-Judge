(() => {
    'use strict';
    const form = document.getElementById('form_upload');
    const file = document.getElementById('upload_file');
    const kind = document.getElementById('data-kind');
    const hint = document.getElementById('data-format');
    const defaultHint = hint.textContent;
    const button = form.querySelector('button[type=submit]');
    const dialog = document.getElementById('upload-confirm');
    const title = dialog.querySelector('h2');
    const apply = dialog.querySelector('[value=apply]');
    const defaultTitle = title.textContent;
    const defaultApply = apply.textContent;
    const error = document.getElementById('upload-error');
    const selectAll = document.getElementById('select-all');
    const remove = document.getElementById('delete-selected');
    const cases = [...document.querySelectorAll('input[name="ranks[]"]')];
    let approved;

    function selectedFiles() {
        const files = [...file.files];
        const hasZip = files.some(f => /\.zip$/i.test(f.name));
        const zipOnly = hasZip && files.length === 1;
        kind.hidden = !files.length || hasZip;
        hint.textContent = zipOnly ? 'ZIP 将替换全部数据，解压后最多 32 MiB。样例放入 sample，正式点放入 secret。' : defaultHint;
        form.elements.file_count.value = files.length;
        const limit = Number(file.dataset.limit);
        let message = '';
        if (hasZip && files.length > 1) {
            message = 'ZIP 数据包须单独上传，请不要与其他测试点文件同时选择。';
        } else if (files.length > limit) {
            message = `一次最多选择 ${limit} 个文件，更多数据请分批追加。`;
        } else if (files.some(f => f.size > 8 * 1024 * 1024)) {
            message = '每个文件不能超过 8 MiB。';
        } else if (files.reduce((total, f) => total + f.size, 0) > 32 * 1024 * 1024) {
            message = '一次上传不能超过 32 MiB，请分批追加。';
        }
        error.textContent = message;
        error.hidden = !message;
        button.disabled = !files.length || Boolean(message);
        return files.length > 0 && !message;
    }

    function showUpload(data) {
        const append = data.mode === 'append';
        const sample = form.elements.data_kind.value === 'sample';
        const files = dialog.querySelector('[data-appended-files]');
        const names = [...file.files].filter(f => /\.in$/i.test(f.name)).map(f => f.name)
            .sort((a, b) => a.localeCompare(b, 'en', {numeric: true, sensitivity: 'base'}));
        title.textContent = append ? `追加 ${names.length} ${sample ? '组公开样例' : '个正式点'}` : defaultTitle;
        apply.textContent = append ? '确认追加' : defaultApply;
        files.hidden = !append;
        files.textContent = names.join('、');
        const samples = dialog.querySelector('[data-new-samples]');
        samples.textContent = data.samples;
        dialog.querySelector('[data-new-tests]').textContent = data.tests;
        dialog.querySelector('[data-total-label]').textContent = append ? '追加后' : '本次';
        const warning = dialog.querySelector('[data-replace-note]');
        if (warning) warning.hidden = append;
        const note = dialog.querySelector('[data-sample-note]');
        if (note) note.hidden = append ? !sample : !data.samples && !Number(samples.dataset.original);
        approved = data.confirmation;
        dialog.returnValue = '';
        dialog.showModal();
    }

    let lastSelectedCount = 0;
    function updateSelection() {
        if (!remove) return;
        const count = cases.filter(input => input.checked).length;
        selectAll.checked = count === cases.length;
        selectAll.indeterminate = count > 0 && count < cases.length;
        remove.disabled = !count || button.disabled;
        remove.textContent = count ? `删除所选（${count}）` : '删除所选';
        if (count > 0 && count !== lastSelectedCount) window.xmuMotion?.bump(remove);
        lastSelectedCount = count;
    }

    function busy(value) {
        form.querySelectorAll('button, input:not([type=hidden])').forEach(control => control.disabled = value);
        button.textContent = value ? '正在核对…' : '核对数据';
        if (!value) button.disabled = !file.files.length || !error.hidden;
        updateSelection();
    }

    file.addEventListener('change', () => {
        selectedFiles();
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (button.disabled || dialog.open || !selectedFiles()) return;
        const body = new FormData(form);
        body.set('action', 'preview');
        busy(true);
        try {
            const response = await fetch(form.action, {method: 'POST', body, cache: 'no-store'});
            if (response.redirected || !response.headers.get('Content-Type')?.includes('application/json')) {
                throw new Error();
            }
            const data = await response.json();
            if (!response.ok || !data.confirmation) {
                error.textContent = data.error || '无法读取测试数据，请检查文件。';
                error.hidden = false;
                return;
            }
            showUpload(data);
        } catch {
            error.textContent = '未能核对数据。请检查网络和登录状态后重试。';
            error.hidden = false;
        } finally {
            busy(false);
        }
    });
    dialog.addEventListener('close', () => {
        const accepted = approved;
        approved = null;
        if (dialog.returnValue !== 'apply' || !accepted) {
            button.focus();
            return;
        }
        form.elements.confirmation.value = accepted;
        button.disabled = true;
        button.textContent = '正在保存…';
        form.submit();
    });

    if (remove) {
        const confirm = document.getElementById('delete-confirm');
        const submit = confirm.querySelector('[name=confirmed]');
        selectAll.addEventListener('change', () => {
            cases.forEach(input => input.checked = selectAll.checked);
            updateSelection();
        });
        cases.forEach(input => input.addEventListener('change', updateSelection));
        remove.addEventListener('click', () => {
            const selected = cases.filter(input => input.checked);
            if (!selected.length) return;
            confirm.querySelector('[name=delete_count]').value = selected.length;
            document.getElementById('delete-title').textContent = `删除 ${selected.length} 个测试点？`;
            document.getElementById('delete-ranks').textContent = selected.map(input =>
                '#' + input.value + (input.hasAttribute('data-sample') ? '（样例）' : '')
            ).join('、');
            const note = confirm.querySelector('[data-sample-note]');
            if (note) note.hidden = !selected.some(input => input.hasAttribute('data-sample'));
            const tests = cases.filter(input => !input.hasAttribute('data-sample'));
            confirm.querySelector('[data-empty-tests]').hidden = !tests.length || tests.some(input => !input.checked);
            submit.disabled = false;
            confirm.showModal();
        });
        confirm.querySelector('[value=cancel]').addEventListener('click', () => confirm.close());
        confirm.addEventListener('close', () => submit.disabled = true);
        confirm.querySelector('form').addEventListener('submit', event => {
            if (!confirm.open || event.submitter?.name !== 'confirmed') event.preventDefault();
        });
    }
    window.addEventListener('pageshow', () => {
        busy(false);
        selectedFiles();
    });
})();
