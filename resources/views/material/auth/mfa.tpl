{include file='header.tpl'}

<div class="authpage">
    <div class="container">
        <form action="javascript:void(0);">
            <div class="auth-main auth-row auth-col-one">
                <div class="auth-top auth-row">
                    <a class="boardtop-left" href="/">
                        <div>首 页</div>
                    </a>
                    <div class="auth-logo">
                        {include file='logo.tpl'}
                    </div>
                    <a href="/auth/login" class="boardtop-right">
                        <div>登 录</div>
                    </a>
                </div>
                {if $method['totp']}
                    <div class="auth-row">
                        <div class="form-group-label auth-row row-login">
                            <label class="floating-label" for="code">二步验证码</label>
                            <input class="form-control maxwidth-auth" id="code" type="text" inputmode="numeric"
                                   autocomplete="one-time-code">
                        </div>
                    </div>
                    <div class="btn-auth auth-row row-login">
                        <button type="submit" class="btn-reg btn btn-block btn-brand"
                                hx-post="/auth/totp" hx-swap="none" hx-disabled-elt="this"
                                hx-vals='js:{ code: document.getElementById("code").value }'>
                            提交
                        </button>
                    </div>
                {/if}
                {if $method['elsewhere']}
                    <div class="btn-auth auth-row row-login">
                        <p>{$none_here}</p>
                    </div>
                {elseif $method['fido']}
                    <div class="btn-auth auth-row row-login">
                        <button id="webauthnLogin" type="button" class="btn-reg btn btn-block btn-brand"
                                onclick="authenticate('/auth/fido')">
                            使用通行密钥或安全密钥
                        </button>
                    </div>
                {/if}
                <div class="auth-bottom auth-row">
                    <div class="tgauth">
                        <p>您的账户已启用二步验证，请完成附加身份验证。</p>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

{include file='footer.tpl'}

{if $method['fido']}
    <script src="/assets/js/simplewebauthn.min.js"></script>
{/if}
