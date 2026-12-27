(() => {
    'use strict';
    const form = document.getElementById('form_upload');
    const file = form.elements.testdata_zip;
    const button = form.querySelector('button[type=submit]');
    const dialog = document.getElementById('upload-confirm');
    const error = document.getElementById('upload-error');
    let approved;
    button.disabled = false;
    file.addEventListener('change', () => { error.hidden = true; });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (button.disabled || dialog.open) return;
        const body = new FormData(form);
        body.set('action', 'preview');
        error.hidden = true;
        button.disabled = file.disabled = true;
        button.textContent = '正在核对…';
        try {
            const response = await fetch(form.action, {method: 'POST', body, cache: 'no-store'});
            if (response.redirected || !response.headers.get('Content-Type')?.includes('application/json')) {
                throw new Error();
            }
            const data = await response.json();
            if (!response.ok || !data.confirmation) {
                error.textContent = data.error || '无法读取数据包，请检查文件。';
                error.hidden = false;
                return;
            }
            dialog.querySelector('[data-new-samples]').textContent = data.samples;
            dialog.querySelector('[data-new-tests]').textContent = data.tests;
            approved = data.confirmation;
            dialog.returnValue = '';
            dialog.showModal();
        } catch {
            error.textContent = '未能核对数据。请检查网络和登录状态后重试。';
            error.hidden = false;
        } finally {
            button.disabled = file.disabled = false;
            button.textContent = '核对数据';
        }
    });
    dialog.addEventListener('close', () => {
        if (dialog.returnValue !== 'apply' || !approved) {
            button.focus();
            return;
        }
        form.elements.confirmation.value = approved;
        approved = null;
        button.disabled = true;
        button.textContent = '正在保存…';
        form.submit();
    });
})();
