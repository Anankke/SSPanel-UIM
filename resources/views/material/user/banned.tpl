{include file='user/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">账户已被封禁</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p>你的账户功能已被停用，并且禁止访问用户中心。</p>
                        <p>
                            封禁原因：{if $user->account_standing === 'banned_detect'}你的账户因为触发审计规则而被系统自动封禁{else}{$banned_reason}{/if}
                        </p>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='user/footer.tpl'}
