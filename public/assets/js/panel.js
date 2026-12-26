// Needs window.showResult(success, message) from the theme.
(function () {
    'use strict';

    const byId = (id) => document.getElementById(id);

    function showFailure(status) {
        window.showResult(false, status === 0 ? '网络连接失败，请稍后再试' : '发生错误：' + status);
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
        const result = await fetchJson(url, { method: method, body: encode(data) });

        if (result === null) {
            return;
        }

        window.showResult(result.ret === 1, result.msg);

        if (result.ret === 1 && onSuccess) {
            onSuccess(result);
        }
    };

    window.authenticate = async function (url) {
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

        if (result.ret === 1 || !result.redir) {
            window.showResult(result.ret === 1, result.msg);
        }

        if (result.redir) {
            window.location.href = result.redir;
        }
    };

    window.registerDevice = async function (url) {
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

        device.name = window.prompt('请输入设备名称:');

        const result = await postJson(url, device);

        if (result === null) {
            return;
        }

        window.showResult(result.ret === 1, result.msg);

        if (result.ret === 1) {
            reloadSoon();
        }
    };

    window.startTotp = async function (showDialog) {
        const result = await fetchJson('/user/totp');

        if (result === null) {
            return;
        }

        if (result.ret !== 1) {
            window.showResult(false, result.msg);
            return;
        }

        drawQrCode('qrcode', result.url, 256);
        window.setValue('totpSecret', result.token);
        showDialog();
    };

    window.confirmTotp = function (hideDialog) {
        window.request('POST', '/user/totp', { code: byId('totpCode').value }, function () {
            hideDialog();
            reloadSoon();
        });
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
    };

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
})();
