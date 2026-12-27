{include file='user/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">充值</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">注意!</p>
                        <p>充值付完款，这里的余额会自动更新，通常一分钟内到账。</p>
                        <p><i class="icon icon-lg">attach_money</i>当前余额：<span class="shop-balance" id="user-balance">{$user->money}</span> 元</p>
                    </div>
                </div>
            </div>
            <div class="row">
                <div class="col-xx-12 col-sm-6">
                    <div class="card">
                        <div class="card-main">
                            <div class="card-inner">
                                <p class="card-heading">在线充值</p>
                                <div class="form-group form-group-label">
                                    <label class="floating-label" for="topup_amount">金额</label>
                                    <input class="form-control maxwidth-edit" id="topup_amount" type="number"
                                           min="0" step="any" inputmode="decimal">
                                </div>
                                <button class="btn btn-flat btn-brand" type="button" id="apply-topup"
                                        hx-post="/user/order/create" hx-swap="none" hx-disabled-elt="this"
                                        hx-vals='js:{
                                            amount: document.getElementById("topup_amount").value,
                                            type: "topup"
                                        }'><span class="icon">check</span>&nbsp;充值</button>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xx-12 col-sm-6">
                    <div class="card">
                        <div class="card-main">
                            <div class="card-inner">
                                <p class="card-heading">充值码</p>
                                <div class="form-group form-group-label">
                                    <label class="floating-label" for="giftcard">充值码</label>
                                    <input class="form-control maxwidth-edit" id="giftcard" type="text">
                                </div>
                                <button class="btn btn-flat btn-brand" type="button" id="apply-giftcard"
                                        hx-post="/user/giftcard" hx-swap="none" hx-disabled-elt="this"
                                        hx-vals='js:{ giftcard: document.getElementById("giftcard").value }'><span class="icon">check</span>&nbsp;兑换</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">余额记录</p>
                        <div class="table-responsive table-user">
                            <table class="table table-hover">
                                <tr>
                                    <th>事件 ID</th>
                                    <th>变动前余额</th>
                                    <th>变动后余额</th>
                                    <th>变动金额</th>
                                    <th>备注</th>
                                    <th>变动时间</th>
                                </tr>
                                {foreach $moneylogs as $moneylog}
                                    <tr>
                                        <td>{$moneylog->id}</td>
                                        <td>{$moneylog->before}</td>
                                        <td>{$moneylog->after}</td>
                                        <td>{$moneylog->amount}</td>
                                        <td>{$moneylog->remark}</td>
                                        <td>{$moneylog->create_time}</td>
                                    </tr>
                                {foreachelse}
                                    <tr>
                                        <td colspan="6">暂无余额记录</td>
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

{if $awaited_topup !== null}
    <script>watchInvoice({$awaited_topup});</script>
{/if}
