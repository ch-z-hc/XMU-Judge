(() => {
    'use strict';
    const forms = 'form[data-xmu-image], form[data-xmu-person]';
    const fields = '.xmu-profile-fields [name]';

    function unsaved(form) {
        if (form.hasAttribute('aria-busy') || form.elements.image?.files.length) return true;
        return Array.from(form.querySelectorAll(fields)).some(field =>
            field.value !== (field.defaultValue ?? field.querySelector('option[selected]')?.value ?? ''));
    }

    function protect(event) {
        event.preventDefault();
        event.returnValue = true;
    }
    function updateGuard() {
        if (Array.from(document.querySelectorAll(forms)).some(unsaved)) window.addEventListener('beforeunload', protect);
        else window.removeEventListener('beforeunload', protect);
    }
    for (const type of ['input', 'change']) {
        document.addEventListener(type, event => {
            const form = event.target.form;
            if (!form?.matches(forms)) return;
            form.querySelector('[data-profile-status]').hidden = true;
            form.querySelector('[role=alert]').textContent = '';
            updateGuard();
        });
    }
    document.addEventListener('hide.bs.modal', event => {
        const dialog = event.target;
        if (!dialog.matches('#xmu-profile-dialog') || !dialog.querySelector(forms)) return;
        const pending = Array.from(dialog.querySelectorAll(forms)).filter(unsaved);
        if (pending.some(form => form.hasAttribute('aria-busy')) ||
            (pending.length && !window.confirm('资料或图片尚未保存，放弃修改并关闭？'))) {
            event.preventDefault();
            return;
        }
        // DOMjudge 会在 hidden 事件中移除弹窗，再检查页面上是否还需要离开提示。
        const reloadAfter = dialog.dataset.xmuCompleted === '1';
        dialog.addEventListener('hidden.bs.modal', () => {
            queueMicrotask(() => {
                updateGuard();
                if (reloadAfter && !Array.from(document.querySelectorAll(forms)).some(unsaved)) {
                    location.reload();
                }
            });
        }, {once: true});
    });

    const setActions = (trigger, expanded) => {
        trigger.setAttribute('aria-expanded', String(expanded));
        trigger.form.querySelector('.xmu-photo-actions').hidden = !expanded;
    };
    document.addEventListener('click', event => {
        const trigger = event.target.closest('.xmu-profile-photo[aria-expanded]');
        if (trigger) {
            setActions(trigger, trigger.getAttribute('aria-expanded') !== 'true');
            trigger.focus({preventScroll: true});
            return;
        }
        const picker = event.target.closest('[data-xmu-image] [data-pick-image]');
        const cancel = event.target.closest('[data-xmu-image] [data-cancel-image]');
        const open = document.querySelector('.xmu-profile-photo[aria-expanded=true]');
        if (open && (picker || cancel || !event.target.closest('.xmu-photo-actions'))) setActions(open, false);
        if (cancel) {
            const form = cancel.form;
            const preview = form.querySelector('img');
            form.elements.image.value = '';
            if (preview.dataset.original) preview.src = preview.dataset.original;
            form.querySelector('[data-save]').hidden = true;
            cancel.hidden = true;
            form.querySelector('[role=alert]').textContent = '';
            updateGuard();
            form.querySelector('.xmu-profile-photo')?.focus({preventScroll: true});
            return;
        }
        if (picker) {
            picker.form.querySelector('.xmu-profile-photo').focus({preventScroll: true});
            picker.form.elements.image.click();
        }
    });

    // 先收起头像操作，保留当前资料弹窗。
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        const trigger = event.target.closest('[data-xmu-image]')?.querySelector('.xmu-profile-photo[aria-expanded=true]');
        if (!trigger) return;
        event.stopPropagation();
        setActions(trigger, false);
        trigger.focus({preventScroll: true});
    }, true);

    document.addEventListener('change', event => {
        const input = event.target;
        if (!input.matches('[data-xmu-image] input[type=file]')) return;
        const form = input.form;
        const file = input.files[0];
        const error = form.querySelector('[role=alert]');
        const preview = form.querySelector('img');
        const save = form.querySelector('[data-save]');
        const cancel = form.querySelector('[data-cancel-image]');
        const reject = message => {
            input.value = '';
            error.textContent = message;
            updateGuard();
        };
        preview.dataset.original ??= preview.src;
        error.textContent = '';
        save.hidden = true;
        if (cancel) cancel.hidden = true;
        preview.src = preview.dataset.original;
        if (!file) return;
        if (file.size > Number(form.dataset.maxBytes)) {
            reject('请上传不超过 5 MB 的图片。');
            return;
        }
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
            reject('请选择 JPG、PNG 或 WebP 图片。');
            return;
        }
        const reader = new FileReader();
        const fail = () => {
            if (input.files[0] === file) reject('无法读取这张图片，请更换文件。');
        };
        reader.onerror = fail;
        reader.onload = () => {
            if (input.files[0] !== file) return;
            const img = new Image();
            img.onerror = fail;
            img.onload = () => {
                if (input.files[0] !== file) return;
                preview.src = img.src;
                save.hidden = false;
                if (cancel) cancel.hidden = false;
            };
            img.src = reader.result;
        };
        reader.readAsDataURL(file);
    });

    function savedImage(form, image) {
        const trigger = form.querySelector('.xmu-profile-photo');
        const preview = trigger.querySelector('img');
        preview.src = preview.dataset.original = image || form.dataset.defaultImage;
        form.elements.image.value = '';
        form.querySelector('[data-save]').hidden = true;
        const cancel = form.querySelector('[data-cancel-image]');
        if (cancel) cancel.hidden = true;
        setActions(trigger, false);
        trigger.setAttribute('aria-label', image ? '编辑榜单图片' : '更换榜单图片');
        trigger.toggleAttribute('data-pick-image', !image);
        if (image) trigger.setAttribute('aria-controls', 'xmu-photo-actions');
        else {
            trigger.removeAttribute('aria-controls');
            trigger.removeAttribute('aria-expanded');
        }
        for (const img of document.querySelectorAll('a[data-ajax-modal] > img.xmu-team-image')) {
            if (img.parentElement.getAttribute('href') === form.dataset.owner) img.src = preview.src;
        }
    }

    function savedPerson(form, {completed, awards}) {
        for (const field of form.querySelectorAll(fields)) {
            if (field.options) {
                for (const option of field.options) option.defaultSelected = option.selected;
            } else field.defaultValue = field.value = field.value.trim();
        }
        if (typeof awards === 'string') {
            form.parentElement.querySelector('.xmu-profile-awards')?.remove();
            form.insertAdjacentHTML('afterend', awards);
        }
        // 首次补齐资料后，关闭弹窗自动刷新页面解锁提交/虚拟参赛；同时保留链接兜底。
        if (completed) {
            const dialog = form.closest('#xmu-profile-dialog');
            if (dialog) dialog.dataset.xmuCompleted = '1';
            for (const link of document.querySelectorAll('a[data-xmu-complete-profile]')) {
                link.removeAttribute('data-ajax-modal');
                link.removeAttribute('aria-haspopup');
                link.href = location.pathname + location.search;
                link.textContent = link.textContent.trim().replace('完善资料', '刷新页面');
            }
        }
    }

    document.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches(forms)) return;
        event.preventDefault();
        if (form.hasAttribute('aria-busy')) return;
        const error = form.querySelector('[role=alert]');
        const status = form.querySelector('[data-profile-status]');
        const body = new FormData(form);
        if (event.submitter?.name === 'remove') {
            const confirmText = form.elements.image.files.length
                ? '所选图片尚未保存，确定恢复默认榜单图片吗？'
                : '确定删除当前自定义榜单图片并恢复默认吗？';
            if (!window.confirm(confirmText)) return;
            body.delete('image');
            body.set('remove', '1');
        } else if (form.hasAttribute('data-xmu-image') && !form.elements.image.files.length) {
            error.textContent = '请先选择图片。';
            return;
        }
        // 只锁住本次提交的控件，包括弹窗底部通过 form 属性关联的保存按钮。
        const controls = Array.from(form.elements).filter(control => !control.disabled);
        form.setAttribute('aria-busy', 'true');
        controls.forEach(control => control.disabled = true);
        error.textContent = '';
        status.hidden = false;
        status.textContent = '正在保存…';
        updateGuard();
        try {
            const result = await fetch(form.action, {
                method: 'POST', body, headers: {'X-Requested-With': 'XMLHttpRequest'}
            });
            if (result.redirected || result.status === 403) {
                error.textContent = '登录状态已变化，请重新登录后再试。';
                return;
            }
            if (result.status === 422) {
                error.textContent = await result.text();
                return;
            }
            if (!result.ok) throw new Error();
            const saved = await result.json();
            if (!saved?.message) throw new Error();
            if (form.hasAttribute('data-xmu-image')) {
                if (saved.image !== null && !saved.image?.startsWith('data:image/png;base64,')) throw new Error();
                savedImage(form, saved.image);
            } else savedPerson(form, saved);
            status.textContent = saved.message;
        } catch {
            error.textContent = '未能确认保存结果，内容已保留，请稍后重试。';
        } finally {
            form.removeAttribute('aria-busy');
            controls.forEach(control => control.disabled = false);
            updateGuard();
            status.hidden = Boolean(error.textContent);
            (status.hidden ? error : status).scrollIntoView({block: 'nearest'});
            if (document.activeElement === document.body || document.activeElement === form.closest('.modal')) {
                const focus = form.hasAttribute('data-xmu-image') ? form.querySelector('.xmu-profile-photo') : event.submitter;
                focus?.focus({preventScroll: true});
            }
        }
    });
})();
