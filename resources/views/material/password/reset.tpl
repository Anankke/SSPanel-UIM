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
                {if $notice !== ''}
                    <div class="auth-row margin-top padding-left padding-right text-red" role="alert">{$notice}</div>
                {/if}
                <div class="auth-row">
                    <div class="form-group-label auth-row row-login">
                        <label class="floating-label" for="email">注册邮箱</label>
                        <input class="form-control maxwidth-auth" id="email" type="email" inputmode="email"
                               autocomplete="username">
                    </div>
                </div>
                {if $public_setting['enable_reset_password_captcha']}
                    <div class="form-group-label labelgeetest auth-row">
                        {include file='captcha/div.tpl'}
                    </div>
                {/if}
                <div class="btn-auth auth-row row-login">
                    <button id="send" type="submit" class="btn-reg btn btn-block btn-brand"
                            hx-post="/password/reset" hx-swap="none" hx-disabled-elt="this" hx-vals='js:{
                                {if $public_setting['enable_reset_password_captcha']}
                                    {include file='captcha/ajax.tpl'}
                                {/if}
                                email: document.getElementById("email").value,
                             }'>
                        发送邮件
                    </button>
                </div>
                <div class="auth-help auth-row">
                    <div class="auth-help-table auth-row auth-reset">
                        <a href="/auth/login">已有账户？点击登录</a>
                    </div>
                </div>
                <div class="auth-bottom auth-row">
                    <div class="tgauth">
                        <p>我们将向你的注册邮箱发送一封邮件，邮件内容中包含一个可以重设密码的链接</p>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

{if $public_setting['enable_reset_password_captcha']}
    {include file='captcha/js.tpl'}
{/if}

{include file='footer.tpl'}
