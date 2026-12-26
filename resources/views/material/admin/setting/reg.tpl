{include file='admin/setting/header.tpl' title='注册设置' tabs=[
    'reg' => '注册设置',
    'default_value' => '默认值'
]}

<div class="tab-pane fade active in" id="reg">
    {include file='admin/setting/select.tpl' id='reg_mode' label='注册模式' options=[
        'close' => '关闭注册',
        'open' => '公开注册',
        'invite' => '仅限用户邀请注册'
    ]}
    {include file='admin/setting/select.tpl' id='reg_email_verify' label='邮箱验证'}
    {include file='admin/setting/select.tpl' id='reg_daily_report' label='默认接收每日用量邮件推送'}
</div>

<div class="tab-pane fade" id="default_value">
    {include file='admin/setting/input.tpl' id='random_group' label='注册时随机分配的分组' guide='多个分组用英文逗号分隔'}
    {include file='admin/setting/input.tpl' id='min_port' label='用户端口池最小值' guide='设为 0 时用户不会被分配端口'}
    {include file='admin/setting/input.tpl' id='max_port' label='用户端口池最大值' guide='设为 0 时用户不会被分配端口'}
    {include file='admin/setting/input.tpl' id='reg_traffic' label='注册时赠送的流量（GB）'}
    {include file='admin/setting/input.tpl' id='free_user_reset_day' label='免费用户的流量重置日' guide='设为 0 时不重置'}
    {include file='admin/setting/input.tpl' id='free_user_reset_bandwidth' label='需要重置的免费流量' guide='设为 0 时不重置'}
    {include file='admin/setting/input.tpl' id='reg_class' label='注册等级'}
    {include file='admin/setting/input.tpl' id='reg_class_time' label='注册等级过期时间（天）'}
    {include file='admin/setting/input.tpl' id='reg_method' label='默认加密'}
    {include file='admin/setting/input.tpl' id='reg_ip_limit' label='连接 IP 限制'}
    {include file='admin/setting/input.tpl' id='reg_speed_limit' label='使用速率限制'}
</div>

{include file='admin/setting/footer.tpl' url='/admin/setting/reg'}
