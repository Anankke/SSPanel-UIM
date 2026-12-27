{include file='user/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">订单 #{$order->id}</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="row">
                <div class="col-xx-12 col-sm-7">
                    <div class="card">
                        <div class="card-main">
                            <div class="card-inner">
                                <p class="card-heading">基本信息</p>
                                <dl class="detail-list">
                                    <dt>商品类型</dt>
                                    <dd>{$order->product_type_text}</dd>
                                    <dt>商品名称</dt>
                                    <dd>{$order->product_name}</dd>
                                    <dt>订单优惠码</dt>
                                    <dd>{$order->coupon|default:'无'}</dd>
                                    <dt>订单金额</dt>
                                    <dd class="shop-balance">{$order->price}</dd>
                                    <dt>订单状态</dt>
                                    <dd>{$order->status}</dd>
                                    <dt>创建时间</dt>
                                    <dd>{$order->create_time}</dd>
                                    <dt>更新时间</dt>
                                    <dd>{$order->update_time}</dd>
                                    {if $shows_renewal}
                                        <dt>自动续费</dt>
                                        <dd>{if $order->auto_renew}已开启，续费时没用完的流量作废{else}未开启{/if}</dd>
                                    {/if}
                                    {if $ends_at !== ''}
                                        <dt>到期时间</dt>
                                        <dd>{$ends_at}</dd>
                                    {/if}
                                    {if $resets_at !== ''}
                                        <dt>下次重置流量</dt>
                                        <dd>{$resets_at}</dd>
                                    {/if}
                                    {if $order->plan_credit > 0}
                                        <dt>旧套餐退回余额</dt>
                                        <dd>{$order->plan_credit} 元</dd>
                                    {/if}
                                </dl>
                                {if $waits_for_payment}
                                    <button class="btn btn-flat" type="button" hx-post="/user/order/{$order->id}/cancel" hx-swap="none"
                                            hx-confirm="{if $paid_part !== null}已经用余额付的 {$paid_part} 元会退回余额。{/if}确定要取消这个订单吗？">取消订单</button>
                                {/if}
                                {if $shows_renewal && ($order->auto_renew || $can_renew)}
                                    <button class="btn btn-brand" type="button"
                                            hx-post="/user/order/{$order->id}/auto_renew" hx-swap="none" hx-disabled-elt="this"
                                            hx-vals='{ "on": "{if $order->auto_renew}0{else}1{/if}" }'>
                                        {if $order->auto_renew}关闭自动续费{else}开启自动续费{/if}
                                    </button>
                                {/if}
                            </div>
                        </div>
                    </div>
                    {if $order->product_type !== 'topup' && $order->product_type !== 'reset'}
                        <div class="card">
                            <div class="card-main">
                                <div class="card-inner">
                                    <p class="card-heading">商品内容</p>
                                    <dl class="detail-list">
                                        {if $order->product_type === 'tabp' || $order->product_type === 'time'}
                                            <dt>商品时长</dt>
                                            <dd>{$order->content->time} 天</dd>
                                            <dt>等级时长</dt>
                                            <dd>{$order->content->class_time} 天</dd>
                                            <dt>等级</dt>
                                            <dd>VIP {$order->content->class}</dd>
                                        {/if}
                                        {if $order->product_type === 'tabp' || $order->product_type === 'bandwidth'}
                                            <dt>可用流量</dt>
                                            <dd>{$order->content->bandwidth} GB</dd>
                                        {/if}
                                        {if $order->content->reset_days > 0}
                                            <dt>流量重置周期</dt>
                                            <dd>{$order->content->reset_days} 天</dd>
                                        {/if}
                                        {if $order->product_type === 'tabp' || $order->product_type === 'time'}
                                            <dt>端口速率</dt>
                                            <dd>{if $order->content->speed_limit === null}不变{elseif $order->content->speed_limit === 0}无限制{else}{$order->content->speed_limit} Mbps{/if}</dd>
                                            <dt>同时连接 IP 数</dt>
                                            <dd>{if $order->content->ip_limit === null}不变{elseif $order->content->ip_limit === 0}无限制{else}{$order->content->ip_limit} 个{/if}</dd>
                                        {/if}
                                    </dl>
                                </div>
                            </div>
                        </div>
                    {/if}
                </div>
                <div class="col-xx-12 col-sm-5">
                    <div class="card">
                        <div class="card-main">
                            <div class="card-inner">
                                <p class="card-heading">关联账单</p>
                                <dl class="detail-list">
                                    <dt>账单金额</dt>
                                    <dd class="shop-balance">{$invoice->price}</dd>
                                    <dt>账单状态</dt>
                                    <dd>{$invoice->status}</dd>
                                    <dt>创建时间</dt>
                                    <dd>{$invoice->create_time}</dd>
                                    <dt>更新时间</dt>
                                    <dd>{$invoice->update_time}</dd>
                                    {if $invoice->getOriginal('pay_time')}
                                        <dt>支付时间</dt>
                                        <dd>{$invoice->pay_time}</dd>
                                    {/if}
                                </dl>
                                <div class="table-responsive table-user">
                                    <table class="table table-hover" id="invoice_content_table">
                                        <tr>
                                            <th>名称</th>
                                            <th>价格</th>
                                        </tr>
                                        {foreach $invoice->content as $invoice_content}
                                            <tr>
                                                <td>{$invoice_content->name}</td>
                                                <td>{$invoice_content->price}</td>
                                            </tr>
                                        {/foreach}
                                    </table>
                                </div>
                                <a class="btn btn-block btn-brand" href="/user/invoice/{$invoice->id}/view">查看账单</a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='user/footer.tpl'}
