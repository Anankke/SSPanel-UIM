{include file='admin/header.tpl'}

<script src="//{$config['jsdelivr_url']}/npm/jsoneditor@v10/dist/jsoneditor.min.js"></script>
<script src="/assets/js/node.js"></script>
<link href="//{$config['jsdelivr_url']}/npm/jsoneditor@v10/dist/jsoneditor.min.css" rel="stylesheet" type="text/css">

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title">节点 #{$node->id}</span>
                    </h2>
                    <div class="page-pretitle my-3">
                        <span class="home-subtitle">编辑节点信息</span>
                    </div>
                </div>
                <div class="col-auto ms-auto d-print-none">
                    <div class="btn-list">
                        <a id="save-node" href="#" class="btn btn-primary">
                            <i class="icon ti ti-device-floppy"></i>
                            保存
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            <div class="row row-deck row-cards">
                <div class="col-md-6 col-sm-12">
                    <div class="card">
                        <div class="card-header card-header-light">
                            <h3 class="card-title">基础信息</h3>
                        </div>
                        <div class="card-body">
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">名称</label>
                                <div class="col">
                                    <input id="name" type="text" class="form-control" value="{$node->name}">
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">连接地址</label>
                                <div class="col">
                                    <input id="server" type="text" class="form-control" value="{$node->server}">
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">IPv4地址</label>
                                <div class="col">
                                    <input id="ipv4" type="text" class="form-control" value="{$node->ipv4}"
                                           {if $resolve_node_ip}disabled{/if}>
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">IPv6地址</label>
                                <div class="col">
                                    <input id="ipv6" type="text" class="form-control" value="{$node->ipv6}"
                                           {if $resolve_node_ip}disabled{/if}>
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">流量倍率</label>
                                <div class="col">
                                    <input id="traffic_rate" type="text" class="form-control"
                                           value="{$node->traffic_rate}">
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">接入类型</label>
                                <div class="col">
                                    <select id="sort" class="col form-select" value="{$node->sort}">
                                        <option value="14" {if $node->sort === 14}selected{/if}>Trojan</option>
                                        <option value="15" {if $node->sort === 15}selected{/if}>Hysteria 2</option>
                                        <option value="16" {if $node->sort === 16}selected{/if}>AnyTLS</option>
                                        <option value="17" {if $node->sort === 17}selected{/if}>Mieru</option>
                                        <option value="11" {if $node->sort === 11}selected{/if}>Vmess</option>
                                        <option value="2" {if $node->sort === 2}selected{/if}>TUIC</option>
                                        <option value="1" {if $node->sort === 1}selected{/if}>Shadowsocks（单端口）</option>
                                        <option value="0" {if $node->sort === 0}selected{/if}>Shadowsocks</option>
                                    </select>
                                </div>
                                <div id="sort-note" class="form-label col-form-label"><span></span></div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">落地节点</label>
                                <div class="col">
                                    <select id="parent_id" class="col form-select">
                                        <option value="0">无</option>
                                        {foreach $landings as $landing}
                                            <option value="{$landing->id}" {if $node->parent_id === $landing->id}selected{/if}>#{$landing->id} {$landing->name}</option>
                                        {/foreach}
                                    </select>
                                </div>
                                <label class="form-label col-form-label">
                                    只有中转入口才选，它的流量由落地节点上报，按落地节点的倍率计费
                                </label>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">自定义配置</label>
                                <div id="custom_config"></div>
                                <label class="form-label col-form-label">
                                    请参考
                                    <a href="https://docs.sspanel.io/docs/configuration/nodes" target="_blank">
                                        节点自定义配置文档
                                    </a>
                                    修改节点自定义配置
                                </label>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">状态</label>
                                <div class="col">
                                    <select id="type" class="col form-select">
                                        <option value="1" {if $node->type === 1}selected{/if}>显示</option>
                                        <option value="0" {if $node->type === 0}selected{/if}>不显示</option>
                                        <option value="2" {if $node->type === 2}selected{/if}>停用</option>
                                    </select>
                                </div>
                                <label class="form-label col-form-label">
                                    不显示：用户页和订阅里没有它，已经拿到配置的人照样能连，流量照记。停用：不给任何人用，节点机上的程序停不停由你定；一两分钟后就连不上，还没断开的连接用掉的流量照记。InazumaV 版 V2bX 停用时会崩溃退出，恢复后要自己重新启动它。
                                </label>
                            </div>
                            <div class="hr-text">
                                <span>动态倍率</span>
                            </div>
                            <div class="form-group mb-3 row">
                                <span class="col">启用动态流量倍率</span>
                                <span class="col-auto">
                                    <label class="form-check form-check-single form-switch">
                                        <input id="is_dynamic_rate" class="form-check-input" type="checkbox" {if $node->is_dynamic_rate}checked="" {/if}>
                                    </label>
                                </span>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">动态流量倍率计算方式</label>
                                <div class="col">
                                    <select id="dynamic_rate_type" class="col form-select" value="{$node->dynamic_rate_type}">
                                        <option value="0" {if $node->dynamic_rate_type === 0}selected{/if}>Logistic</option>
                                        <option value="1" {if $node->dynamic_rate_type === 1}selected{/if}>Linear</option>
                                        <option value="2" {if $node->dynamic_rate_type === 2}selected{/if}>按时段</option>
                                    </select>
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">最大倍率</label>
                                <div class="col">
                                    <input id="max_rate" type="text" class="form-control" value="{$node->max_rate}">
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">最大倍率时间（时）</label>
                                <div class="col">
                                    <input id="max_rate_time" type="text" class="form-control" value="{$node->max_rate_time}">
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">最小倍率</label>
                                <div class="col">
                                    <input id="min_rate" type="text" class="form-control" value="{$node->min_rate}">
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">最小倍率时间（时）</label>
                                <div class="col">
                                    <input id="min_rate_time" type="text" class="form-control" value="{$node->min_rate_time}">
                                </div>
                                <label class="form-label col-form-label">
                                    最大倍率时间必须大于最小倍率时间，否则将不会生效
                                </label>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">时段</label>
                                <div class="col">
                                    <textarea id="rate_ranges" class="form-control" rows="3" placeholder="19:00-23:59 2">{$node->rate_ranges}</textarea>
                                </div>
                                <label class="form-label col-form-label">
                                    每行写起点、终点和倍率，例如 19:00-23:59 2。选了按时段才用：两头都算在内，先写的先算，不在任何一段里的时间用流量倍率；跨零点的拆成两段写
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-6 col-sm-12">
                    <div class="card">
                        <div class="card-header card-header-light">
                            <h3 class="card-title">其他信息</h3>
                        </div>
                        <div class="card-body">
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">次序（小的在前）</label>
                                <div class="col">
                                    <input id="display_order" type="number" class="form-control" value="{$node->display_order}">
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">等级</label>
                                <div class="col">
                                    <input id="node_class" type="text" class="form-control" value="{$node->node_class}">
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">组别</label>
                                <div class="col">
                                    <input id="node_group" type="text" class="form-control" value="{$node->node_group}">
                                </div>
                            </div>
                            <div class="hr-text">
                                <span>流量设置</span>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">已用流量</label>
                                <div class="col">
                                    <input id="node_bandwidth" type="text" class="form-control"
                                           value="{$node->node_bandwidth}" disabled="">
                                </div>
                                <div class="col-auto">
                                    <button id="reset-bandwidth" class="btn btn-red">重置</button>
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">可用流量 (GB)</label>
                                <div class="col">
                                    <input id="node_bandwidth_limit" type="text" class="form-control"
                                           value="{$node->node_bandwidth_limit}">
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">流量重置日</label>
                                <div class="col">
                                    <input id="bandwidthlimit_resetday" type="text" class="form-control"
                                           value="{$node->bandwidthlimit_resetday}">
                                </div>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">速率限制 (Mbps)</label>
                                <div class="col">
                                    <input id="node_speedlimit" type="text" class="form-control"
                                           value="{$node->node_speedlimit}">
                                </div>
                            </div>
                            <div class="hr-text">
                                <span>高级选项</span>
                            </div>
                            <div class="form-group mb-3 row">
                                <label class="form-label col-3 col-form-label">节点通讯密钥</label>
                                <input type="text" class="form-control" id="password" value="{$node->password}"
                                       disabled="">
                                <div class="row my-3">
                                    <div class="col">
                                        <button id="reset-password" class="btn btn-red">重置</button>
                                        <button id="copy-password" class="copy btn btn-primary"
                                                data-clipboard-text="{$node->password}">
                                            复制
                                        </button>
                                    </div>
                                </div>
                                <label class="form-label col-form-label">
                                    节点后端连接面板用 .config.php 里的 muKey，或 php xcat NodeCredential 签发的密钥，不用这一项
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    let clipboard = new ClipboardJS('.copy');
    clipboard.on('success', function (e) {
        $('#success-message').text('已复制到剪切板');
        successDialog.show();
    });

    const container = document.getElementById('custom_config');
    let options = {
        modes: ['code', 'tree'],
    };
    const editor = new JSONEditor(container, options);
    editor.set({$node->custom_config|js nofilter})

    followNodeType(editor);

    $("#reset-bandwidth").click(function () {
        $('#notice-message').text('确定把这个节点的已用流量清零？');
        noticeDialog.show();
        $('#notice-confirm').off('click').on('click', function () {
            $.ajax({
                url: '/admin/node/{$node->id}/reset_bandwidth',
                type: 'POST',
                dataType: "json",
                success: function (data) {
                    if (data.ret === 1) {
                        $('#node_bandwidth').val('0B');
                        $('#success-message').text(data.msg);
                        successDialog.show();
                    } else {
                        $('#fail-message').text(data.msg);
                        failDialog.show();
                    }
                }
            })
        });
    });

    $("#reset-password").click(function () {
        $('#notice-message').text('确定重置这个节点的通讯密钥？重置后找不回原来的。');
        noticeDialog.show();
        $('#notice-confirm').off('click').on('click', function () {
            $.ajax({
                url: '/admin/node/{$node->id}/reset_password',
                type: 'POST',
                dataType: "json",
                success: function (data) {
                    if (data.ret === 1) {
                        $('#password').val(data.password);
                        $('#copy-password').attr('data-clipboard-text', data.password);
                        $('#success-message').text(data.msg);
                        successDialog.show();
                    } else {
                        $('#fail-message').text(data.msg);
                        failDialog.show();
                    }
                }
            })
        });
    });

    $("#save-node").click(function () {
        let custom_config;

        try {
            custom_config = JSON.stringify(editor.get());
        } catch (e) {
            $('#fail-message').text('自定义配置不是有效的 JSON');
            failDialog.show();
            return;
        }

        $.ajax({
            url: '/admin/node/{$node->id}',
            type: 'PUT',
            dataType: "json",
            data: {
                {foreach $update_field as $key}
                {$key}: $('#{$key}').val(),
                {/foreach}
                is_dynamic_rate: $("#is_dynamic_rate").is(":checked"),
                custom_config: custom_config,
            },
            success: function (data) {
                if (data.ret === 1) {
                    $('#success-message').text(data.msg);
                    successDialog.show();
                    window.setTimeout("location.href=top.document.referrer", {$config['jump_delay']});
                } else {
                    $('#fail-message').text(data.msg);
                    failDialog.show();
                }
            }
        })
    });
</script>

{include file='admin/footer.tpl'}
