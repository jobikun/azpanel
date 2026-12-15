(() => {
    const form = document.getElementById('auth-form');
    if (!form) return;

    const email = form.elements.email;
    const remember = document.getElementById('remember_email');
    const requestCode = document.getElementById('request_code');
    const submit = form.querySelector('[type=submit]');
    const feedback = document.getElementById('feedback');
    const captcha = form.querySelector('.captcha');
    const hCaptcha = form.querySelector('.h-captcha');
    const emailKey = 'azpanel_login_email';
    const login = form.getAttribute('action') === '/login';

    // Discard passwords stored by older releases. Let the browser manage credentials.
    try {
        localStorage.removeItem('azpanel_login_remember');
        if (remember) {
            const saved = localStorage.getItem(emailKey);
            if (saved && !email.value) {
                email.value = saved;
                remember.checked = true;
            }
            remember.addEventListener('change', () => {
                if (!remember.checked) localStorage.removeItem(emailKey);
            });
        }
    } catch {
        // Login still works if the browser blocks local storage.
        if (remember) remember.parentElement.remove();
    }

    form.querySelectorAll('.reveal').forEach(button => {
        button.addEventListener('click', () => {
            const input = document.getElementById(button.getAttribute('aria-controls'));
            const visible = input.type === 'password';
            input.type = visible ? 'text' : 'password';
            button.setAttribute('aria-pressed', String(visible));
            button.setAttribute('aria-label', visible ? '隐藏密码' : '显示密码');
        });
    });

    if (hCaptcha && hCaptcha.clientWidth < 304) hCaptcha.dataset.size = 'compact';
    captcha?.addEventListener('click', event => {
        if (event.target === captcha) captcha.querySelector('img').click();
    });

    function notify(message, success = false) {
        feedback.classList.toggle('success', success);
        feedback.textContent = message;
    }

    async function post(url, payload) {
        const response = await fetch(url, {
            method: 'POST',
            body: new URLSearchParams(payload),
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        if (!response.ok) throw new Error();
        const data = await response.json();
        const success = String(data.status) === '1';
        notify(data.content || data.title, success);
        return success;
    }

    requestCode?.addEventListener('click', async () => {
        if (!email.reportValidity()) return;
        requestCode.disabled = true;
        notify('');
        try {
            if (await post(form.action + '/code', { email: email.value })) {
                let seconds = 60;
                requestCode.textContent = seconds + ' 秒后重发';
                const timer = setInterval(() => {
                    if (--seconds > 0) {
                        requestCode.textContent = seconds + ' 秒后重发';
                    } else {
                        clearInterval(timer);
                        requestCode.disabled = false;
                        requestCode.textContent = '重新发送';
                    }
                }, 1000);
                return;
            }
        } catch {
            notify('验证码发送失败，请稍后重试。');
        }
        requestCode.disabled = false;
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (submit.disabled) return;
        const data = new FormData(form);
        if (data.get('passwd') !== data.get('repeat_passwd')) {
            form.elements.repeat_passwd.focus();
            return notify('两次输入的密码不一致，请重新输入。');
        }
        if (hCaptcha) {
            const token = data.get('h-captcha-response');
            if (!token) return notify('请先完成安全验证。');
            data.set('hcaptcha_result', token);
        }

        submit.disabled = true;
        notify('');
        try {
            if (await post(form.action, data)) {
                if (remember?.checked) {
                    try { localStorage.setItem(emailKey, email.value); } catch { /* optional */ }
                }
                setTimeout(() => location.assign(login ? '/user' : '/login'), 600);
                return;
            }
        } catch {
            notify('请求失败，请检查网络连接后再试。');
        }
        submit.disabled = false;
        if (captcha) {
            form.elements.code.value = '';
            captcha.querySelector('img').click();
        }
        if (hCaptcha) window.hcaptcha?.reset();
    });
})();
