{include file='admin/header.tpl'}

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title">其他设置</span>
                    </h2>
                    <div class="page-pretitle my-3">
                        <span class="home-subtitle">设置站点的其他设置</span>
                    </div>
                </div>
                <div class="col-auto ms-auto d-print-none">
                    <div class="btn-list">
                        <a id="save-setting" href="#" class="btn btn-primary">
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
                <div class="col-md-12">
                    <div class="card">
                        <div class="card-header">
                            <ul class="nav nav-tabs card-header-tabs" data-bs-toggle="tabs">
                                <li class="nav-item">
                                    <a href="#display" class="nav-link active" data-bs-toggle="tab">功能显示</a>
                                </li>
                                <li class="nav-item">
                                    <a href="#log" class="nav-link" data-bs-toggle="tab">用户日志</a>
                                </li>
                                <li class="nav-item">
                                    <a href="#checkin" class="nav-link" data-bs-toggle="tab">签到</a>
                                </li>
                                <li class="nav-item">
                                    <a href="#node" class="nav-link" data-bs-toggle="tab">节点</a>
                                </li>
                                <li class="nav-item">
                                    <a href="#client" class="nav-link" data-bs-toggle="tab">第三方客户端</a>
                                </li>
                            </ul>
                        </div>
                        <div class="card-body">
                            <div class="tab-content">
                                <div class="tab-pane active show" id="display">
                                    <div class="card-body">
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">显示用户审计记录</label>
                                            <div class="col">
                                                <select id="display_detect_log" class="col form-select"
                                                        value="{$settings['display_detect_log']}">
                                                    <option value="0"
                                                            {if ! $settings['display_detect_log']}selected{/if}>关闭
                                                    </option>
                                                    <option value="1" {if $settings['display_detect_log']}selected{/if}>
                                                        开启
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">显示客户端</label>
                                            <div class="col">
                                                <select id="display_clients" class="col form-select"
                                                        value="{$settings['display_clients']}">
                                                    <option value="0" {if ! $settings['display_clients']}selected{/if}>
                                                        关闭
                                                    </option>
                                                    <option value="1" {if $settings['display_clients']}selected{/if}>开启
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">显示文档</label>
                                            <div class="col">
                                                <select id="display_docs" class="col form-select"
                                                        value="{$settings['display_docs']}">
                                                    <option value="0" {if ! $settings['display_docs']}selected{/if}>
                                                        关闭
                                                    </option>
                                                    <option value="1" {if $settings['display_docs']}selected{/if}>开启
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">文档仅付费用户可见</label>
                                            <div class="col">
                                                <select id="display_docs_only_for_paid_user" class="col form-select"
                                                        value="{$settings['display_docs_only_for_paid_user']}">
                                                    <option value="0"
                                                            {if ! $settings['display_docs_only_for_paid_user']}selected{/if}>
                                                        关闭
                                                    </option>
                                                    <option value="1"
                                                            {if $settings['display_docs_only_for_paid_user']}selected{/if}>
                                                        开启
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="tab-pane" id="log">
                                    <div class="card-body">
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">启用每小时使用流量日志</label>
                                            <div class="col">
                                                <select id="traffic_log" class="col form-select"
                                                        value="{$settings['traffic_log']}">
                                                    <option value="0" {if ! $settings['traffic_log']}selected{/if}>
                                                        关闭
                                                    </option>
                                                    <option value="1" {if $settings['traffic_log']}selected{/if}>开启
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">流量日志保留天数</label>
                                            <div class="col">
                                                <input id="traffic_log_retention_days" type="text" class="form-control"
                                                       value="{$settings['traffic_log_retention_days']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">启用订阅日志</label>
                                            <div class="col">
                                                <select id="subscribe_log" class="col form-select"
                                                        value="{$settings['subscribe_log']}">
                                                    <option value="0" {if ! $settings['subscribe_log']}selected{/if}>
                                                        关闭
                                                    </option>
                                                    <option value="1" {if $settings['subscribe_log']}selected{/if}>
                                                        开启
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">订阅日志保留天数</label>
                                            <div class="col">
                                                <input id="subscribe_log_retention_days" type="text"
                                                       class="form-control"
                                                       value="{$settings['subscribe_log_retention_days']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">通知用户新IP订阅</label>
                                            <div class="col">
                                                <select id="notify_new_subscribe" class="col form-select"
                                                        value="{$settings['notify_new_subscribe']}">
                                                    <option value="0"
                                                            {if ! $settings['notify_new_subscribe']}selected{/if}>关闭
                                                    </option>
                                                    <option value="1"
                                                            {if $settings['notify_new_subscribe']}selected{/if}>开启
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">启用登录日志</label>
                                            <div class="col">
                                                <select id="login_log" class="col form-select"
                                                        value="{$settings['login_log']}">
                                                    <option value="0" {if ! $settings['login_log']}selected{/if}>关闭
                                                    </option>
                                                    <option value="1" {if $settings['login_log']}selected{/if}>开启
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">通知用户新IP登录</label>
                                            <div class="col">
                                                <select id="notify_new_login" class="col form-select"
                                                        value="{$settings['notify_new_login']}">
                                                    <option value="0" {if ! $settings['notify_new_login']}selected{/if}>
                                                        关闭
                                                    </option>
                                                    <option value="1" {if $settings['notify_new_login']}selected{/if}>
                                                        开启
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="tab-pane" id="checkin">
                                    <div class="card-body">
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">启用签到</label>
                                            <div class="col">
                                                <select id="enable_checkin" class="col form-select"
                                                        value="{$settings['enable_checkin']}">
                                                    <option value="0" {if ! $settings['enable_checkin']}selected{/if}>
                                                        关闭
                                                    </option>
                                                    <option value="1" {if $settings['enable_checkin']}selected{/if}>开启
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">签到最少流量（MB）</label>
                                            <div class="col">
                                                <input id="checkin_min" type="text" class="form-control"
                                                       value="{$settings['checkin_min']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">签到最多流量（MB）</label>
                                            <div class="col">
                                                <input id="checkin_max" type="text"
                                                       class="form-control"
                                                       value="{$settings['checkin_max']}">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="tab-pane" id="node">
                                    <div class="card-body">
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">等级到期的 0 级用户可使用 0 级节点</label>
                                            <div class="col">
                                                <select id="free_node_access" class="col form-select"
                                                        value="{$settings['free_node_access']}">
                                                    <option value="0" {if ! $settings['free_node_access']}selected{/if}>
                                                        关闭
                                                    </option>
                                                    <option value="1" {if $settings['free_node_access']}selected{/if}>开启
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">由连接地址解析节点 IP</label>
                                            <div class="col">
                                                <select id="resolve_node_ip" class="col form-select"
                                                        value="{$settings['resolve_node_ip']}">
                                                    <option value="0" {if ! $settings['resolve_node_ip']}selected{/if}>
                                                        关闭
                                                    </option>
                                                    <option value="1" {if $settings['resolve_node_ip']}selected{/if}>开启
                                                    </option>
                                                </select>
                                                <small class="form-hint">
                                                    开启时，节点的 IPv4 和 IPv6 地址由连接地址解析得出。关闭后，在节点编辑页填写机器的真实地址。连接地址指向中转机的节点需要关闭，否则开启节点 IP 校验（checkNodeIp）时，节点的请求会被拒绝。
                                                </small>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="tab-pane" id="client">
                                    <div class="card-body">
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">V2Board 用户接口</label>
                                            <div class="col">
                                                <select id="enable_v2board_api" class="col form-select"
                                                        value="{$settings['enable_v2board_api']}">
                                                    <option value="0" {if ! $settings['enable_v2board_api']}selected{/if}>
                                                        关闭
                                                    </option>
                                                    <option value="1" {if $settings['enable_v2board_api']}selected{/if}>开启
                                                    </option>
                                                </select>
                                                <small class="form-hint">
                                                    开启后，为 V2Board、Xboard 做的客户端和主题把面板地址填成本站就能注册、登录、看订阅、下单付款。从这里登录和注册不经过验证码，开了二步认证的账号只能在网页登录，PayPal 只能在网页付。
                                                </small>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <script>
            $("#save-setting").click(function () {
                $.ajax({
                    url: '/admin/setting/feature',
                    type: 'POST',
                    dataType: "json",
                    data: {
                        {foreach $update_field as $key}
                        {$key}: $('#{$key}').val(),
                        {/foreach}
                    },
                    success: function (data) {
                        if (data.ret === 1) {
                            $('#success-message').text(data.msg);
                            successDialog.show();
                        } else {
                            $('#fail-message').text(data.msg);
                            failDialog.show();
                        }
                    }
                })
            });
        </script>

        {include file='admin/footer.tpl'}
