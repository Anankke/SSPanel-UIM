{include file='user/header.tpl'}

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title">商品列表</span>
                    </h2>
                    <div class="page-pretitle my-3">
                        <span class="home-subtitle">浏览你所需要的商品</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            <div class="row row-cards">
                <div class="col-12">
                    <div class="card">
                        {if count($types) > 1}
                            {$icons = ['tabp' => 'ti-rotate-360', 'bandwidth' => 'ti-arrows-down-up', 'time' => 'ti-clock']}
                            {$names = ['tabp' => '时间流量包', 'bandwidth' => '流量包', 'time' => '时间包']}
                            <ul class="nav nav-tabs nav-fill" data-bs-toggle="tabs">
                                {foreach $types as $type}
                                    <li class="nav-item">
                                        <a href="#{$type}" class="nav-link{if $type@first} active{/if}" data-bs-toggle="tab">
                                            <i class="ti {$icons[$type]} icon"></i>
                                            &nbsp;{$names[$type]}
                                        </a>
                                    </li>
                                {/foreach}
                            </ul>
                        {/if}
                        {$shown = $types[0]|default:''}
                        <div class="card-body">
                            {if $reset_price !== null}
                                <div class="alert alert-info d-flex align-items-center" role="alert">
                                    <span>你现在的套餐可以花 {$reset_price} 元把已用流量清零，到期时间和重置日不变</span>
                                    <button class="btn btn-primary ms-auto" type="button" hx-post="/user/order/create" hx-swap="none"
                                            hx-vals='{ "type": "reset" }'>
                                        重置流量
                                    </button>
                                </div>
                            {/if}
                            {if $shown === ''}
                                暂无商品
                            {/if}
                            <div class="tab-content">
                                <div class="tab-pane show{if $shown === 'tabp'} active{/if}" id="tabp">
                                    <div class="row">
                                        {foreach $tabps as $tabp}
                                            <div class="col-md-3 col-sm-12 my-3">
                                                <div class="card card-md">
                                                    <div class="card-body text-center">
                                                        <div id="product-{$tabp->id}-name"
                                                             class="text-uppercase text-secondary font-weight-medium">
                                                            {$tabp->name}</div>
                                                        <div id="product-{$tabp->id}-price"
                                                             class="display-6 my-3">
                                                            <p class="fw-bold">{$tabp->price}</p>
                                                            <i class="ti ti-currency-yuan"></i>
                                                        </div>
                                                        {foreach $tabp->content->periods as $period}
                                                            <div class="text-secondary">{$period->days} 天 {$period->price} 元</div>
                                                        {/foreach}
                                                        {if $tabp->content->description !== ''}
                                                            <div class="my-3">
                                                                {foreach $tabp->content->highlights() as $line}
                                                                    <div>{$line}</div>
                                                                {/foreach}
                                                            </div>
                                                        {/if}
                                                        <div class="list-group list-group-flush">
                                                            <div class="list-group-item">
                                                                <div class="row align-items-center">
                                                                    <div class="col text-truncate">
                                                                        <div class="text-reset d-block">
                                                                            Lv. {$tabp->content->class}</div>
                                                                        <div class="d-block text-secondary text-truncate mt-n1">
                                                                            等级
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                            <div class="list-group-item">
                                                                <div class="row align-items-center">
                                                                    <div class="col text-truncate">
                                                                        <div class="text-reset d-block">{$tabp->content->class_time}
                                                                            天
                                                                        </div>
                                                                        <div class="d-block text-secondary text-truncate mt-n1">
                                                                            等级时长
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                            <div class="list-group-item">
                                                                <div class="row align-items-center">
                                                                    <div class="col text-truncate">
                                                                        <div class="text-reset d-block">{$tabp->content->bandwidth}
                                                                            GB{if $tabp->content->reset_days > 0} / {$tabp->content->reset_days} 天{/if}
                                                                        </div>
                                                                        <div class="d-block text-secondary text-truncate mt-n1">
                                                                            可用流量
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                            <div class="list-group-item">
                                                                <div class="row align-items-center">
                                                                    <div class="col text-truncate">
                                                                        {if $tabp->content->speed_limit === 0}
                                                                            <div class="text-reset d-block">不限制</div>
                                                                        {else}
                                                                            <div class="text-reset d-block">{$tabp->content->speed_limit}
                                                                                Mbps
                                                                            </div>
                                                                        {/if}
                                                                        <div class="d-block text-secondary text-truncate mt-n1">
                                                                            连接速度
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                            <div class="list-group-item">
                                                                <div class="row align-items-center">
                                                                    <div class="col text-truncate">
                                                                        {if $tabp->content->ip_limit === 0}
                                                                            <div class="text-reset d-block">不限制</div>
                                                                        {else}
                                                                            <div class="text-reset d-block">{$tabp->content->ip_limit}</div>
                                                                        {/if}
                                                                        <div class="d-block text-secondary text-truncate mt-n1">
                                                                            同时连接 IP 数
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="row g-2">
                                                            {if $tabp->stock === -1 || $tabp->stock > 0}
                                                                <div class="col">
                                                                    <a href="/user/order/create?product_id={$tabp->id}"
                                                                       class="btn btn-primary w-100 my-3">购买</a>
                                                                </div>
                                                            {else}
                                                                <div class="col">
                                                                    <a href="" class="btn btn-primary w-100 my-3"
                                                                       disabled>告罄</a>
                                                                </div>
                                                            {/if}
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        {/foreach}
                                    </div>
                                </div>
                                <div class="tab-pane show{if $shown === 'bandwidth'} active{/if}" id="bandwidth">
                                    <div class="row">
                                        {foreach $bandwidths as $bandwidth}
                                            <div class="col-md-3 col-sm-12 my-3">
                                                <div class="card card-md">
                                                    <div class="card-body text-center">
                                                        <div id="product-{$bandwidth->id}-name"
                                                             class="text-uppercase text-secondary font-weight-medium">
                                                            {$bandwidth->name}</div>
                                                        <div id="product-{$bandwidth->id}-price"
                                                             class="display-6 my-3">
                                                            <p class="fw-bold">{$bandwidth->price}</p>
                                                            <i class="ti ti-currency-yuan"></i>
                                                        </div>
                                                        {if $bandwidth->content->description !== ''}
                                                            <div class="my-3">
                                                                {foreach $bandwidth->content->highlights() as $line}
                                                                    <div>{$line}</div>
                                                                {/foreach}
                                                            </div>
                                                        {/if}
                                                        <div class="list-group list-group-flush">
                                                            <div class="list-group-item">
                                                                <div class="row align-items-center">
                                                                    <div class="col text-truncate">
                                                                        <div class="text-reset d-block">{$bandwidth->content->bandwidth}
                                                                            GB
                                                                        </div>
                                                                        <div class="d-block text-secondary text-truncate mt-n1">
                                                                            可用流量
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="row g-2">
                                                            {if $bandwidth->stock === -1 || $bandwidth->stock > 0}
                                                                <div class="col">
                                                                    <a href="/user/order/create?product_id={$bandwidth->id}"
                                                                       class="btn btn-primary w-100 my-3">购买</a>
                                                                </div>
                                                            {else}
                                                                <div class="col">
                                                                    <a href="" class="btn btn-primary w-100 my-3"
                                                                       disabled>告罄</a>
                                                                </div>
                                                            {/if}
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        {/foreach}
                                    </div>
                                </div>
                                <div class="tab-pane show{if $shown === 'time'} active{/if}" id="time">
                                    <div class="row">
                                        {foreach $times as $time}
                                            <div class="col-md-3 col-sm-12 my-3">
                                                <div class="card card-md">
                                                    <div class="card-body text-center">
                                                        <div id="product-{$time->id}-name"
                                                             class="text-uppercase text-secondary font-weight-medium">
                                                            {$time->name}
                                                        </div>
                                                        <div id="product-{$time->id}-price"
                                                             class="display-6 my-3"><p
                                                                    class="fw-bold">{$time->price}</p>
                                                            <i class="ti ti-currency-yuan"></i>
                                                        </div>
                                                        {foreach $time->content->periods as $period}
                                                            <div class="text-secondary">{$period->days} 天 {$period->price} 元</div>
                                                        {/foreach}
                                                        {if $time->content->description !== ''}
                                                            <div class="my-3">
                                                                {foreach $time->content->highlights() as $line}
                                                                    <div>{$line}</div>
                                                                {/foreach}
                                                            </div>
                                                        {/if}
                                                        <div class="list-group list-group-flush">
                                                            <div class="list-group-item">
                                                                <div class="row align-items-center">
                                                                    <div class="col text-truncate">
                                                                        <div class="text-reset d-block">
                                                                            Lv. {$time->content->class}</div>
                                                                        <div class="d-block text-secondary text-truncate mt-n1">
                                                                            等级
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                            <div class="list-group-item">
                                                                <div class="row align-items-center">
                                                                    <div class="col text-truncate">
                                                                        <div class="text-reset d-block">{$time->content->class_time}
                                                                            天
                                                                        </div>
                                                                        <div class="d-block text-secondary text-truncate mt-n1">
                                                                            等级时长
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                            <div class="list-group-item">
                                                                <div class="row align-items-center">
                                                                    <div class="col text-truncate">
                                                                        {if $time->content->speed_limit === 0}
                                                                            <div class="text-reset d-block">不限制</div>
                                                                        {else}
                                                                            <div class="text-reset d-block">{$time->content->speed_limit}
                                                                                Mbps
                                                                            </div>
                                                                        {/if}
                                                                        <div class="d-block text-secondary text-truncate mt-n1">
                                                                            连接速度
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                            <div class="list-group-item">
                                                                <div class="row align-items-center">
                                                                    <div class="col text-truncate">
                                                                        {if $time->content->ip_limit === 0}
                                                                            <div class="text-reset d-block">不限制</div>
                                                                        {else}
                                                                            <div class="text-reset d-block">{$time->content->ip_limit}</div>
                                                                        {/if}
                                                                        <div class="d-block text-secondary text-truncate mt-n1">
                                                                            同时连接 IP 数
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="row g-2">
                                                            {if $time->stock === -1 || $time->stock > 0}
                                                                <div class="col">
                                                                    <a href="/user/order/create?product_id={$time->id}"
                                                                       class="btn btn-primary w-100 my-3">购买</a>
                                                                </div>
                                                            {else}
                                                                <div class="col">
                                                                    <a href="" class="btn btn-primary w-100 my-3"
                                                                       disabled>告罄</a>
                                                                </div>
                                                            {/if}
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        {/foreach}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {include file='user/footer.tpl'}
