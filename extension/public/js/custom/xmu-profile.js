(() => {
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-xmu-image] [data-pick-image]');
        if (!button) return;
        const trigger = button.form.querySelector('.xmu-profile-photo');
        bootstrap.Dropdown.getInstance(trigger)?.hide();
        trigger.focus({preventScroll: true});
        button.form.elements.image.click();
    });

    document.addEventListener('change', event => {
        const input = event.target;
        if (!input.matches('[data-xmu-image] input[type=file]')) return;
        const form = input.form;
        const file = input.files[0];
        const error = form.querySelector('[role=alert]');
        const preview = form.querySelector('img');
        const save = form.querySelector('[data-save]');
        preview.dataset.original ??= preview.src;
        error.textContent = '';
        save.hidden = true;
        preview.src = preview.dataset.original;
        if (!file) return;
        if (file.size > Number(form.dataset.maxBytes)) {
            error.textContent = '请上传不超过 5 MB 的图片。';
            return;
        }
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
            error.textContent = '请选择 JPG、PNG 或 WebP 图片。';
            return;
        }
        const reader = new FileReader();
        const fail = () => {
            if (input.files[0] === file) error.textContent = '无法读取这张图片，请更换文件。';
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
            };
            img.src = reader.result;
        };
        reader.readAsDataURL(file);
    });

    document.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches('form[data-xmu-image], form[data-xmu-person]')) return;
        event.preventDefault();
        const error = form.querySelector('[role=alert]');
        const body = new FormData(form);
        if (event.submitter?.name === 'remove') {
            body.delete('image');
            body.set('remove', '1');
        } else if (form.hasAttribute('data-xmu-image') && !form.elements.image.files.length) {
            error.textContent = '请先选择图片。';
            return;
        }
        const buttons = new Set(form.querySelectorAll('button'));
        if (event.submitter) buttons.add(event.submitter);
        form.setAttribute('aria-busy', 'true');
        buttons.forEach(button => button.disabled = true);
        try {
            const result = await fetch(form.action, {
                method: 'POST', body, headers: {'X-Requested-With': 'XMLHttpRequest'}
            });
            if (result.status === 422) {
                error.textContent = await result.text();
                return;
            }
            if (result.status !== 204) throw new Error();
            location.reload();
        } catch {
            error.textContent = '保存失败，请刷新后重试。';
        } finally {
            form.removeAttribute('aria-busy');
            if (error.textContent) error.scrollIntoView({block: 'nearest'});
            buttons.forEach(button => button.disabled = false);
            if (error.textContent && document.activeElement === document.body) {
                const retry = event.submitter?.name === 'remove' ? form.querySelector('.xmu-profile-photo') : event.submitter;
                retry?.focus({preventScroll: true});
            }
        }
    });
})();
