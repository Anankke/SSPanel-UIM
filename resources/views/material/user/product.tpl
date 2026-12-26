{include file='user/header.tpl'}

{function name=limit value=0 unit=''}{if $value === null}不变{elseif $value === 0}无限制{else}{$value}<span> {$unit}</span>{/if}{/function}

{function name=buy_button product=null}
    {if $product->stock === -1 || $product->stock > 0}
        <a class="btn btn-brand-accent shop-btn" href="/user/order/create?product_id={$product->id}">购买</a>
    {else}
        <button class="btn btn-brand-accent shop-btn" type="button" disabled>告罄</button>
    {/if}
{/function}

{function name=shop_cards products=[]}
    <div class="shop-flex">
        {foreach $products as $product}
            <div class="card">
                <div class="card-main">
                    <div class="shop-name">{$product->name}</div>
                    <div class="shop-price">{$product->price}</div>
                    <div class="shop-tat">
                        {if $product->type === 'tabp'}
                            {if $product->content->reset_days > 0}每 {$product->content->reset_days} 天都有 {/if}{$product->content->bandwidth} GB / {$product->content->time} 天
                        {elseif $product->type === 'time'}
                            {$product->content->time} 天
                        {else}
                            {$product->content->bandwidth} GB
                        {/if}
                    </div>
                    {if $product->type !== 'bandwidth'}
                        <div class="shop-cube">
                            <div>
                                <div class="cube-detail"><span>Lv.</span>{$product->content->class}</div>
                                <div class="cube-title">VIP</div>
                            </div>
                            <div>
                                <div class="cube-detail">{limit value=$product->content->ip_limit unit='个'}</div>
                                <div class="cube-title">同时连接 IP 数</div>
                            </div>
                            <div>
                                <div class="cube-detail">{limit value=$product->content->speed_limit unit='Mbps'}</div>
                                <div class="cube-title">端口速率</div>
                            </div>
                        </div>
                        <div class="shop-content">
                            <div class="shop-content-left">等级时长:</div>
                            <div class="shop-content-right">{$product->content->class_time}<span>天</span></div>
                            {if $product->content->reset_days > 0}
                                <div class="shop-content-left">重置频率:</div>
                                <div class="shop-content-right">{$product->content->bandwidth}<span>GB</span> / {$product->content->reset_days}<span>天</span></div>
                            {/if}
                            {foreach $product->content->periods as $period}
                                <div class="shop-content-left">{$period->days} 天:</div>
                                <div class="shop-content-right">{$period->price}<span>元</span></div>
                            {/foreach}
                        </div>
                    {/if}
                    {if $product->content->description !== ''}
                        <div class="shop-text">
                            {foreach $product->content->highlights() as $line}
                                <div>{$line}</div>
                            {/foreach}
                        </div>
                    {/if}
                    {buy_button product=$product}
                </div>
            </div>
        {/foreach}
    </div>
{/function}

{function name=shop_rows products=[]}
    <div class="shop-table">
        {foreach $products as $product}
            <div class="shop-gridarea">
                <div class="card" data-toggle="collapse" data-target="#product-{$product->id}" aria-expanded="false">
                    <div>
                        <div class="shop-name"><span>{$product->name}</span></div>
                        {if $product->type !== 'bandwidth'}
                            <div class="card-tag tag-gold">VIP {$product->content->class}</div>
                        {/if}
                        <div class="card-tag tag-orange">¥ {$product->price}</div>
                        {if $product->type !== 'time'}
                            <div class="card-tag tag-cyan">{$product->content->bandwidth} GB</div>
                        {/if}
                        {if $product->type !== 'bandwidth'}
                            <div class="card-tag tag-blue">{$product->content->time} 天</div>
                        {/if}
                    </div>
                    <div>
                        <i class="material-icons">expand_more</i>
                    </div>
                </div>
                {buy_button product=$product}
                <div class="shop-drop collapse" id="product-{$product->id}">
                    {if $product->type !== 'bandwidth'}
                        <div class="card-tag tag-black">等级时长</div>
                        <div class="card-tag tag-blue">{$product->content->class_time} 天</div>
                        {foreach $product->content->periods as $period}
                            <div class="card-tag tag-black">{$period->days} 天</div>
                            <div class="card-tag tag-blue">{$period->price} 元</div>
                        {/foreach}
                        {if $product->content->reset_days > 0}
                            <div class="card-tag tag-black">重置频率</div>
                            <div class="card-tag tag-blue">{$product->content->bandwidth} GB / {$product->content->reset_days} 天</div>
                        {/if}
                        <div class="card-tag tag-black">端口速率</div>
                        <div class="card-tag tag-blue">{limit value=$product->content->speed_limit unit='Mbps'}</div>
                        <div class="card-tag tag-black">同时连接 IP 数</div>
                        <div class="card-tag tag-blue">{limit value=$product->content->ip_limit unit='个'}</div>
                    {else}
                        <div class="card-tag tag-black">流量包流量</div>
                        <div class="card-tag tag-blue">{$product->content->bandwidth} GB</div>
                    {/if}
                    {foreach $product->content->highlights() as $line}
                        <div>{$line}</div>
                    {/foreach}
                </div>
            </div>
        {/foreach}
    </div>
{/function}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">商品列表</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p>套餐等级指购买后可用此等级及以下的所有节点，若要解锁更高等级的节点，需要购买更高等级的套餐。</p>
                        <p><i class="icon icon-lg">attach_money</i>当前余额：<span class="shop-balance">{$user->money}</span> 元</p>
                        {if $reset_price !== null}
                            <p>
                                你现在的套餐可以花 {$reset_price} 元把已用流量清零，到期时间和重置日不变。
                                <button class="btn btn-flat btn-brand" type="button" hx-post="/user/order/create" hx-swap="none"
                                        hx-disabled-elt="this" hx-vals='{ "type": "reset" }'>重置流量</button>
                            </p>
                        {/if}
                    </div>
                </div>
            </div>
            <div data-views="shop">
                <div class="shop-toolbar">
                    {if count($types) > 1}
                        {$icons = ['tabp' => 'data_usage', 'bandwidth' => 'swap_vert', 'time' => 'schedule']}
                        {$names = ['tabp' => '时间流量包', 'bandwidth' => '流量包', 'time' => '时间包']}
                        <nav class="tab-nav">
                            <ul class="nav nav-list">
                                {foreach $types as $type}
                                    <li{if $type@first} class="active"{/if}><a data-toggle="tab" href="#{$type}"><i class="icon icon-lg">{$icons[$type]}</i>&nbsp;{$names[$type]}</a></li>
                                {/foreach}
                            </ul>
                        </nav>
                    {/if}
                    <div class="view-switch">
                        <button type="button" data-view="cards" aria-label="卡片"><i class="material-icons">apps</i></button>
                        <button type="button" data-view="table" aria-label="列表"><i class="material-icons">dehaze</i></button>
                    </div>
                </div>
                <div class="tab-content">
                    {$products = ['tabp' => $tabps, 'bandwidth' => $bandwidths, 'time' => $times]}
                    {foreach $types as $type}
                        <div class="tab-pane fade{if $type@first} active in{/if}" id="{$type}">
                            <div data-view-pane="cards">{shop_cards products=$products[$type]}</div>
                            <div data-view-pane="table" hidden>{shop_rows products=$products[$type]}</div>
                        </div>
                    {foreachelse}
                        <div class="shop-flex">
                            <div class="card shop-empty"><div class="card-main">暂无商品</div></div>
                        </div>
                    {/foreach}
                </div>
            </div>
        </section>
    </div>
</main>

{include file='user/footer.tpl'}
