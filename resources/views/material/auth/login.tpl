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
                    <a href="/auth/register" class="boardtop-right">
                        <div>注 册</div>
                    </a>
                </div>
                {include file='auth/https_notice.tpl'}
                <div class="auth-row">
                    <div class="form-group-label auth-row row-login">
                        <label class="floating-label" for="email">邮箱</label>
                        <input class="form-control maxwidth-auth" id="email" type="email" inputmode="email"
                               autocomplete="username">
                    </div>
                </div>
                <div class="auth-row">
                    <div class="form-group-label auth-row row-login">
                        <label class="floating-label" for="password">密码</label>
                        <input class="form-control maxwidth-auth" id="password" type="password"
                               autocomplete="current-password">
                    </div>
                </div>
                {if $public_setting['enable_login_captcha']}
                    <div class="form-group-label labelgeetest auth-row">
                        {include file='captcha/div.tpl'}
                    </div>
                {/if}
                <div class="btn-auth auth-row">
                    <button id="login" type="submit" class="btn btn-block btn-brand"
                            hx-post="/auth/login" hx-swap="none" hx-disabled-elt="this" hx-vals='js:{
                                {if $public_setting['enable_login_captcha']}
                                    {include file='captcha/ajax.tpl'}
                                {/if}
                                email: document.getElementById("email").value,
                                password: document.getElementById("password").value,
                                remember_me: document.getElementById("remember_me").checked,
                             }'>
                        确认登录
                    </button>
                </div>
                <div class="auth-help auth-row">
                    <div class="auth-help-table auth-row">
                        <div class="checkbox checkbox-adv">
                            <label for="remember_me">
                                <input class="access-hide" id="remember_me" type="checkbox">记住我
                                <span class="checkbox-circle"></span>
                                <span class="checkbox-circle-check"></span>
                                <span class="checkbox-circle-icon icon">done</span>
                            </label>
                        </div>
                        <a href="/password/reset">忘记密码？</a>
                    </div>
                </div>
                <div class="auth-bottom auth-row">
                    <div class="tgauth">
                        <span>通行密钥</span>
                        <button class="btn" type="button" id="webauthnLogin" aria-label="使用通行密钥登录"
                                onclick="authenticate('/auth/webauthn')">
                            <i class="icon icon-lg">fingerprint</i>
                        </button>
                        <span>快捷登录</span>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

{if $public_setting['enable_login_captcha']}
    {include file='captcha/js.tpl'}
{/if}

{include file='footer.tpl'}

<script src="/assets/js/simplewebauthn.min.js"></script>
