{include file='user/header.tpl'}

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title">邀请注册</span>
                    </h2>
                    <div class="page-pretitle my-3">
                        <span class="home-subtitle">查看邀请注册链接和邀请返利记录</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            <div class="row row-deck row-cards">
                <div class="col-12">
                    <div class="row row-deck row-cards">
                        <div class="col-sm-12 col-lg-6">
                            <div class="card">
                                <div class="card-body">
                                    <h3 class="card-title">邀请规则</h3>
                                    <ul>
                                        <li>邀请注册的用户在账单确认后，你可获得其账单金额的 <code>{$invite_reward_rate}%</code>
                                            作为返利
                                        </li>
                                        <li>部分商品的返利比例可能不遵循上面的比例</li>
                                    </ul>
                                    <p>你目前通过邀请好友获得的总返利为 <code>{$paybacks_sum}</code> 元</p>
                                </div>
                            </div>
                        </div>
                        <div class="col-sm-12 col-lg-6">
                            <div class="card">
                                <div class="card-body">
                                    <h3 class="card-title">邀请链接</h3>
                                    {if $invite_refusal === ''}
                                        <input class="form-control" id="invite-url" value="{$invite_url}" disabled>
                                    {else}
                                        {$invite_refusal}
                                    {/if}
                                </div>
                                {if $invite_refusal === ''}
                                    <div class="card-footer">
                                        <div class="d-flex">
                                            <button class="btn text-red btn-link"
                                                    hx-post="/user/invite/reset" hx-swap="none">
                                                重置
                                            </button>
                                            <button data-clipboard-text="{$invite_url}"
                                               class="copy btn btn-primary ms-auto">复制</button>
                                        </div>
                                    </div>
                                {/if}
                            </div>
                        </div>
                    </div>
                </div>
                {if $withdraw_min > 0 || $user->commission > 0 || $withdrawals->isNotEmpty()}
                    <div class="col-12">
                        <div class="row row-deck row-cards">
                            <div class="col-sm-12 col-lg-6">
                                <div class="card">
                                    <div class="card-body">
                                        <h3 class="card-title">佣金</h3>
                                        <p>现有佣金 <code>{$user->commission}</code> 元{if $withdraw_min > 0}，新的返利记在这里{/if}。转入余额以后可以买套餐，但不能再提现。</p>
                                        <input id="transfer-amount" type="number" min="0.01" step="0.01" class="form-control"
                                               aria-label="转入余额的金额" placeholder="转入余额的金额（元）">
                                    </div>
                                    <div class="card-footer">
                                        <div class="d-flex">
                                            <button class="btn btn-primary ms-auto"
                                                    hx-post="/user/invite/transfer" hx-swap="none" hx-disabled-elt="this"
                                                    hx-vals='js:{ amount: document.getElementById("transfer-amount").value }'>
                                                转入余额
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            {if $withdraw_min > 0}
                                <div class="col-sm-12 col-lg-6">
                                    <div class="card">
                                        {if $withdrawals->firstWhere('status', 'pending') !== null}
                                            <div class="card-body">
                                                <h3 class="card-title">提现</h3>
                                                <p>你有一笔提现正在处理，处理完才能再申请。</p>
                                            </div>
                                        {else}
                                            <div class="card-body">
                                                <h3 class="card-title">提现</h3>
                                                <p>满 <code>{$withdraw_min}</code> 元可以申请，由管理员手工打款。</p>
                                                <input id="withdraw-amount" type="number" min="{$withdraw_min}" step="0.01"
                                                       class="form-control mb-3" aria-label="提现金额" placeholder="提现金额（元）">
                                                <select id="withdraw-method" class="form-select mb-3" aria-label="提现方式">
                                                    {foreach $withdraw_methods as $method}
                                                        <option value="{$method}">{$method}</option>
                                                    {/foreach}
                                                </select>
                                                <input id="withdraw-account" type="text" maxlength="255" class="form-control"
                                                       aria-label="收款账号" placeholder="收款账号">
                                            </div>
                                            <div class="card-footer">
                                                <div class="d-flex">
                                                    <button class="btn btn-primary ms-auto"
                                                            hx-post="/user/invite/withdraw" hx-swap="none" hx-disabled-elt="this"
                                                            hx-vals='js:{
                                                                amount: document.getElementById("withdraw-amount").value,
                                                                method: document.getElementById("withdraw-method").value,
                                                                account: document.getElementById("withdraw-account").value
                                                            }'>
                                                        申请提现
                                                    </button>
                                                </div>
                                            </div>
                                        {/if}
                                    </div>
                                </div>
                            {/if}
                        </div>
                    </div>
                {/if}
                {if $withdrawals->isNotEmpty()}
                    <div class="col-12">
                        <div class="card">
                            <div class="card-header">
                                <h3 class="card-title">提现记录</h3>
                            </div>
                            <div class="table-responsive">
                                <table class="table card-table table-vcenter text-nowrap datatable">
                                    <thead>
                                    <tr>
                                        <th>申请时间</th>
                                        <th>金额</th>
                                        <th>提现方式</th>
                                        <th>收款账号</th>
                                        <th>状态</th>
                                        <th>退回的原因</th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    {foreach $withdrawals as $withdrawal}
                                        <tr>
                                            <td>{$withdrawal->create_time}</td>
                                            <td>{$withdrawal->amount} 元</td>
                                            <td>{$withdrawal->method}</td>
                                            <td>{$withdrawal->account}</td>
                                            <td>{$withdrawal->status()}</td>
                                            <td class="text-wrap">{$withdrawal->note}</td>
                                        </tr>
                                    {/foreach}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                {/if}
                <div class="col-12 my-3">
                    <div class="card">
                        <div class="card-header">
                            <h3 class="card-title">返利记录</h3>
                        </div>
                        <div class="table-responsive">
                            <table class="table card-table table-vcenter text-nowrap datatable">
                                <thead>
                                <tr>
                                    <th>记录ID</th>
                                    <th>邀请用户ID</th>
                                    <th>邀请用户昵称</th>
                                    <th>返利金额</th>
                                    <th>返利时间</th>
                                </tr>
                                </thead>
                                <tbody>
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
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {include file='user/footer.tpl'}
