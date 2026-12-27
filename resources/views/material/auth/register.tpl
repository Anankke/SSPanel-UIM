{include file='header.tpl'}

<div class="authpage auth-reg">
    <div class="container">
        <section class="content-inner">
            <div class="auth-main auth-row">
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
                {include file='auth/https_notice.tpl'}
                {if $public_setting['reg_mode'] !== 'close'}
                    {if $is_dead_link}
                        <div class="auth-row">
                            <p>邀请链接已经失效，可以直接注册</p>
                        </div>
                    {/if}
                    <div class="rowtocol">
                        <div class="auth-row">
                            <div class="form-group-label auth-row">
                                <label class="floating-label" for="name">昵称</label>
                                <input class="form-control maxwidth-auth" id="name" type="text" autocomplete="nickname">
                            </div>
                        </div>
                    </div>
                    <div class="rowtocol">
                        <div class="auth-row">
                            <div class="form-group-label auth-row">
                                <label class="floating-label" for="email">邮箱(唯一凭证请认真对待)</label>
                                <input class="form-control maxwidth-auth" id="email" type="email" inputmode="email" autocomplete="username">
                            </div>
                        </div>
                    </div>
                    <div class="rowtocol">
                        <div class="auth-row">
                            <div class="form-group-label auth-row">
                                <label class="floating-label" for="password">密码</label>
                                <input class="form-control maxwidth-auth" id="password" type="password" autocomplete="new-password">
                            </div>
                        </div>
                    </div>
                    <div class="rowtocol">
                        <div class="auth-row">
                            <div class="form-group-label auth-row">
                                <label class="floating-label" for="confirm_password">重复密码</label>
                                <input class="form-control maxwidth-auth" id="confirm_password" type="password" autocomplete="new-password">
                            </div>
                        </div>
                    </div>
                    {if $public_setting['reg_email_verify']}
                        <div class="rowtocol">
                            <div class="rowtocol">
                                <div class="form-group form-group-label">
                                    <label class="floating-label" for="emailcode">邮箱验证码</label>
                                    <input class="form-control maxwidth-auth" id="emailcode" type="text"
                                           autocomplete="one-time-code">
                                </div>
                            </div>
                            <div class="rowtocol">
                                <div class="form-group form-group-label">
                                    <button id="send-verify-email" type="button"
                                            class="btn-reg btn btn-block btn-brand-accent"
                                            hx-post="/auth/send" hx-swap="none" hx-disabled-elt="this"
                                            hx-vals='js:{ email: document.getElementById("email").value }'>
                                        获取验证码
                                    </button>
                                </div>
                            </div>
                        </div>
                    {/if}
                    <div class="rowtocol">
                        <div class="auth-row">
                            <div class="form-group-label auth-row">
                                <label class="floating-label" for="invite_code">邀请码{if $public_setting['reg_mode'] === 'open'}(可选){/if}</label>
                                <input class="form-control maxwidth-auth" id="invite_code" type="text"
                                       value="{$invite_code}">
                            </div>
                        </div>
                    </div>
                    {if $captcha !== []}
                        <div class="rowtocol">
                            <div class="form-group form-group-label labelgeetest">
                                {include file='captcha/div.tpl'}
                            </div>
                        </div>
                    {/if}
                    <div class="auth-help auth-row">
                        <div class="checkbox checkbox-adv">
                            <label for="tos">
                                <input class="access-hide" id="tos" type="checkbox">
                                我已阅读并同意<a href="/tos" target="_blank">服务条款</a>
                                <span class="checkbox-circle"></span>
                                <span class="checkbox-circle-check"></span>
                                <span class="checkbox-circle-icon icon">done</span>
                            </label>
                        </div>
                    </div>
                    <div class="rowtocol">
                        <div class="btn-auth auth-row">
                            <button type="submit" class="btn-reg btn btn-block btn-brand"
                                    hx-post="/auth/register" hx-swap="none" hx-disabled-elt="this" hx-vals='js:{
                                        {if $public_setting['reg_email_verify']}
                                            emailcode: document.getElementById("emailcode").value,
                                        {/if}
                                        {if $captcha !== []}
                                            {include file='captcha/ajax.tpl'}
                                        {/if}
                                        name: document.getElementById("name").value,
                                        email: document.getElementById("email").value,
                                        password: document.getElementById("password").value,
                                        confirm_password: document.getElementById("confirm_password").value,
                                        invite_code: document.getElementById("invite_code").value,
                                        tos: document.getElementById("tos").checked,
                                     }'>
                                确认注册
                            </button>
                        </div>
                    </div>
                {else}
                    <div class="form-group">
                        <p>还没有开放注册，过两天再来看看吧</p>
                    </div>
                {/if}
                <div class="auth-bottom auth-row auth-reg">
                    <div class="tgauth">
                        <p>请保证所录入信息的真实性，如有不实信息会导致账号被删除。</p>
                    </div>
                </div>
            </div>
        </section>
    </div>
</div>

{if $captcha !== []}
    {include file='captcha/js.tpl'}
{/if}

{include file='footer.tpl'}
