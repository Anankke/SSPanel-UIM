{include file='admin/setting/header.tpl' title='其他设置' tabs=[
    'display' => '功能显示',
    'log' => '用户日志',
    'checkin' => '签到',
    'node' => '节点',
    'client' => '第三方客户端'
]}

<div class="tab-pane fade active in" id="display">
    {include file='admin/setting/select.tpl' id='display_detect_log' label='显示用户审计记录'}
    {include file='admin/setting/select.tpl' id='display_clients' label='显示客户端'}
    {include file='admin/setting/select.tpl' id='display_docs' label='显示文档'}
    {include file='admin/setting/select.tpl' id='display_docs_only_for_paid_user' label='文档仅付费用户可见'}
</div>

<div class="tab-pane fade" id="log">
    {include file='admin/setting/select.tpl' id='traffic_log' label='启用每小时使用流量日志'}
    {include file='admin/setting/input.tpl' id='traffic_log_retention_days' label='流量日志保留天数'}
    {include file='admin/setting/select.tpl' id='subscribe_log' label='启用订阅日志'}
    {include file='admin/setting/input.tpl' id='subscribe_log_retention_days' label='订阅日志保留天数'}
    {include file='admin/setting/select.tpl' id='notify_new_subscribe' label='通知用户新IP订阅'}
    {include file='admin/setting/select.tpl' id='login_log' label='启用登录日志'}
    {include file='admin/setting/select.tpl' id='notify_new_login' label='通知用户新IP登录'}
</div>

<div class="tab-pane fade" id="checkin">
    {include file='admin/setting/select.tpl' id='enable_checkin' label='启用签到'}
    {include file='admin/setting/input.tpl' id='checkin_min' label='签到最少流量（MB）'}
    {include file='admin/setting/input.tpl' id='checkin_max' label='签到最多流量（MB）'}
</div>

<div class="tab-pane fade" id="node">
    {include file='admin/setting/select.tpl' id='free_node_access' label='等级到期的 0 级用户可使用 0 级节点'}
    {include file='admin/setting/select.tpl' id='resolve_node_ip' label='由连接地址解析节点 IP' guide='关闭后，在节点编辑页填写机器的真实地址。连接地址指向中转机的节点需要关闭，否则开启节点 IP 校验（checkNodeIp）时，节点的请求会被拒绝。'}
</div>

<div class="tab-pane fade" id="client">
    {include file='admin/setting/select.tpl' id='enable_v2board_api' label='V2Board 用户接口' guide='开启后，为 V2Board、Xboard 做的客户端和主题把面板地址填成本站就能注册、登录、看订阅、下单付款。从这里登录和注册不经过验证码，开了二步认证的账号只能在网页登录，PayPal 只能在网页付。'}
</div>

{include file='admin/setting/footer.tpl' url='/admin/setting/feature'}
