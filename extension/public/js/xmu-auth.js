(() => {
    'use strict';
    // 防止慢网时连续回车或双击重复提交。保留提交按钮的表单值，取消导航后也能重试。
    let pending;
    const restore = () => {
        if (!pending) return;
        clearTimeout(pending.timer);
        pending.form.removeAttribute('aria-busy');
        pending.button?.classList.remove('loading');
        pending = null;
    };
    document.addEventListener('submit', event => {
        if (event.defaultPrevented || !event.target.matches('main.xmu-registration form')) return;
        if (pending) {
            event.preventDefault();
            return;
        }
        pending = {form: event.target, button: event.submitter, timer: setTimeout(restore, 2000)};
        pending.form.setAttribute('aria-busy', 'true');
        pending.button?.classList.add('loading');
    });
    // 已开始的表单导航在慢网下可能仍在等待。停止加载时立即允许重试，
    // 未提供导航信号的浏览器保留短暂防重，未通知中止的请求也有超时兜底。
    window.navigation?.addEventListener('navigate', event => {
        const current = pending;
        const source = event.sourceElement;
        if (!current || !event.formData || (source?.form ?? source) !== current.form) return;
        clearTimeout(current.timer);
        current.timer = setTimeout(restore, 5000);
        event.signal.addEventListener('abort', () => {
            if (pending === current) restore();
        }, {once: true});
    });
    window.addEventListener('pageshow', event => { if (event.persisted) restore(); });

    const registration = document.querySelector('#reg-username[data-check]');
    if (registration) {
        const field = registration.closest('.field');
        const error = document.getElementById('username-error');
        let timer, request;
        const showError = message => {
            const invalid = Boolean(message);
            field.classList.toggle('error', invalid);
            if (invalid) registration.setAttribute('aria-invalid', 'true');
            else registration.removeAttribute('aria-invalid');
            error.textContent = message || '';
        };
        const validFormat = username => /^[a-zA-Z0-9_][a-zA-Z0-9_.-]{2,31}$/.test(username);
        const formatHint = '用户名需为 3–32 位字母、数字、下划线、点或短横线，且不能以点或短横线开头。';
        const check = async (showFormat = false) => {
            clearTimeout(timer);
            timer = null;
            const username = registration.value.trim();
            if (!username) {
                showError('');
                return;
            }
            if (!validFormat(username)) {
                if (showFormat) showError(formatHint);
                return;
            }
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
                    showError(taken === true ? registration.dataset.taken : '');
                }
            } catch {
                // 网络异常时仍可提交，注册事务会再次校验。
            }
        };
        const schedule = event => {
            clearTimeout(timer);
            request?.abort();
            showError('');
            timer = event.isComposing ? null : setTimeout(check, 300);
        };
        registration.addEventListener('input', schedule);
        registration.addEventListener('compositionend', schedule);
        registration.addEventListener('blur', () => {
            check(true);
        });
        registration.form.addEventListener('submit', event => {
            const username = registration.value.trim();
            if (username && !validFormat(username)) {
                showError(formatHint);
                event.preventDefault();
                registration.focus();
                return;
            }
            if (registration.getAttribute('aria-invalid') === 'true') {
                event.preventDefault();
                registration.focus();
            }
        });
    }

    const passwordInput = document.querySelector('main input[name="password"]');
    const confirmInput = document.querySelector('main input[name="confirm_password"]');
    if (passwordInput && confirmInput && passwordInput.form === confirmInput.form) {
        const syncMatch = () => {
            if (confirmInput.value && passwordInput.value !== confirmInput.value) {
                confirmInput.setCustomValidity('两次输入的密码不一致。');
            } else {
                confirmInput.setCustomValidity('');
            }
        };
        passwordInput.addEventListener('input', syncMatch);
        confirmInput.addEventListener('input', syncMatch);
        syncMatch();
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

    const address = document.getElementById('mail-address');
    const domain = document.getElementById('mail-domain');
    const code = document.getElementById('mail-code');
    const same = field => field.value.trim().toLowerCase() === field.defaultValue.trim().toLowerCase();
    const unchanged = () => same(address) && (!domain || same(domain));
    if (domain) {
        let previous = address.defaultValue + '@' + domain.defaultValue;
        const status = address.form.querySelector('.xmu-code-status');
        const update = event => {
            if (event?.isComposing) return;
            // 粘贴或自动填充完整地址时拆分；手输 @ 时转到域名框。
            const parts = address.value.trim().split('@');
            if (parts.length === 2) {
                address.value = parts[0];
                if (!parts[1]) {
                    if (event?.type === 'input') {
                        domain.focus();
                        domain.select();
                    }
                } else domain.value = parts[1];
            }
            if (event?.target === domain) domain.value = domain.value.replace(/^@(?=[^@]*$)/, '');
            const current = address.value + '@' + domain.value;
            if (code && current !== previous) code.value = '';
            previous = current;
            if (status) status.hidden = !unchanged();
        };
        for (const field of [address, domain]) {
            field.pattern = '[^@\\s]+';
            field.addEventListener('input', update);
            field.addEventListener('change', update);
            field.addEventListener('paste', event => {
                const text = event.clipboardData?.getData('text').trim() || '';
                if (!/^[^\s@]+@[^\s@]+$/.test(text)) return;
                event.preventDefault();
                address.value = text;
                address.dispatchEvent(new Event('input', {bubbles: true}));
            });
        }
        window.addEventListener('pageshow', update);
    } else if (address && code) {
        address.addEventListener('input', () => {
            code.value = '';
            const status = address.form.querySelector('.xmu-code-status');
            if (status) status.hidden = !unchanged();
        });
    }
    // 浏览器后退时也可能回填明文验证码。
    if (code) {
        // 在 maxlength 截断前处理整段粘贴，保留前导零和原生的分段输入行为。
        code.addEventListener('paste', event => {
            const digits = event.clipboardData?.getData('text').replace(/\s/g, '');
            if (!/^[0-9]{6}$/.test(digits)) return;
            event.preventDefault();
            code.setRangeText(digits, 0, code.value.length, 'end');
            code.dispatchEvent(new Event('input', {bubbles: true}));
        });
        const protectCode = event => {
            if (code.value) event.viewTransition?.skipTransition();
        };
        window.addEventListener('pageswap', protectCode);
        window.addEventListener('pagereveal', protectCode);
    }
    const send = document.getElementById('send-code');
    if (!send) return;
    const confirm = document.getElementById('confirm-code');
    send.addEventListener('click', event => {
        if (!address.reportValidity() || (domain && !domain.reportValidity())) event.preventDefault();
    });
    // 注册和找回密码共用发送与确认表单，发送时不附带已填写的验证码和新密码。
    address.form.addEventListener('formdata', ({formData}) => {
        if (formData.get('mail_action') !== 'send') return;
        for (const key of ['code', 'password', 'confirm_password']) formData.delete(key);
    });
    address.form.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.isComposing && event.target.tagName === 'INPUT') {
            event.preventDefault();
            if ((event.target === address || event.target === domain) && !send.disabled) send.click();
            else confirm.click();
        }
    });
    if (send.dataset.sent === '1') {
        const until = Date.now() + Number(send.dataset.retryAfter ?? 60) * 1000;
        const tick = () => {
            const seconds = Math.ceil((until - Date.now()) / 1000);
            send.disabled = seconds > 0 && unchanged();
            send.textContent = send.disabled ? seconds + ' 秒后重发' : '重新发送';
            if (seconds <= 0) clearInterval(timer);
        };
        const timer = setInterval(tick, 1000);
        address.addEventListener('input', tick);
        domain?.addEventListener('input', tick);
        tick();
    }
})();
