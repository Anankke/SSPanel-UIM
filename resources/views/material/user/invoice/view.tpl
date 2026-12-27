{include file='user/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">账单 #{$invoice->id}</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            {$payable = $invoice->status === 'unpaid' || $invoice->status === 'partially_paid'}
            <div class="row">
                <div class="col-xx-12{if $payable} col-sm-7{/if}">
                    <div class="card">
                        <div class="card-main">
                            <div class="card-inner">
                                <p class="card-heading">基本信息</p>
                                <dl class="detail-list">
                                    <dt>订单 ID</dt>
                                    <dd>{$invoice->order_id}</dd>
                                    <dt>账单金额</dt>
                                    <dd class="shop-balance">{$invoice->price}</dd>
                                    <dt>账单状态</dt>
                                    <dd>{$invoice->status_text}</dd>
                                    <dt>创建时间</dt>
                                    <dd>{$invoice->create_time}</dd>
                                    <dt>更新时间</dt>
                                    <dd>{$invoice->update_time}</dd>
                                    {if ! $payable}
                                        <dt>支付时间</dt>
                                        <dd>{$invoice->pay_time}</dd>
                                    {/if}
                                    {if $paylist}
                                        <dt>支付网关单号</dt>
                                        <dd>{$paylist->tradeno}</dd>
                                    {/if}
                                </dl>
                                {if $payable}
                                    <button class="btn btn-flat" type="button" hx-post="/user/order/{$invoice->order_id}/cancel" hx-swap="none"
                                            hx-confirm="{if $paid_part !== null}已经用余额付的 {$paid_part} 元会退回余额。{/if}确定要取消这个订单吗？">取消订单</button>
                                {/if}
                            </div>
                            <div class="card-inner">
                                <p class="card-heading">账单详情</p>
                                <div class="table-responsive table-user">
                                    <table class="table table-hover">
                                        <tr>
                                            <th>名称</th>
                                            <th>价格</th>
                                        </tr>
                                        {foreach $invoice_content as $invoice_content_detail}
                                            <tr>
                                                <td>{$invoice_content_detail->name}</td>
                                                <td>{$invoice_content_detail->price}</td>
                                            </tr>
                                        {/foreach}
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                {if $payable}
                    <div class="col-xx-12 col-sm-5">
                        {if $invoice->type !== 'topup'}
                            <div class="card">
                                <div class="card-main">
                                    <div class="card-inner">
                                        <p class="card-heading">余额支付</p>
                                        <p><i class="icon icon-lg">attach_money</i>当前余额：<span class="shop-balance">{$user->money}</span> 元</p>
                                        {if $returned > 0}
                                            <p>付款后换掉现在的套餐，没用完的部分约 <span class="shop-balance">{$returned}</span> 元，退进余额{if $missing === null && $rest > 0}，可以直接抵这张账单{/if}</p>
                                        {/if}
                                        {if $missing !== null}
                                            <p>{if $user->money > 0}剩下的没付完时可以取消订单，抵掉的退回余额。{/if}再<a href="/user/money">充值</a> {$missing} 元就能用余额一次付清。</p>
                                        {/if}
                                        <button class="btn btn-block btn-brand" type="button"{if $user->money <= 0 && $missing !== null} disabled{/if}
                                                hx-post="/user/invoice/pay_balance" hx-swap="none" hx-disabled-elt="this"
                                                hx-vals='js:{
                                                    invoice_id: {$invoice->id},
                                                    whole: {if $missing === null}1{else}0{/if},
                                                }'>{if $missing === null}用余额支付 {$invoice->price} 元{elseif $user->money > 0}先用余额抵 {$money} 元，还差 {$rest} 元{else}余额不足{/if}</button>
                                    </div>
                                </div>
                            </div>
                        {/if}
                        {foreach $payments as $payment}
                            {$payment_name = $payment::_name()}
                            <div class="card">
                                <div class="card-main">
                                    {include file="gateway/$payment_name.tpl"}
                                </div>
                            </div>
                        {foreachelse}
                            {if $invoice->type === 'topup'}
                                <div class="card">
                                    <div class="card-main">
                                        <div class="card-inner">
                                            <p>暂无可用支付方式</p>
                                        </div>
                                    </div>
                                </div>
                            {/if}
                        {/foreach}
                    </div>
                {/if}
            </div>
        </section>
    </div>
</main>

{include file='user/footer.tpl'}

{if $awaits_payment}
    <script>watchInvoice({$invoice->id});</script>
{/if}
