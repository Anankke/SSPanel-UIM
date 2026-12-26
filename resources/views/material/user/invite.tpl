{include file='user/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">邀请</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="row">
                <div class="col-xx-12 col-sm-6">
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <p class="card-heading">邀请规则</p>
                                <p>邀请注册的用户在账单确认后，你可获得其账单金额的 <code>{$invite_reward_rate}%</code> 作为返利。</p>
                                <p>部分商品的返利比例可能不遵循上面的比例。</p>
                                <p>已获得返利：<code>{$paybacks_sum}</code> 元</p>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xx-12 col-sm-6">
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <div class="cardbtn-edit">
                                    <div class="card-heading">邀请链接</div>
                                    {if $invite_refusal === ''}
                                        <div class="account-flex">
                                            <span>重置链接</span>
                                            <button class="btn btn-flat" type="button" aria-label="重置链接"
                                                    hx-post="/user/invite/reset" hx-swap="none"
                                                    hx-disabled-elt="this"><i class="icon icon-lg">autorenew</i></button>
                                        </div>
                                    {/if}
                                </div>
                                {if $invite_refusal === ''}
                                    <div class="invite-link margin-top-sm">
                                        <input class="form-control cust-link" id="invite-url" type="text"
                                               aria-label="邀请链接" value="{$invite_url}" readonly>
                                        <button class="copy btn btn-subscription" type="button"
                                                data-clipboard-text="{$invite_url}">点击复制</button>
                                    </div>
                                {else}
                                    <p class="margin-top-sm">{$invite_refusal}</p>
                                {/if}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            {if $withdraw_min > 0 || $user->commission > 0 || $withdrawals->isNotEmpty()}
                <div class="row">
                    <div class="col-xx-12 col-sm-6">
                        <div class="card margin-bottom-no">
                            <div class="card-main">
                                <div class="card-inner">
                                    <p class="card-heading">佣金</p>
                                    <p>现有佣金 <code>{$user->commission}</code> 元{if $withdraw_min > 0}，新的返利记在这里{/if}。转入余额以后可以买套餐，但不能再提现。</p>
                                    <div class="form-group form-group-label">
                                        <label class="floating-label" for="transfer-amount">转入余额的金额（元）</label>
                                        <input class="form-control maxwidth-edit" id="transfer-amount" type="number"
                                               min="0.01" step="0.01">
                                    </div>
                                    <button class="btn btn-flat btn-brand" type="button"
                                            hx-post="/user/invite/transfer" hx-swap="none" hx-disabled-elt="this"
                                            hx-vals='js:{ amount: document.getElementById("transfer-amount").value }'><span class="icon">check</span>&nbsp;转入余额</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    {if $withdraw_min > 0}
                        <div class="col-xx-12 col-sm-6">
                            <div class="card margin-bottom-no">
                                <div class="card-main">
                                    <div class="card-inner">
                                        <p class="card-heading">提现</p>
                                        {if $withdrawals->firstWhere('status', 'pending') !== null}
                                            <p>你有一笔提现正在处理，处理完才能再申请。</p>
                                        {else}
                                            <p>满 <code>{$withdraw_min}</code> 元可以申请，由管理员手工打款。</p>
                                            <div class="form-group form-group-label">
                                                <label class="floating-label" for="withdraw-amount">提现金额（元）</label>
                                                <input class="form-control maxwidth-edit" id="withdraw-amount" type="number"
                                                       min="{$withdraw_min}" step="0.01">
                                            </div>
                                            <div class="form-group form-group-label">
                                                <label class="floating-label" for="withdraw-method">提现方式</label>
                                                <select class="form-control maxwidth-edit" id="withdraw-method">
                                                    {foreach $withdraw_methods as $method}
                                                        <option value="{$method}">{$method}</option>
                                                    {/foreach}
                                                </select>
                                            </div>
                                            <div class="form-group form-group-label">
                                                <label class="floating-label" for="withdraw-account">收款账号</label>
                                                <input class="form-control maxwidth-edit" id="withdraw-account" type="text"
                                                       maxlength="255">
                                            </div>
                                            <button class="btn btn-flat btn-brand" type="button"
                                                    hx-post="/user/invite/withdraw" hx-swap="none" hx-disabled-elt="this"
                                                    hx-vals='js:{
                                                        amount: document.getElementById("withdraw-amount").value,
                                                        method: document.getElementById("withdraw-method").value,
                                                        account: document.getElementById("withdraw-account").value
                                                    }'><span class="icon">check</span>&nbsp;申请提现</button>
                                        {/if}
                                    </div>
                                </div>
                            </div>
                        </div>
                    {/if}
                </div>
            {/if}
            {if $withdrawals->isNotEmpty()}
                <div class="card">
                    <div class="card-main">
                        <div class="card-inner">
                            <p class="card-heading">提现记录</p>
                            <div class="table-responsive table-user">
                                <table class="table table-hover">
                                    <tr>
                                        <th>申请时间</th>
                                        <th>金额</th>
                                        <th>提现方式</th>
                                        <th>收款账号</th>
                                        <th>状态</th>
                                        <th>退回的原因</th>
                                    </tr>
                                    {foreach $withdrawals as $withdrawal}
                                        <tr>
                                            <td>{$withdrawal->create_time}</td>
                                            <td>{$withdrawal->amount} 元</td>
                                            <td>{$withdrawal->method}</td>
                                            <td>{$withdrawal->account}</td>
                                            <td>{$withdrawal->status()}</td>
                                            <td>{$withdrawal->note}</td>
                                        </tr>
                                    {/foreach}
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            {/if}
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">返利记录</p>
                        <div class="table-responsive table-user payback-list">
                            <table class="table table-hover">
                                <tr>
                                    <th>记录 ID</th>
                                    <th>邀请用户 ID</th>
                                    <th>邀请用户昵称</th>
                                    <th>返利金额</th>
                                    <th>返利时间</th>
                                </tr>
                                {foreach $paybacks as $payback}
                                    <tr>
                                        <td>{$payback->id}</td>
                                        <td>{$payback->userid}</td>
                                        <td>{$payback->user_name}</td>
                                        <td>{$payback->ref_get} 元</td>
                                        <td>{$payback->datetime}</td>
                                    </tr>
                                {foreachelse}
                                    <tr>
                                        <td colspan="5">暂无返利记录</td>
                                    </tr>
                                {/foreach}
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='user/footer.tpl'}

{if $invite_refusal === ''}{literal}
    <script>
        htmx.on('htmx:afterRequest', () => {
            document.querySelector('.copy').dataset.clipboardText = document.getElementById('invite-url').value;
        });
    </script>
{/literal}{/if}
