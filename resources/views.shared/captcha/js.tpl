{if $public_setting['captcha_provider'] === 'turnstile'}
    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    <script>
        function refreshCaptcha() {
            if (window.turnstile) {
                turnstile.reset();
            }
        }
    </script>
{/if}
{if $public_setting['captcha_provider'] === 'geetest'}
    <script src="https://static.geetest.com/v4/gt4.js"></script>
    <script>
        let geetest_captcha = null;
        let geetest_result = '';
        initGeetest4({
            captchaId: {$captcha['geetest_id']|js nofilter},
            product: 'float',
            language: "zho",
            riskType: 'slide'
        }, function (geetest) {
            geetest_captcha = geetest;
            geetest.appendTo("#geetest");
            geetest.onSuccess(function () {
                geetest_result = geetest.getValidate();
            });
        });

        function refreshCaptcha() {
            if (geetest_captcha) {
                geetest_captcha.reset();
                geetest_result = '';
            }
        }
    </script>
{/if}
{if $public_setting['captcha_provider'] === 'hcaptcha'}
    <script src='https://js.hcaptcha.com/1/api.js' async defer></script>
    <script>
        function refreshCaptcha() {
            if (window.hcaptcha) {
                hcaptcha.reset();
            }
        }
    </script>
{/if}
{if $public_setting['captcha_provider'] === 'recaptcha_enterprise'}
    <script src='https://www.recaptcha.net/recaptcha/enterprise.js?onload=initReCAPTCHA&render=explicit' async defer></script>
    <script>
        var initReCAPTCHA = function () {
            grecaptcha.enterprise.render('recaptcha', {
                'sitekey': {$captcha['recaptcha_enterprise_key_id']|js nofilter},
            });
        };

        function refreshCaptcha() {
            if (window.grecaptcha && window.grecaptcha.enterprise) {
                grecaptcha.enterprise.reset();
            }
        }
    </script>
{/if}
<script>
    htmx.on("htmx:afterRequest", function (evt) {
        if (evt.detail.xhr.getResponseHeader('HX-Refresh') === 'true' ||
            evt.detail.xhr.getResponseHeader('HX-Redirect') !== null)
        {
            return;
        }

        let res = JSON.parse(evt.detail.xhr.response);
        if (res.ret === 0 && evt.detail.requestConfig.formData.has({$public_setting['captcha_provider']|js nofilter})) {
            refreshCaptcha();
        }
    });
</script>
