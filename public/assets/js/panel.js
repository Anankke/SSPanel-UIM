// Needs window.showResult(success, message) from the theme.
(function () {
    'use strict';

    const byId = (id) => document.getElementById(id);
    const waiting = new Set();
    let watched;
    let asking = 0;

    function showFailure(status) {
        const reasons = { 0: '网络连接失败，请稍后再试', 413: '内容太大，服务器没有收下' };

        window.showResult(false, reasons[status] ?? '发生错误：' + status);
    }

    function followRedirect(requestUrl, responseUrl) {
        const redirected = responseUrl !== '' &&
            new URL(responseUrl).pathname !== new URL(requestUrl, window.location.href).pathname;

        if (redirected) {
            window.location.href = responseUrl;
        }

        return redirected;
    }

    async function fetchJson(url, options) {
        let status = 0;

        try {
            const response = await fetch(url, options);

            if (followRedirect(url, response.url)) {
                return null;
            }

            status = response.status;

            return await response.json();
        } catch (error) {
            showFailure(status);

            return null;
        }
    }

    function postJson(url, data) {
        return fetchJson(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
            },
            body: JSON.stringify(data),
        });
    }

    function encode(data) {
        const params = new URLSearchParams();

        for (const [key, value] of Object.entries(data)) {
            if (Array.isArray(value)) {
                value.forEach((item) => params.append(key + '[]', item));
            } else {
                params.append(key, value ?? '');
            }
        }

        return params;
    }

    function explainKeyError(error, unfinished, failed) {
        if (!window.isSecureContext) {
            return '通行密钥只能在 https:// 开头的地址上用';
        }

        if (!SimpleWebAuthnBrowser.browserSupportsWebAuthn()) {
            return '这个浏览器不支持通行密钥';
        }

        switch (error.name) {
            // A cancel, a timeout and a device without a key all look the same here.
            case 'NotAllowedError':
            case 'AbortError':
                return unfinished;
            case 'InvalidStateError':
                return '这个设备已经添加过了';
            case 'SecurityError':
                return '这个网址用不了通行密钥，请换回本站的主网址';
            default:
                console.error(error);

                return failed;
        }
    }

    function drawQrCode(id, text, size) {
        byId(id).replaceChildren();
        new QRCode(id, { text: text, width: size, height: size });
    }

    function showDevicesSoon() {
        setTimeout(() => window.location.replace('/user/edit?tab=login_security'), 1000);
    }

    window.setValue = function (id, value) {
        const element = byId(id);

        if (element === null) {
            return;
        }

        if (element.matches('input, textarea, select')) {
            element.value = value;
            element.dispatchEvent(new Event('change', { bubbles: true }));
        } else {
            element.textContent = value;
        }

        for (const button of document.querySelectorAll('[data-copies="' + id + '"]')) {
            button.dataset.clipboardText = value;
        }
    };

    // Untouched fields may have been changed by a payment, a traffic report or a ban since the page was opened.
    window.changedFields = function (names) {
        const data = {};

        for (const name of names) {
            const field = byId(name);

            if (field.type === 'checkbox') {
                if (field.checked !== field.defaultChecked) {
                    data[name] = field.checked;
                }
            } else if (field.tagName === 'SELECT') {
                const opened = [...field.options].findIndex((option) => option.defaultSelected);

                if (field.selectedIndex !== Math.max(opened, 0)) {
                    data[name] = field.value;
                }
            } else if (field.value !== field.defaultValue) {
                data[name] = field.value;
            }
        }

        return data;
    };

    window.request = async function (method, url, data, onSuccess) {
        const body = encode(data);
        const name = [method, url, body].join(' ');

        if (waiting.has(name)) {
            return;
        }

        waiting.add(name);
        const result = await fetchJson(url, { method: method, body: body });
        waiting.delete(name);

        if (result === null) {
            return;
        }

        window.showResult(result.ret === 1, result.msg);

        if (result.ret === 1 && onSuccess) {
            onSuccess(result);
        }
    };

    async function askForKey(url) {
        const options = await fetchJson(url);

        if (options === null) {
            return null;
        }

        if (options.redir) {
            window.location.href = options.redir;
            return null;
        }

        if (options.ret === 0) {
            window.showResult(false, options.msg);
            return null;
        }

        try {
            return await SimpleWebAuthnBrowser.startAuthentication({ optionsJSON: options });
        } catch (error) {
            window.showResult(false, explainKeyError(error, '验证没有完成：已取消，或者这台设备上没有本站的密钥', '验证没有成功，请重试'));
            return null;
        }
    }

    window.authenticate = async function (url, again = false) {
        const assertion = await askForKey(url);

        if (assertion === null) {
            return;
        }

        const remember = byId('remember_me');

        if (remember !== null) {
            assertion.remember_me = String(remember.checked);
        }

        const result = await postJson(url, assertion);

        if (result === null) {
            return;
        }

        if (result.expired && !again) {
            window.authenticate(url, true);
            return;
        }

        if (result.ret === 1 || !result.redir) {
            window.showResult(result.ret === 1, result.msg);
        }

        if (result.redir) {
            window.location.href = result.redir;
        }
    };

    // perform() gets what proves it is the user and whether the dialog is still open, and tells whether it is done with the dialog.
    async function askIdentity(title, perform) {
        const form = byId('identity-form');

        if (form === null) {
            const refusal = await fetchJson('/user/totp');

            if (refusal !== null) {
                window.showResult(false, refusal.msg);
            }

            return;
        }

        const turn = ++asking;
        const isOpen = () => turn === asking && form.offsetParent !== null;

        async function prove(proof) {
            byId('identity-submit').disabled = true;

            if (await perform(proof, isOpen) && isOpen()) {
                window.identityDialog.hide();
            }

            byId('identity-submit').disabled = false;
        }

        const input = byId('identity_password') ?? byId('identity_code');

        byId('identity-title').textContent = title;
        form.hidden = false;
        byId('identity-submit').hidden = input === null;
        byId('identity-submit').disabled = false;
        byId('identity-next').hidden = true;
        form.onsubmit = function (event) {
            event.preventDefault();
            prove({ [input.id]: input.value });
        };

        if (input !== null) {
            input.value = '';
        }

        const key = byId('identity-key');

        if (key !== null) {
            key.onclick = async function () {
                const assertion = await askForKey('/user/identity');

                if (assertion !== null && isOpen()) {
                    prove({ identity_key: JSON.stringify(assertion) });
                }
            };
        }

        window.identityDialog.show();
    }

    async function send(method, url, data) {
        const result = await fetchJson(url, { method: method, body: encode(data) });

        if (result !== null && result.ret === 0) {
            window.showResult(false, result.msg);
        }

        return result === null || result.ret === 0 ? null : result;
    }

    async function createKey(url, options) {
        let device;

        try {
            device = await SimpleWebAuthnBrowser.startRegistration({ optionsJSON: options });
        } catch (error) {
            window.showResult(false, explainKeyError(error, '没有添加：已取消，或者等待超时', '没有添加成功，请重试'));
            return;
        }

        device.name = window.prompt('请输入设备名称:');

        const result = await postJson(url, device);

        if (result === null) {
            return;
        }

        window.showResult(result.ret === 1, result.msg);

        if (result.ret === 1) {
            showDevicesSoon();
        }
    }

    window.registerDevice = function (url) {
        askIdentity(url === '/user/fido' ? '添加安全密钥' : '添加通行密钥', async function (proof, isOpen) {
            const options = await send('POST', url + '/start', proof);

            if (options === null || !isOpen()) {
                return false;
            }

            if (!proof.identity_key) {
                createKey(url, options);
                return true;
            }

            // Safari opens one passkey dialog per click.
            byId('identity-form').hidden = true;
            byId('identity-submit').hidden = true;
            byId('identity-next').hidden = false;
            byId('identity-next').onclick = function () {
                window.identityDialog.hide();
                createKey(url, options);
            };

            return false;
        });
    };

    window.deleteDevice = function (url, title) {
        askIdentity(title, async function (proof) {
            const result = await send('DELETE', url, proof);

            if (result === null) {
                return false;
            }

            window.showResult(true, result.msg);
            showDevicesSoon();

            return true;
        });
    };

    window.changeEmail = function () {
        askIdentity('修改邮箱', async function (proof) {
            const result = await send('POST', '/user/edit/email', {
                ...proof,
                newemail: byId('new-email').value,
                emailcode: byId('email-code')?.value,
            });

            if (result === null) {
                return false;
            }

            window.setValue('email', result.data.email);
            window.showResult(true, result.msg);

            return true;
        });
    };

    window.startTotp = function (showDialog) {
        askIdentity('启用 TOTP', async function (proof, isOpen) {
            const result = await send('POST', '/user/totp/start', proof);

            if (result === null || !isOpen()) {
                return false;
            }

            drawQrCode('qrcode', result.url, 256);
            window.setValue('totpSecret', result.token);
            window.setValue('totpCode', '');
            showDialog();

            return true;
        });
    };

    window.confirmTotp = async function (hideDialog) {
        const result = await fetchJson('/user/totp', { method: 'POST', body: encode({ code: byId('totpCode').value }) });

        if (result === null) {
            return;
        }

        window.showResult(result.ret === 1, result.msg);

        if (result.ret === 1 || result.expired) {
            hideDialog();
        }

        if (result.ret === 1) {
            showDevicesSoon();
        }
    };

    // A code lasts ten minutes.
    window.renewTelegramCode = function () {
        const url = '/user/edit/telegram_code';
        let asked = Date.now();

        async function renew() {
            if (document.hidden || Date.now() - asked < 1000) {
                return;
            }

            asked = Date.now();

            try {
                const response = await fetch(url, { headers: { 'X-Unattended': '1' } });

                if (followRedirect(url, response.url)) {
                    return;
                }

                const { code } = await response.json();

                if (code === null) {
                    window.location.reload();
                    return;
                }

                byId('telegram-link').search = '?start=' + code;
                byId('telegram-code').textContent = '/start ' + code;
            } catch (error) {
            }
        }

        document.addEventListener('visibilitychange', renew);
        window.addEventListener('focus', renew);
        setInterval(renew, 300000);
    };

    window.payByQrCode = async function (button, gateway, invoiceId, encodeText = String) {
        button.disabled = true;

        const result = await fetchJson('/user/payment/purchase/' + gateway, {
            method: 'POST',
            body: encode({ invoice_id: invoiceId }),
        });

        if (result === null || result.ret !== 1) {
            button.disabled = false;

            if (result !== null) {
                window.showResult(false, result.msg);
            }

            return;
        }

        button.remove();
        byId(gateway + '-scan').hidden = false;
        drawQrCode(gateway + '-qrcode', encodeText(result.qrcode), 200);
        window.watchInvoice(invoiceId);
    };

    window.watchInvoice = function (id) {
        const url = '/user/invoice/' + id + '/status';
        let wait;
        let timer;

        async function ask() {
            try {
                const response = await fetch(url, { headers: { 'X-Unattended': '1' } });

                if (followRedirect(url, response.url)) {
                    return;
                }

                if (!(await response.json()).waiting) {
                    window.location.reload();
                    return;
                }
            } catch (error) {
            }

            askLater();
        }

        function askLater() {
            clearTimeout(timer);

            if (!document.hidden) {
                timer = setTimeout(ask, wait);
                wait = Math.min(wait * 1.1, 30000);
            }
        }

        function look() {
            clearTimeout(timer);

            if (!document.hidden) {
                wait = 3000;
                ask();
            }
        }

        if (watched !== id) {
            watched = id;
            document.addEventListener('visibilitychange', look);
            look();
        }
    };

    // Browsers drop the cookies of the session here, as they are Secure.
    if (!window.isSecureContext) {
        byId('https-notice')?.removeAttribute('hidden');
    }

    htmx.on('htmx:afterRequest', function (event) {
        const xhr = event.detail.xhr;

        if (['HX-Refresh', 'HX-Redirect', 'HX-Trigger'].some((name) => xhr.getResponseHeader(name)) ||
            followRedirect(event.detail.pathInfo.requestPath, xhr.responseURL)) {
            return;
        }

        let result;

        try {
            result = JSON.parse(xhr.response);
        } catch (error) {
            showFailure(xhr.status);
            return;
        }

        for (const [id, value] of Object.entries(result.data ?? {})) {
            window.setValue(id, value);

            if (id === 'last-checkin-time') {
                byId('check-in').textContent = '已签到';
                byId('check-in').disabled = true;
            }
        }

        if (event.detail.elt.id === 'send-verify-email' && result.ret === 1) {
            event.detail.elt.disabled = true;
        }

        window.showResult(result.ret === 1, result.msg);
    });

    // After a redirect htmx leaves the button disabled, and Back shows the page as it was.
    window.addEventListener('pageshow', function (event) {
        if (event.persisted && document.querySelector('[data-disabled-by-htmx]')) {
            window.location.reload();
        }
    });

    // Buttons in articles of V2Board and Xboard call these two.
    window.copy = async function (text) {
        try {
            await navigator.clipboard.writeText(text);
            window.showResult(true, '已复制');
        } catch (error) {
            window.prompt('复制失败，请手动复制以下内容：', text);
        }
    };

    window.jump = function (id) {
        window.location.href = '/user/docs/' + id + '/view';
    };
})();
