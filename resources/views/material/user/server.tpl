{include file='user/header.tpl'}

{$online_icons = [1 => 'cloud_queue', 0 => 'wifi_off', -1 => 'flash_off']}
{$online_classes = [1 => 'nodeonline', 0 => 'nodeunset', -1 => 'nodeoffline']}

{function name=server_state server=[]}{if $server['online'] === 1}可用{elseif $server['online'] === 0}未上线{else}已离线{/if} / {$server['sort']}{if $server['connection_type'] !== 0} / IPv6{/if}{if $user->class < $server['class']} / <a href="/user/product">等级不足</a>{/if}{/function}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">节点列表</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p>关于倍率：3x 倍率即为使用 1G 流量结算为 3G 流量，以此类推，请在使用节点时注意倍率标注。</p>
                    </div>
                </div>
            </div>
            <div class="nodelist" data-views="server">
                <div class="view-switch">
                    <button type="button" data-view="cards" aria-label="卡片"><i class="material-icons">apps</i></button>
                    <button type="button" data-view="table" aria-label="列表"><i class="material-icons">dehaze</i></button>
                </div>
                <div data-view-pane="cards">
                    {$class = null}
                    {foreach $servers as $server}
                        {if $server['class'] !== $class}
                            {$class = $server['class']}
                            {if ! $server@first}</div>{/if}
                            <div class="nodetitle">
                                <a data-toggle="collapse" href="#cardgroup{$server@index}" aria-expanded="true">
                                    <span>{if $class === 0}普通{else}VIP {$class} {/if}用户节点</span>
                                    <i class="material-icons">expand_more</i>
                                </a>
                            </div>
                            <div class="card-row collapse in" id="cardgroup{$server@index}">
                        {/if}
                        <div class="node-card node-flex">
                            <div class="nodemain">
                                <div class="nodehead node-flex">
                                    <div class="nodename">{$server['name']}</div>
                                </div>
                                <div class="nodemiddle node-flex">
                                    <div class="onlinemember node-flex">
                                        <i class="material-icons node-icon">flight_takeoff</i>
                                        <span>{$server['online_user']}</span>
                                    </div>
                                    <div class="nodetype">{server_state server=$server}</div>
                                </div>
                                <div class="nodeinfo node-flex">
                                    <div class="nodetraffic node-flex">
                                        <i class="material-icons node-icon">equalizer</i>
                                        <span>{$server['node_bandwidth']}/{$server['node_bandwidth_limit']}</span>
                                    </div>
                                    <div class="nodecheck node-flex">
                                        <i class="material-icons node-icon">network_check</i>
                                        <span>{if $server['is_dynamic_rate']}动态倍率{else}x{$server['traffic_rate']}{/if}</span>
                                    </div>
                                </div>
                            </div>
                            <div class="nodestatus">
                                <div class="{$online_classes[$server['online']]|default:'nodeoffline'}">
                                    <i class="material-icons">{$online_icons[$server['online']]|default:'flash_off'}</i>
                                </div>
                            </div>
                        </div>
                        {if $server@last}</div>{/if}
                    {/foreach}
                </div>
                <div class="card" data-view-pane="table" hidden>
                    <div class="card-main">
                        <div class="card-inner margin-bottom-no">
                            <div class="tile-wrap">
                                {$class = null}
                                {foreach $servers as $server}
                                    {if $server['class'] !== $class}
                                        {$class = $server['class']}
                                        <p class="card-heading">{if $class === 0}普通{else}VIP {$class} {/if}用户节点</p>
                                    {/if}
                                    <div class="tile">
                                        <div class="tile-side pull-left">
                                            <div class="avatar avatar-sm {$online_classes[$server['online']]|default:'nodeoffline'}">
                                                <span class="material-icons">{$online_icons[$server['online']]|default:'flash_off'}</span>
                                            </div>
                                        </div>
                                        <div class="tile-inner node-line">
                                            <strong>{$server['name']}</strong>
                                            <span><i class="icon icon-lg node-icon">flight_takeoff</i> {$server['online_user']}</span>
                                            <span><i class="icon icon-lg node-icon">equalizer</i> {$server['node_bandwidth']}/{$server['node_bandwidth_limit']}</span>
                                            <span><i class="icon icon-lg node-icon">network_check</i> {if $server['is_dynamic_rate']}动态倍率{else}{$server['traffic_rate']} 倍率{/if}</span>
                                            <span class="node-status">{server_state server=$server}</span>
                                        </div>
                                    </div>
                                {/foreach}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='user/footer.tpl'}
