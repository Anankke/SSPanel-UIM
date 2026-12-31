{include file='header.tpl'}

<script src="/assets/js/simplewebauthn.min.js"></script>

<body class="border-top-wide border-primary d-flex flex-column">
<div class="page page-center">
    <div class="container-tight my-auto">
        <div class="card card-md">
            <div class="card-body">
                <h2 class="card-title text-center mb-4">二步验证</h2>
                <p>您的账户已启用二步验证，为了您的账户安全，请您完成附加身份验证。</p>
                {if $method['totp']}
                    <form action="javascript:void(0);" class="my-4">
                        <input id="code" type="text" class="form-control form-control-lg text-center mb-3" inputmode="numeric"
                               autocomplete="one-time-code" placeholder="验证码" aria-label="验证码" autofocus>
                        <button type="submit" class="btn btn-primary w-100"
                                hx-post="/auth/totp" hx-swap="none"
                                hx-vals='js:{ code: document.getElementById("code").value }'>
                            提交
                        </button>
                    </form>
                {/if}
                <div class="form-footer">
                    {if $method['elsewhere']}
                        <p>{$none_here}</p>
                    {elseif $method['fido']}
                        <button class="btn btn-primary w-100" id="webauthnLogin" onclick="authenticate('/auth/fido')">
                            使用通行密钥或安全密钥
                        </button>
                    {/if}
                </div>
            </div>
        </div>
    </div>
</div>

{include file='footer.tpl'}
