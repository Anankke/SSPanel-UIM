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
                                {include file='user/invite_rules.tpl'}
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xx-12 col-sm-6">
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <p class="card-heading">邀请链接</p>
                                {foreach $invite_codes as $code}
                                    <details class="invite-note">
                                        <summary{if $code->note === ''} class="text-black-hint"{/if}>{$code->note|default:'加备注'} <i class="icon">edit</i>
                                            <small class="text-black-hint">{$code->code}</small></summary>
                                        <form class="invite-row" hx-post="/user/invite/code/{$code->id}"
                                              hx-swap="none" hx-disabled-elt="find button">
                                            <input class="form-control" name="note" type="text" value="{$code->note}"
                                                   maxlength="{$longest_note}" aria-label="备注" placeholder="备注">
                                            <button class="btn btn-flat btn-brand" type="submit">保存</button>
                                        </form>
                                    </details>
                                    <div class="invite-row">
                                        <input class="form-control cust-link" type="text" aria-label="邀请链接"
                                               value="{$invite_link_start}{$code->code}" readonly>
                                        <button class="copy btn btn-subscription" type="button"
                                                data-clipboard-text="{$invite_link_start}{$code->code}">复制</button>
                                        <button class="btn btn-flat" type="button" title="删除" aria-label="删除"
                                                hx-delete="/user/invite/code/{$code->id}" hx-swap="none" hx-disabled-elt="this"
                                                hx-confirm="这条链接马上失效，已经用它注册的人不受影响。{if $code@total === 1}删掉后会自动换一条新的。{/if}确定要删除吗？"><i class="icon icon-lg">delete</i></button>
                                    </div>
                                {foreachelse}
                                    <p>{$invite_refusal}</p>
                                {/foreach}
                                {if $invite_refusal === '' && $invite_limit > 1}
                                    {if count($invite_codes) < $invite_limit}
                                        <form class="invite-row" hx-post="/user/invite/code"
                                              hx-swap="none" hx-disabled-elt="find button">
                                            <input class="form-control" name="note" type="text" maxlength="{$longest_note}"
                                                   aria-label="新链接的备注" placeholder="发在哪里（可不填）">
                                            <button class="btn btn-flat btn-brand" type="submit">新建链接</button>
                                        </form>
                                    {/if}
                                    <p class="text-black-hint">已建 {count($invite_codes)} 条，最多 {$invite_limit} 条{if count($invite_codes) >= $invite_limit}，删掉不用的才能再建{/if}</p>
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
