{include file='user/header.tpl'}

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title">创建订单</span>
                    </h2>
                    <div class="page-pretitle my-3">
                        <span class="home-subtitle">创建商品订单</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            <div class="row row-cards">
                <div class="col-sm-12 col-md-6 col-lg-9">
                    <div class="card">
                        <div class="card-header">
                            <h3 class="card-title">订单内容</h3>
                        </div>
                        <div class="card-body">
                            <table class="table table-transparent table-responsive">
                                <tr hidden>
                                    <td>商品ID</td>
                                    <td id="product-id" class="text-end">{$product->id}</td>
                                </tr>
                                <tr>
                                    <td>商品名称</td>
                                    <td class="text-end">{$product->name}</td>
                                </tr>
                                <tr>
                                    <td>商品类型</td>
                                    <td class="text-end">{$product->type_text}</td>
                                </tr>
                                {if $product->type === 'tabp' || $product->type === 'time'}
                                    <tr>
                                        <td>商品时长</td>
                                        <td class="text-end">{$product->content->time} 天</td>
                                    </tr>
                                    <tr>
                                        <td>等级时长</td>
                                        <td class="text-end">{$product->content->class_time} 天</td>
                                    </tr>
                                    <tr>
                                        <td>等级</td>
                                        <td class="text-end">Lv. {$product->content->class}</td>
                                    </tr>
                                {/if}
                                {if $product->type === 'tabp' || $product->type === 'bandwidth'}
                                    <tr>
                                        <td>可用流量</td>
                                        <td class="text-end">{$product->content->bandwidth} GB</td>
                                    </tr>
                                {/if}
                                {if $product->content->reset_days > 0}
                                    <tr>
                                        <td>流量重置周期</td>
                                        <td class="text-end">{$product->content->reset_days} 天</td>
                                    </tr>
                                {/if}
                                {if $product->type === 'tabp' || $product->type === 'time'}
                                    <tr>
                                        <td>速率限制</td>
                                        {if $product->content->speed_limit === 0}
                                            <td class="text-end">不限制</td>
                                        {else}
                                            <td class="text-end">{$product->content->speed_limit} Mbps</td>
                                        {/if}
                                    </tr>
                                    <tr>
                                        <td>同时连接 IP 限制</td>
                                        {if $product->content->ip_limit === 0}
                                            <td class="text-end">不限制</td>
                                        {else}
                                            <td class="text-end">{$product->content->ip_limit}</td>
                                        {/if}
                                    </tr>
                                {/if}
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-sm-12 col-md-6 col-lg-3">
                    <div class="card">
                        <div class="card-header">
                            <h3 class="card-title">价格明细（元）</h3>
                        </div>
                        <div class="card-body">
                            {if count($periods) > 1}
                                <div class="btn-list mb-3">
                                    {foreach $periods as $choice}
                                        <a class="btn{if $choice->days === $period->days} active{/if}"
                                           href="/user/order/create?product_id={$product->id}&days={$choice->days}">{$choice->days} 天</a>
                                    {/foreach}
                                </div>
                            {/if}
                            <table class="table table-transparent table-responsive">
                                <tr>
                                    <td>商品价格</td>
                                    <td class="text-end">{$period->price}</td>
                                </tr>
                                {if $quote->own_discount > 0}
                                    <tr>
                                        <td>个人折扣 {$user->discount}%</td>
                                        <td class="text-end">-{$quote->own_discount}</td>
                                    </tr>
                                {/if}
                                <tr>
                                    <td>优惠码</td>
                                    <td class="text-end" id="coupon-code"></td>
                                </tr>
                                <tr>
                                    <td>优惠金额</td>
                                    <td class="text-end" id="product-buy-discount"></td>
                                </tr>
                                <tr>
                                    <td>实际支付</td>
                                    <td class="text-end" id="product-buy-total">{$quote->price}</td>
                                </tr>
                            </table>
                        </div>
                    </div>
                    <div class="card my-3">
                        <div class="card-header">
                            <h3 class="card-title">优惠码</h3>
                        </div>
                        <div class="card-body">
                            <div class="mb-3">
                                <div class="input-group mb-2">
                                    <input id="coupon" type="text" class="form-control"
                                           placeholder="填写优惠码，没有请留空">
                                    <button class="btn" type="button"
                                            hx-post="/user/coupon" hx-swap="none"
                                            hx-vals='js:{
                                                coupon: document.getElementById("coupon").value,
                                                product_id: {$product->id},
                                                days: {$period->days},
                                            }'>
                                        应用
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="card my-3">
                        <div class="card-body">
                            {if $can_renew}
                                <label class="form-check form-switch">
                                    <input id="auto-renew" class="form-check-input" type="checkbox" checked>
                                    <span class="form-check-label">到期用余额自动续费</span>
                                </label>
                                <p>自动续费时，流量换成这个套餐的量，没用完的作废。</p>
                            {/if}
                            {if $stops_renewal}
                                <p>付款后，你其他订单的自动续费会关闭，想留着可以到订单页再打开。</p>
                            {/if}
                            {if $only_extends}
                                <p>付款后只加天数，已用流量和下次重置的日子都不变。</p>
                            {/if}
                            {if $days_lost > 0}
                                <p>付款后立即换成这个套餐，现在的 Lv. {$user->class} 还剩 {$days_lost} 天，会作废。{if $returned > 0}没用完的部分约 {$returned} 元，退进余额，以付款那时为准。{/if}</p>
                            {/if}
                            <button class="btn btn-primary w-100 my-3"
                                    hx-post="/user/order/create" hx-swap="none"
                                    {if $days_lost > 0}hx-confirm="现在的 Lv. {$user->class} 还剩 {$days_lost} 天，换套餐后会作废{if $returned > 0}，约 {$returned} 元退进余额{/if}。确定要换吗？"{/if}
                                    hx-vals='js:{
                                        type: "product",
                                        coupon: document.getElementById("coupon").value,
                                        product_id: {$product->id},
                                        days: {$period->days},
                                        auto_renew: document.getElementById("auto-renew")?.checked ? 1 : 0,
                                    }'>
                                创建订单
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {include file='user/footer.tpl'}
