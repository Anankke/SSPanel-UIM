// Needs window.showResult(success, message) from the theme.
(function () {
    'use strict';

    const byId = (id) => document.getElementById(id);
    const waiting = new Set();
    let watched;

    function showFailure(status) {
        const reasons = { 0: '网络连接失败，请稍后再试', 413: '内容太大，服务器没有收下' };

        window.showResult(false, reasons[status] ?? '发生错误：' + status);
    }

    // The server redirects to a page, such as the login page, when the session cannot make the request.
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
            default:
                console.error(error);

                return failed;
        }
    }

    function drawQrCode(id, text, size) {
        byId(id).replaceChildren();
        new QRCode(id, { text: text, width: size, height: size });
    }

    function reloadSoon() {
        setTimeout(() => window.location.reload(), 1000);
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

    // Values that were not touched may have been changed by a payment, a traffic report or a ban since the page was opened.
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

    window.authenticate = async function (url, again = false) {
        const options = await fetchJson(url);

        if (options === null) {
            return;
        }

        if (options.redir) {
            window.location.href = options.redir;
            return;
        }

        if (options.ret === 0) {
            window.showResult(false, options.msg);
            return;
        }

        let assertion;

        try {
            assertion = await SimpleWebAuthnBrowser.startAuthentication({ optionsJSON: options });
        } catch (error) {
            window.showResult(false, explainKeyError(error, '验证没有完成：已取消，或者这台设备上没有本站的密钥', '验证没有成功，请重试'));
            return;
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

    window.registerDevice = async function (url, expired) {
        const options = await fetchJson(url);

        if (options === null) {
            return;
        }

        let device;

        try {
            device = await SimpleWebAuthnBrowser.startRegistration({ optionsJSON: options });
        } catch (error) {
            window.showResult(false, explainKeyError(error, '没有添加：已取消，或者等待超时', '没有添加成功，请重试'));
            return;
        }

        device.name = expired ? expired.name : window.prompt('请输入设备名称:');

        const result = await postJson(url, device);

        if (result === null) {
            return;
        }

        if (result.expired && !expired) {
            window.registerDevice(url, device);
            return;
        }

        window.showResult(result.ret === 1, result.msg);

        if (result.ret === 1) {
            reloadSoon();
        }
    };

    async function drawTotp() {
        const result = await fetchJson('/user/totp');

        if (result === null) {
            return false;
        }

        if (result.ret !== 1) {
            window.showResult(false, result.msg);
            return false;
        }

        drawQrCode('qrcode', result.url, 256);
        window.setValue('totpSecret', result.token);
        window.setValue('totpCode', '');

        return true;
    }

    window.startTotp = async function (showDialog) {
        if (await drawTotp()) {
            showDialog();
        }
    };

    window.confirmTotp = async function (hideDialog) {
        const result = await fetchJson('/user/totp', { method: 'POST', body: encode({ code: byId('totpCode').value }) });

        if (result === null) {
            return;
        }

        if (result.expired) {
            if (await drawTotp()) {
                window.showResult(false, '刚才的二维码过期了，已经换成新的，请重新扫描');
            }

            return;
        }

        window.showResult(result.ret === 1, result.msg);

        if (result.ret === 1) {
            hideDialog();
            reloadSoon();
        }
    };

    // A code lasts ten minutes, and the page may have been open for longer when it is looked at again.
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
                // The code on the page may still do.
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

    // Asks only while the page is looked at, and less often the longer it takes.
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
                // The next one may get through.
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

    // Buttons in the articles of V2Board and Xboard call these two.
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
