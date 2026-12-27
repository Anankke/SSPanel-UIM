{include file='user/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">订单确认</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="row">
                <div class="col-xx-12 col-sm-7">
                    <div class="card">
                        <div class="card-main">
                            <div class="card-inner">
                                <p class="card-heading">订单内容</p>
                                <dl class="detail-list">
                                    <dt>商品名称</dt>
                                    <dd>{$product->name}</dd>
                                    <dt>商品类型</dt>
                                    <dd>{$product->type_text}</dd>
                                    {if $product->type !== 'bandwidth'}
                                        <dt>商品时长</dt>
                                        <dd>{$product->content->time} 天</dd>
                                        <dt>等级时长</dt>
                                        <dd>{$product->content->class_time} 天</dd>
                                        <dt>等级</dt>
                                        <dd>VIP {$product->content->class}</dd>
                                    {/if}
                                    {if $product->type !== 'time'}
                                        <dt>可用流量</dt>
                                        <dd>{$product->content->bandwidth} GB</dd>
                                    {/if}
                                    {if $product->content->reset_days > 0}
                                        <dt>流量重置周期</dt>
                                        <dd>{$product->content->reset_days} 天</dd>
                                    {/if}
                                    {if $product->type !== 'bandwidth'}
                                        <dt>端口速率</dt>
                                        <dd>{if $product->content->speed_limit === null}不变{elseif $product->content->speed_limit === 0}无限制{else}{$product->content->speed_limit} Mbps{/if}</dd>
                                        <dt>同时连接 IP 数</dt>
                                        <dd>{if $product->content->ip_limit === null}不变{elseif $product->content->ip_limit === 0}无限制{else}{$product->content->ip_limit} 个{/if}</dd>
                                    {/if}
                                </dl>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xx-12 col-sm-5">
                    <div class="card">
                        <div class="card-main">
                            <div class="card-inner">
                                <p class="card-heading">您有优惠码吗？</p>
                                <div class="form-group form-group-label">
                                    <label class="floating-label" for="coupon">有的话，请在这里输入</label>
                                    <input class="form-control maxwidth-edit" id="coupon" type="text">
                                </div>
                                <button class="btn btn-flat btn-brand" type="button"
                                        hx-post="/user/coupon" hx-swap="none"
                                        hx-vals='js:{
                                            coupon: document.getElementById("coupon").value,
                                            product_id: {$product->id},
                                            days: {$period->days},
                                        }'>应用</button>
                            </div>
                            <div class="card-inner">
                                <p class="card-heading">价格明细（元）</p>
                                {if count($periods) > 1}
                                    <p>
                                        {foreach $periods as $choice}
                                            <a class="btn{if $choice->days === $period->days} btn-brand{/if}"
                                               href="/user/order/create?product_id={$product->id}&days={$choice->days}">{$choice->days} 天</a>
                                        {/foreach}
                                    </p>
                                {/if}
                                <dl class="detail-list">
                                    <dt>商品价格</dt>
                                    <dd>{$period->price}</dd>
                                    {if $quote->own_discount > 0}
                                        <dt>个人折扣 {$user->discount}%</dt>
                                        <dd>-{$quote->own_discount}</dd>
                                    {/if}
                                    <dt>优惠码</dt>
                                    <dd id="coupon-code">无</dd>
                                    <dt>优惠额度</dt>
                                    <dd id="product-buy-discount">0</dd>
                                    <dt>总金额</dt>
                                    <dd class="shop-balance" id="product-buy-total">{$quote->price}</dd>
                                </dl>
                                {if $can_renew}
                                    <div class="checkbox switch margin-bottom">
                                        <label for="auto-renew">
                                            <input checked class="access-hide" id="auto-renew" type="checkbox"><span class="switch-toggle"></span>到期用余额自动续费
                                        </label>
                                    </div>
                                    <p>自动续费时，流量换成这个套餐的量，没用完的作废。</p>
                                {/if}
                                {if $stops_renewal}
                                    <p>付款后，你其他订单的自动续费会关闭，想留着可以到订单页再打开。</p>
                                {/if}
                                {if $only_extends}
                                    <p>付款后只加天数，已用流量和下次重置的日子都不变。</p>
                                {/if}
                                {if $days_lost > 0}
                                    <p class="text-red">付款后立即换成这个套餐，现在的 VIP {$user->class} 还剩 {$days_lost} 天，会作废。{if $returned > 0}没用完的部分约 {$returned} 元，退进余额，以付款那时为准。{/if}</p>
                                {/if}
                                <button class="btn btn-block btn-brand" type="button"
                                        hx-post="/user/order/create" hx-swap="none" hx-disabled-elt="this"
                                        {if $days_lost > 0}hx-confirm="现在的 VIP {$user->class} 还剩 {$days_lost} 天，换套餐后会作废{if $returned > 0}，约 {$returned} 元退进余额{/if}。确定要换吗？"{/if}
                                        hx-vals='js:{
                                            type: "product",
                                            coupon: document.getElementById("coupon").value,
                                            product_id: {$product->id},
                                            days: {$period->days},
                                            auto_renew: document.getElementById("auto-renew")?.checked ? 1 : 0,
                                        }'>确认订单</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='user/footer.tpl'}
