{include file='user/header.tpl'}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">用户中心</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="ui-card-wrap">
                <div class="col-xx-12 col-xs-6 col-lg-3">
                    <div class="card user-info">
                        <div class="user-info-main">
                            <div class="nodemain">
                                <div class="nodehead node-flex">
                                    <div class="nodename">帐号等级</div>
                                </div>
                                <div class="nodemiddle node-flex">
                                    <div class="nodetype">
                                        {if $user_class !== 0}VIP {$user_class}{else}普通用户{/if}
                                    </div>
                                </div>
                                <div class="nodemiddle node-flex">
                                    <div class="user-info-note">{if $user_class !== 0}等级到期时间 {if $class_expire_days > 3650}长期有效{else}{$user->class_expire}{/if}{else}升级解锁 VIP 节点{/if}</div>
                                </div>
                            </div>
                        </div>
                        <div class="user-info-bottom">
                            <div class="nodeinfo node-flex">
                                {if $plan_ended}
                                    <span><i class="icon icon-md">event</i> 套餐已到期</span>
                                {elseif $user_class !== 0}
                                    <span><i class="icon icon-md">event</i> {if $class_expire_days > 3650}长期有效{elseif $class_expire_days === 0}今天到期{else}{$class_expire_days} 天后到期{/if}</span>
                                {else}
                                    <span><i class="icon icon-md">add_circle</i> 尚未购买套餐</span>
                                {/if}
                                <a href="/user/product" class="card-tag tag-orange">商店</a>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xx-12 col-xs-6 col-lg-3">
                    <div class="card user-info">
                        <div class="user-info-main">
                            <div class="nodemain">
                                <div class="nodehead node-flex">
                                    <div class="nodename">余额</div>
                                </div>
                                <div class="nodemiddle node-flex">
                                    <div class="nodetype">
                                        {$user_money} 元
                                    </div>
                                </div>
                                <div class="nodemiddle node-flex">
                                    <div class="user-info-note">可用于购买套餐</div>
                                </div>
                            </div>
                        </div>
                        <div class="user-info-bottom">
                            <div class="nodeinfo node-flex">
                                <span><i class="icon icon-md">account_balance_wallet</i> 账户余额</span>
                                <a href="/user/money" class="card-tag tag-green">充值</a>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xx-12 col-xs-6 col-lg-3">
                    <div class="card user-info">
                        <div class="user-info-main">
                            <div class="nodemain">
                                <div class="nodehead node-flex">
                                    <div class="nodename">同时连接 IP 数</div>
                                </div>
                                <div class="nodemiddle node-flex">
                                    <div class="nodetype">
                                        {if $ip_limit != 0}{$ip_limit} 个{else}无限制{/if}
                                    </div>
                                </div>
                                <div class="nodemiddle node-flex">
                                    <div class="user-info-note">上次使用：{$user->lastUseTime()}</div>
                                </div>
                            </div>
                        </div>
                        <div class="user-info-bottom">
                            <div class="nodeinfo node-flex">
                                <span><i class="icon icon-md">donut_large</i> 在线设备限制数</span>
                                <a href="/user/profile" class="card-tag tag-blue">查看</a>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xx-12 col-xs-6 col-lg-3">
                    <div class="card user-info">
                        <div class="user-info-main">
                            <div class="nodemain">
                                <div class="nodehead node-flex">
                                    <div class="nodename">端口速率</div>
                                </div>
                                <div class="nodemiddle node-flex">
                                    <div class="nodetype">
                                        {if $speed_limit != 0}{$speed_limit} Mbps{else}无限制{/if}
                                    </div>
                                </div>
                                <div class="nodemiddle node-flex">
                                    <div class="user-info-note">实际速率受限于运营商带宽上限</div>
                                </div>
                            </div>
                        </div>
                        <div class="user-info-bottom">
                            <div class="nodeinfo node-flex">
                                <span><i class="icon icon-md">signal_cellular_alt</i> 账户最高下行网速</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="ui-card-wrap home-panels">
                <div class="col-xx-12 col-sm-5 home-side">
                    <div class="card">
                        <div class="card-main">
                            <div class="card-inner margin-bottom-no">
                                <p class="card-heading"><i class="icon icon-md">data_usage</i> 流量使用情况</p>
                                <div class="progressbar">
                                    <div class="before"></div>
                                    <div class="bar tuse color3" style="width: {$user->todayUsedTrafficPercent()}%"></div>
                                    <div class="label-flex">
                                        <div class="label la-top">
                                            <div class="bar ard color3"></div>
                                            <span class="traffic-info">今日已用</span>
                                            <code class="card-tag tag-red">{$user->todayUsedTraffic()}</code>
                                        </div>
                                    </div>
                                </div>
                                <div class="progressbar">
                                    <div class="before"></div>
                                    <div class="bar ard color2" style="width: {$user->lastUsedTrafficPercent()}%"><span></span></div>
                                    <div class="label-flex">
                                        <div class="label la-top">
                                            <div class="bar ard color2"><span></span></div>
                                            <span class="traffic-info">过去已用</span>
                                            <code class="card-tag tag-orange">{$user->lastUsedTraffic()}</code>
                                        </div>
                                    </div>
                                </div>
                                <div class="progressbar">
                                    <div class="before"></div>
                                    <div class="bar remain color" style="width: {$user->unusedTrafficPercent()}%"><span></span></div>
                                    <div class="label-flex">
                                        <div class="label la-top">
                                            <div class="bar ard color"><span></span></div>
                                            <span class="traffic-info">剩余流量</span>
                                            <code class="card-tag tag-green">{$user->unusedTraffic()}</code>
                                        </div>
                                    </div>
                                </div>
                                {if $resets_on !== ''}
                                    <p>{$resets_on}重置</p>
                                {/if}
                            </div>
                            {if $reset_price !== null}
                                <div class="card-inner margin-bottom-no">
                                    <p>流量不够用时，可以花 {$reset_price} 元把已用流量清零。</p>
                                    <div class="card-action">
                                        <div class="usercheck pull-left">
                                            <button class="btn btn-brand btn-flat" type="button" hx-post="/user/order/create" hx-swap="none"
                                                    hx-disabled-elt="this" hx-vals='{ "type": "reset" }'>重置流量</button>
                                        </div>
                                    </div>
                                </div>
                            {/if}
                            {if $day_trade !== null}
                                <div class="card-inner margin-bottom-no">
                                    <p>流量不够用时，可以用 {$day_trade->days} 天等级时间换 {$day_trade->gb} GB 流量。</p>
                                    <div class="card-action">
                                        <div class="usercheck pull-left">
                                            <button class="btn btn-brand btn-flat" type="button" hx-post="/user/trade_days" hx-swap="none"
                                                    hx-vals='{ "days": {$day_trade->days} }'
                                                    hx-confirm="等级到期时间会提前 {$day_trade->days} 天，流量增加 {$day_trade->gb} GB，用到下次重置流量为止。确定要{$day_trade_name}吗？">{$day_trade_name}</button>
                                        </div>
                                    </div>
                                </div>
                            {/if}
                            {if $public_setting['enable_checkin']}
                                <div class="card-inner margin-bottom-no">
                                    <p class="card-heading"><i class="icon icon-md">account_circle</i> 签到</p>
                                    <p>
                                        每天可签到一次，每次赠送流量
                                        {if $public_setting['checkin_min'] !== $public_setting['checkin_max']}
                                            {$public_setting['checkin_min']}MB ～ {$public_setting['checkin_max']}MB。
                                        {else}
                                            {$public_setting['checkin_min']}MB。
                                        {/if}
                                    </p>
                                    <p>上次签到时间：<span id="last-checkin-time">{$user->lastCheckInTime()}</span></p>
                                    {if $public_setting['enable_checkin_captcha'] && $user->isAbleToCheckin()}
                                        {include file='captcha/div.tpl'}
                                    {/if}
                                    <div class="card-action">
                                        <div class="usercheck pull-left">
                                            {if $user->isAbleToCheckin()}
                                                <button id="check-in" class="btn btn-brand btn-flat btn-checkin"
                                                        hx-post="/user/checkin" hx-swap="none" hx-disabled-elt="this" hx-vals='js:{
                                                        {if $public_setting['enable_checkin_captcha']}
                                                            {include file='captcha/ajax.tpl'}
                                                        {/if}
                                                        }'>点我签到</button>
                                            {else}
                                                <button id="check-in" class="btn btn-brand btn-flat btn-checkin" disabled>今日已签到</button>
                                            {/if}
                                        </div>
                                    </div>
                                </div>
                            {/if}
                        </div>
                    </div>
                    <div class="card home-announcement">
                        <div class="card-main">
                            <div class="card-inner margin-bottom-no">
                                <p class="card-heading"><i class="icon icon-md">notifications_active</i> 公告栏</p>
                                {if $ann !== null}
                                    <div class="card-body rich-text">{$ann->content nofilter}</div>
                                    <p class="text-black-hint">{$ann->date}</p>
                                    <p><strong><a href="/user/announcement">查看所有公告</a></strong></p>
                                {else}
                                    <p>暂无公告</p>
                                {/if}
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xx-12 col-sm-7">
                    <div class="card quickadd">
                        <div class="card-main">
                            <div class="card-inner">
                                <p class="card-heading"><i class="icon icon-md">phonelink</i> 快速使用</p>
                                {if $node_choice->isShown()}
                                    {include file='user/node_choice.tpl'}
                                {/if}
                                {if ! $node_choice->isEmpty()}
                                {$platform_icons = ['Windows' => 'desktop_windows', 'macOS' => 'laptop_mac', 'iOS' => 'phone_iphone', 'Android' => 'android', 'Linux' => 'devices_other']}
                                <nav class="tab-nav margin-top-no">
                                    <ul class="nav nav-list">
                                        <li class="active">
                                            <a data-toggle="tab" href="#sub_center_general"><i class="icon icon-lg">star</i>&nbsp;General</a>
                                        </li>
                                        {if $public_setting['display_clients']|default:true}
                                        {foreach $clientData as $platform => $clients}
                                            <li>
                                                <a data-toggle="tab" href="#sub_center_{$platform}" data-platform="{$platform}"><i class="icon icon-lg">{$platform_icons[$platform]|default:'devices'}</i>&nbsp;{$platform}</a>
                                            </li>
                                        {/foreach}
                                        {/if}
                                    </ul>
                                </nav>
                                <div class="tab-content">
                                    <div class="tab-pane fade active in" id="sub_center_general">
                                        <p>
                                            <span class="icon icon-lg text-white">filter_1</span> 通用订阅，适用于所有客户端：
                                            <button type="button" class="copy btn-dl" data-clipboard-text="{$UniversalSub}{$only}"><i class="material-icons icon-sm">send</i> 拷贝订阅链接</button>
                                        </p>
                                        <hr>
                                        <p><span class="icon icon-lg text-white">filter_2</span> 指定格式的订阅：</p>
                                        <p>
                                            {function name=sub_format format='' title=''}
                                                <button type="button" class="copy btn-dl" data-clipboard-text="{$UniversalSub}/{$format}{$only}"><i class="material-icons icon-sm">send</i> {$title}</button>
                                            {/function}
                                            {sub_format format='clash' title='Clash'}
                                            {sub_format format='singbox' title='sing-box'}
                                            {sub_format format='surge' title='Surge'}
                                            {sub_format format='surfboard' title='Surfboard'}
                                            {sub_format format='quantumultx' title='Quantumult X'}
                                            {sub_format format='loon' title='Loon'}
                                            {if $public_setting['enable_ss_sub']}
                                                {sub_format format='sip008' title='SIP008'}
                                                {sub_format format='ss' title='Shadowsocks'}
                                            {/if}
                                            {if $public_setting['enable_v2_sub']}
                                                {sub_format format='v2ray' title='V2Ray'}
                                            {/if}
                                            {if $public_setting['enable_trojan_sub']}
                                                {sub_format format='trojan' title='Trojan'}
                                            {/if}
                                        </p>
                                        <hr>
                                        <p><span class="icon icon-lg text-white">filter_3</span> 连接信息：</p>
                                        <p>端口：<code>{$user->port}</code></p>
                                        <p>连接密码：<code class="spoiler" tabindex="0">{$user->passwd}</code></p>
                                        <p>UUID：<code class="spoiler" tabindex="0">{$user->uuid}</code></p>
                                        <p>加密方式：<code>{$user->method}</code></p>
                                    </div>
                                    {if $public_setting['display_clients']|default:true}
                                    {foreach $clientData as $platform => $clients}
                                        <div class="tab-pane fade" id="sub_center_{$platform}">
                                            {foreach $clients as $client}
                                                {if ! $client@first}<hr>{/if}
                                                <p>
                                                    <span class="icon icon-lg text-white">filter_{if $client@iteration > 9}9_plus{else}{$client@iteration}{/if}</span>
                                                    {$client['name']} - [ {$client['description']} ]：
                                                </p>
                                                {if $client['downloadUrl'] !== ''}
                                                    <p>
                                                        应用下载：
                                                        <a class="btn-dl" href="{$client['downloadUrl']}"{if $client['isAppStore']} target="_blank" rel="noopener"{/if}><i class="material-icons icon-sm">cloud_download</i> {if $client['isAppStore']}App Store{else}点击下载{/if}</a>
                                                    </p>
                                                {/if}
                                                <p>
                                                    使用方式：
                                                    <button type="button" class="copy btn-dl" data-clipboard-text="{$UniversalSub}/{$client['format']}{$only}"><i class="material-icons icon-sm">send</i> 拷贝订阅链接</button>
                                                    <a class="btn-dl" href="{$client['importUrl']}"><i class="material-icons icon-sm">send</i> 一键添加订阅</a>
                                                </p>
                                            {/foreach}
                                        </div>
                                    {/foreach}
                                    {/if}
                                </div>
                                {/if}
                            </div>
                        </div>
                    </div>
                    {if $public_setting['traffic_log']}
                        <div class="card">
                            <div class="card-main">
                                <div class="card-inner">
                                    <p class="card-heading"><i class="icon icon-md">equalizer</i> 每小时用量（MB）</p>
                                    <div id="traffic-log"></div>
                                </div>
                            </div>
                        </div>
                    {/if}
                </div>
            </div>
        </section>
    </div>
</main>

{if $public_setting['enable_checkin_captcha'] && $user->isAbleToCheckin()}
    {include file='captcha/js.tpl'}
{/if}

{include file='user/footer.tpl'}

{if $public_setting['traffic_log']}
    <script>
        (function (values) {
            drawBarChart(document.getElementById('traffic-log'), values.map((_, hour) => String(hour).padStart(2, '0')), values, 'MB');
        })({$traffic_logs|js nofilter});
    </script>
{/if}
