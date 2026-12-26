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

    const college = document.getElementById('college');
    const other = document.getElementById('college-other');
    if (college && other) {
        const updateCollege = () => {
            const custom = college.value === '其他';
            other.closest('.field').hidden = !custom;
            other.disabled = !custom;
            other.required = custom;
        };
        college.addEventListener('change', updateCollege);
        window.addEventListener('pageshow', updateCollege);
        updateCollege();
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
