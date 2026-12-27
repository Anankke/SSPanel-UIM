{include file='admin/header.tpl'}

<link href="/theme/material/js/jsoneditor/jsoneditor.min.css" rel="stylesheet">

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">{$title}</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">基础信息</p>
                        <div class="form-group form-group-label">
                            <label class="floating-label required" for="name">名称</label>
                            <input class="form-control maxwidth-edit" id="name" type="text"
                                   value="{$node->name|default:''}" required>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label required" for="server">连接地址</label>
                            <input class="form-control maxwidth-edit" id="server" type="text"
                                   value="{$node->server|default:''}" required>
                        </div>
                        {if $method === 'PUT' || ! $resolve_node_ip}
                            <div class="form-group form-group-label">
                                <label class="floating-label" for="ipv4">IPv4 地址</label>
                                <input class="form-control maxwidth-edit" id="ipv4" type="text"
                                       value="{$node->ipv4|default:''}"{if $resolve_node_ip} readonly{/if}>
                            </div>
                            <div class="form-group form-group-label">
                                <label class="floating-label" for="ipv6">IPv6 地址</label>
                                <input class="form-control maxwidth-edit" id="ipv6" type="text"
                                       value="{$node->ipv6|default:''}"{if $resolve_node_ip} readonly{/if}>
                            </div>
                        {/if}
                        <div class="form-group form-group-label">
                            <label class="floating-label required" for="traffic_rate">流量倍率</label>
                            <input class="form-control maxwidth-edit" id="traffic_rate" type="text"
                                   value="{$node->traffic_rate|default:''}" required>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="sort">接入类型</label>
                            <select class="form-control maxwidth-edit" id="sort">
                                {foreach [14 => 'Trojan', 15 => 'Hysteria 2', 16 => 'AnyTLS', 17 => 'Mieru', 11 => 'Vmess', 2 => 'TUIC', 1 => 'Shadowsocks（单端口）', 0 => 'Shadowsocks'] as $sort => $sort_name}
                                    <option value="{$sort}"{if $method === 'PUT' && $node->sort === $sort} selected{/if}>{$sort_name}</option>
                                {/foreach}
                            </select>
                            <p class="form-control-guide" id="sort-note"><i class="material-icons">info</i><span></span></p>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="parent_id">落地节点</label>
                            <select class="form-control maxwidth-edit" id="parent_id">
                                <option value="0">无</option>
                                {foreach $landings as $landing}
                                    <option value="{$landing->id}"{if $method === 'PUT' && $node->parent_id === $landing->id} selected{/if}>#{$landing->id} {$landing->name}</option>
                                {/foreach}
                            </select>
                            <p class="form-control-guide"><i class="material-icons">info</i>只有中转入口才选，它的流量由落地节点上报，按落地节点的倍率计费</p>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="type">状态</label>
                            <select class="form-control maxwidth-edit" id="type">
                                {foreach [1 => '显示', 0 => '不显示', 2 => '停用'] as $type => $type_name}
                                    <option value="{$type}"{if $method === 'PUT' && $node->type === $type} selected{/if}>{$type_name}</option>
                                {/foreach}
                            </select>
                            <p class="form-control-guide"><i class="material-icons">info</i>不显示：用户页和订阅里没有它，已经拿到配置的人照样能连，流量照记。停用：不给任何人用，节点机上的程序停不停由你定；一两分钟后就连不上，还没断开的连接用掉的流量照记。InazumaV 版 V2bX 停用时会崩溃退出，恢复后要自己重新启动它。</p>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">自定义配置</p>
                        <div class="json-editor" id="custom_config"></div>
                        <p class="form-control-guide"><i class="material-icons">info</i>请参考 <a href="https://docs.sspanel.io/docs/configuration/nodes" target="_blank" rel="noopener">节点自定义配置文档</a></p>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">动态倍率</p>
                        <div class="form-group form-group-label">
                            <div class="checkbox switch">
                                <label for="is_dynamic_rate">
                                    <input class="access-hide" id="is_dynamic_rate" type="checkbox"{if $method === 'PUT' && $node->is_dynamic_rate} checked{/if}><span class="switch-toggle"></span>启用动态流量倍率
                                </label>
                            </div>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="dynamic_rate_type">动态流量倍率计算方式</label>
                            <select class="form-control maxwidth-edit" id="dynamic_rate_type">
                                <option value="0">Logistic</option>
                                <option value="1"{if $method === 'PUT' && $node->dynamic_rate_type === 1} selected{/if}>Linear</option>
                                <option value="2"{if $method === 'PUT' && $node->dynamic_rate_type === 2} selected{/if}>按时段</option>
                            </select>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="max_rate">最大倍率</label>
                            <input class="form-control maxwidth-edit" id="max_rate" type="text"
                                   value="{$node->max_rate|default:''}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="max_rate_time">最大倍率时间（时）</label>
                            <input class="form-control maxwidth-edit" id="max_rate_time" type="text"
                                   value="{$node->max_rate_time|default:''}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="min_rate">最小倍率</label>
                            <input class="form-control maxwidth-edit" id="min_rate" type="text"
                                   value="{$node->min_rate|default:''}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="min_rate_time">最小倍率时间（时）</label>
                            <input class="form-control maxwidth-edit" id="min_rate_time" type="text"
                                   value="{$node->min_rate_time|default:''}">
                            <p class="form-control-guide"><i class="material-icons">info</i>最大倍率时间必须大于最小倍率时间，否则将不会生效</p>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="rate_ranges">时段</label>
                            <textarea class="form-control maxwidth-edit" id="rate_ranges" rows="3">{$node->rate_ranges|default:''}</textarea>
                            <p class="form-control-guide"><i class="material-icons">info</i>每行写起点、终点和倍率，例如 19:00-23:59 2。选了按时段才用：两头都算在内，先写的先算，不在任何一段里的时间用流量倍率；跨零点的拆成两段写</p>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">其他信息</p>
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="display_order">次序（小的在前）</label>
                            <input class="form-control maxwidth-edit" id="display_order" type="number"
                                   value="{$node->display_order|default:0}">
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label required" for="node_class">等级</label>
                            <input class="form-control maxwidth-edit" id="node_class" type="text"
                                   value="{$node->node_class|default:''}" required>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label required" for="node_group">组别</label>
                            <input class="form-control maxwidth-edit" id="node_group" type="text"
                                   value="{$node->node_group|default:''}" required>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <p class="card-heading">流量设置</p>
                        {if $method === 'PUT'}
                            <div class="form-group form-group-label">
                                <label class="floating-label" for="node_bandwidth">已用流量</label>
                                <input class="form-control maxwidth-edit" id="node_bandwidth" type="text"
                                       value="{$node->node_bandwidth}" readonly>
                            </div>
                            <button class="btn btn-red" id="reset-bandwidth" type="button">重置</button>
                        {/if}
                        <div class="form-group form-group-label">
                            <label class="floating-label required" for="node_bandwidth_limit">可用流量（GB）</label>
                            <input class="form-control maxwidth-edit" id="node_bandwidth_limit" type="text"
                                   value="{$node->node_bandwidth_limit|default:''}" required>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label required" for="bandwidthlimit_resetday">流量重置日</label>
                            <input class="form-control maxwidth-edit" id="bandwidthlimit_resetday" type="text"
                                   value="{$node->bandwidthlimit_resetday|default:''}" required>
                        </div>
                        <div class="form-group form-group-label">
                            <label class="floating-label required" for="node_speedlimit">速率限制（Mbps）</label>
                            <input class="form-control maxwidth-edit" id="node_speedlimit" type="text"
                                   value="{$node->node_speedlimit|default:''}" required>
                        </div>
                    </div>
                </div>
            </div>
            {if $method === 'PUT'}
                <div class="card">
                    <div class="card-main">
                        <div class="card-inner">
                            <p class="card-heading">高级选项</p>
                            <div class="form-group form-group-label">
                                <label class="floating-label" for="password">节点通讯密钥</label>
                                <input class="form-control maxwidth-edit" id="password" type="text"
                                       value="{$node->password}" readonly>
                                <p class="form-control-guide"><i class="material-icons">info</i>节点后端连接面板用 .config.php 里的 muKey，或 php xcat NodeCredential 签发的密钥，不用这一项</p>
                            </div>
                            <button class="btn btn-red" id="reset-password" type="button">重置</button>
                            <button class="copy btn btn-brand" id="copy-password" type="button"
                                    data-clipboard-text="{$node->password}">复制</button>
                        </div>
                    </div>
                </div>
            {/if}
            <div class="card">
                <div class="card-main">
                    <div class="card-inner">
                        <button class="btn btn-block btn-brand" id="{$button_id}" type="button">保存</button>
                    </div>
                </div>
            </div>
        </section>
    </div>
</main>

{include file='admin/footer.tpl'}

<script src="/theme/material/js/jsoneditor/jsoneditor.min.js"></script>
<script src="/assets/js/node.js"></script>
<script>
    const editor = new JSONEditor(document.getElementById('custom_config'), { modes: ['code', 'tree'] });
    editor.set({if $method === 'PUT'}{$node->custom_config|js nofilter}{else}{}{/if});

    followNodeType(editor);

    {if $method === 'PUT'}
    async function reloadValue(id) {
        const response = await fetch(location.href);
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');

        setValue(id, page.getElementById(id).value);
    }

    document.getElementById('reset-bandwidth').addEventListener('click', function () {
        confirmNotice('确定把这个节点的已用流量清零？', () => request('POST', '{$url}/reset_bandwidth', {}, () => reloadValue('node_bandwidth')));
    });

    document.getElementById('reset-password').addEventListener('click', function () {
        confirmNotice('确定重置这个节点的通讯密钥？重置后找不回原来的。', () => request('POST', '{$url}/reset_password', {}, function (result) {
            setValue('password', result.password);
            document.getElementById('copy-password').dataset.clipboardText = result.password;
        }));
    });
    {/if}

    document.getElementById('{$button_id}').addEventListener('click', function () {
        if (document.querySelector('input[required]:invalid')) {
            showResult(false, '请填写所有必要栏位');
            return;
        }

        let custom_config;

        try {
            custom_config = JSON.stringify(editor.get());
        } catch (e) {
            showResult(false, '自定义配置不是有效的 JSON');
            return;
        }

        request('{$method}', '{$url}', {
            {foreach $update_field as $key}
            {$key}: document.getElementById('{$key}')?.value,
            {/foreach}
            is_dynamic_rate: document.getElementById('is_dynamic_rate').checked,
            custom_config: custom_config
        }, () => setTimeout(() => location.href = document.referrer, {$config['jump_delay']}));
    });
</script>
