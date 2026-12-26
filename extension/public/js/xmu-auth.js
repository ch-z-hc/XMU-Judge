(() => {
    'use strict';
    const registration = document.querySelector('#reg-username[data-check]');
    if (registration) {
        const field = registration.closest('.field');
        const error = document.getElementById('username-error');
        let timer, request;
        const showTaken = taken => {
            field.classList.toggle('error', taken);
            if (taken) registration.setAttribute('aria-invalid', 'true');
            else registration.removeAttribute('aria-invalid');
            error.textContent = taken ? registration.dataset.taken : '';
        };
        const check = async () => {
            clearTimeout(timer);
            timer = null;
            const username = registration.value.trim();
            if (!/^[a-zA-Z0-9_][a-zA-Z0-9_.-]{2,31}$/.test(username)) return;
            const controller = new AbortController();
            request = controller;
            try {
                const response = await fetch(registration.dataset.check, {
                    method: 'POST', signal: controller.signal,
                    body: new URLSearchParams({username, _token: registration.form.elements._token.value})
                });
                if (!response.ok) return;
                const {taken} = await response.json();
                if (!controller.signal.aborted && username === registration.value.trim()) {
                    showTaken(taken === true);
                }
            } catch {
                // 网络异常时仍可提交，注册事务会再次校验。
            }
        };
        const schedule = event => {
            clearTimeout(timer);
            request?.abort();
            showTaken(false);
            timer = event.isComposing ? null : setTimeout(check, 300);
        };
        registration.addEventListener('input', schedule);
        registration.addEventListener('compositionend', schedule);
        registration.addEventListener('blur', () => {
            if (timer) check();
        });
        registration.form.addEventListener('submit', event => {
            if (registration.getAttribute('aria-invalid') === 'true') {
                event.preventDefault();
                registration.focus();
            }
        });
    }

    // 保留原生 datalist 作为无脚本回退，增强后仍只提交输入框的值。
    for (const input of document.querySelectorAll('.xmu-registration .xmu-pick-search input[list]')) {
        const source = input.list;
        const options = Array.from(source.options, item => item.value);
        const years = input.name === 'grade';
        const list = document.createElement('div');
        list.id = source.id;
        list.hidden = true;
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', input.labels[0].textContent);
        input.removeAttribute('list');
        source.replaceWith(list);
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-controls', list.id);
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');

        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.tabIndex = -1;
        toggle.setAttribute('aria-label', '展开' + input.labels[0].textContent + '选项');
        toggle.setAttribute('aria-controls', list.id);
        input.after(toggle);

        let active = -1;
        function close() {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            active = -1;
        }
        function position() {
            if (list.hidden) return;
            const box = input.getBoundingClientRect();
            const view = window.visualViewport;
            const top = view?.offsetTop || 0;
            const header = document.querySelector('.xmu-navigation')?.getBoundingClientRect().bottom || 0;
            const above = box.top - Math.max(top, header) - 8;
            const below = top + (view?.height || innerHeight) - box.bottom - 8;
            const flip = below < 240 && above > below;
            list.classList.toggle('above', flip);
            list.style.maxHeight = 'min(17rem, ' + Math.max(0, flip ? above : below) + 'px)';
        }
        function show(query = '') {
            close();
            const matches = options.filter(text => years ? text.startsWith(query) : text.includes(query));
            list.replaceChildren(...matches.map((text, index) => {
                const row = document.createElement('div');
                row.id = list.id + '-' + index;
                row.setAttribute('role', 'option');
                row.textContent = text;
                return row;
            }));
            if (!matches.length) return;
            list.hidden = false;
            list.scrollTop = 0;
            input.setAttribute('aria-expanded', 'true');
            position();
        }
        function choose(row) {
            if (row && input.value !== row.textContent) {
                input.value = row.textContent;
                input.dispatchEvent(new Event('change', {bubbles: true}));
            }
            close();
        }
        function complete() {
            if (!list.hidden && list.childElementCount === 1 && input.value.trim().length > 1) {
                choose(list.firstElementChild);
            } else close();
        }
        function filter() {
            if (document.activeElement === input) show(input.value.trim());
        }
        input.addEventListener('click', () => { if (list.hidden) show(); });
        input.addEventListener('input', event => event.isComposing ? close() : filter());
        input.addEventListener('compositionend', filter);
        input.addEventListener('blur', complete);
        toggle.addEventListener('mousedown', event => event.preventDefault());
        toggle.addEventListener('click', () => {
            input.focus();
            if (list.hidden || list.childElementCount < options.length) show();
            else close();
        });
        list.addEventListener('mousedown', event => event.preventDefault());
        list.addEventListener('click', event => {
            const row = event.target.closest('[role=option]');
            if (row) choose(row);
        });
        input.addEventListener('keydown', event => {
            if (event.isComposing || event.keyCode === 229) return;
            if (event.key === 'Escape') return close();
            if (event.key === 'Tab' && active >= 0) return choose(list.children[active]);
            if (event.key === 'Enter' && !list.hidden) {
                event.preventDefault();
                return active >= 0 ? choose(list.children[active]) : complete();
            }
            if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
            event.preventDefault();
            if (list.hidden) show();
            const rows = list.children;
            rows[active]?.removeAttribute('aria-selected');
            const step = event.key === 'ArrowDown' ? 1 : -1;
            active = active < 0 ? (step > 0 ? 0 : rows.length - 1) : (active + step + rows.length) % rows.length;
            rows[active].setAttribute('aria-selected', 'true');
            input.setAttribute('aria-activedescendant', rows[active].id);
            rows[active].scrollIntoView({block: 'nearest'});
        });
        for (const view of [window, window.visualViewport]) {
            view?.addEventListener('resize', position);
            view?.addEventListener('scroll', position);
        }
    }

    for (const field of document.querySelectorAll('main input[type="password"]')) {
        let wrapper = field.closest('.ui.input');
        if (!wrapper) {
            wrapper = document.createElement('div');
            field.before(wrapper);
            wrapper.append(field);
        }
        wrapper.classList.add('xmu-password');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'xmu-reveal';
        button.setAttribute('aria-controls', field.id);
        const label = field.labels[0]?.textContent || field.getAttribute('aria-label') || '密码';
        const toggle = visible => {
            field.type = visible ? 'text' : 'password';
            button.textContent = visible ? '隐藏' : '显示';
            button.setAttribute('aria-label', button.textContent + label);
        };
        toggle(false);
        button.addEventListener('click', () => {
            toggle(field.type === 'password');
        });
        field.form.addEventListener('submit', () => toggle(false));
        window.addEventListener('pageswap', () => toggle(false));
        window.addEventListener('pagehide', () => toggle(false));
        wrapper.append(button);
    }

    const send = document.getElementById('send-code');
    if (!send) return;
    // 浏览器后退时也可能回填明文验证码。
    const protectCode = event => {
        if (document.getElementById('mail-code').value) event.viewTransition?.skipTransition();
    };
    window.addEventListener('pageswap', protectCode);
    window.addEventListener('pagereveal', protectCode);
    const address = document.getElementById('mail-address');
    const confirm = document.getElementById('confirm-code');
    send.addEventListener('click', event => {
        if (!address.reportValidity()) event.preventDefault();
    });
    send.form.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.isComposing && event.target.tagName === 'INPUT') {
            event.preventDefault();
            if (event.target === address && !send.disabled) send.click();
            else confirm.click();
        }
    });
    if (send.dataset.sent === '1') {
        const until = Date.now() + 60000;
        const tick = () => {
            const seconds = Math.ceil((until - Date.now()) / 1000);
            send.disabled = seconds > 0 && address.value === address.defaultValue;
            send.textContent = send.disabled ? seconds + ' 秒后重发' : '重新发送';
            if (seconds <= 0) clearInterval(timer);
        };
        const timer = setInterval(tick, 1000);
        address.addEventListener('input', tick);
        tick();
    }
})();
