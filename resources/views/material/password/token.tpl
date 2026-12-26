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
                <div class="auth-row">
                    <div class="form-group-label auth-row row-login">
                        <label class="floating-label" for="password">新密码</label>
                        <input class="form-control maxwidth-auth" id="password" type="password"
                               autocomplete="new-password">
                    </div>
                </div>
                <div class="auth-row">
                    <div class="form-group-label auth-row row-login">
                        <label class="floating-label" for="confirm_password">再次输入新密码</label>
                        <input class="form-control maxwidth-auth" id="confirm_password" type="password"
                               autocomplete="new-password">
                    </div>
                </div>
                <div class="btn-auth auth-row row-login">
                    <button type="submit" class="btn-reg btn btn-block btn-brand"
                            hx-post="/password/token" hx-swap="none" hx-disabled-elt="this" hx-vals='js:{
                                token: location.pathname.split("/").pop(),
                                password: document.getElementById("password").value,
                                confirm_password: document.getElementById("confirm_password").value,
                             }'>
                        重置密码
                    </button>
                </div>
                <div class="auth-help auth-row margin-bottom">
                    <div class="auth-help-table auth-row auth-reset">
                        <a href="/auth/login">已有账户？点击登录</a>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

{include file='footer.tpl'}
