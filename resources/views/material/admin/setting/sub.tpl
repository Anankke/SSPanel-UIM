{include file='admin/setting/header.tpl' title='订阅设置' tabs=[
    'sub' => '订阅设置'
]}

<div class="tab-pane fade active in" id="sub">
    {include file='admin/setting/select.tpl' id='enable_ss_sub' label='Enable Shadowsocks Subscription'}
    {include file='admin/setting/select.tpl' id='enable_v2_sub' label='Enable Vmess Subscription'}
    {include file='admin/setting/select.tpl' id='enable_trojan_sub' label='Enable Trojan Subscription'}
    {include file='admin/setting/select.tpl' id='enable_forced_replacement' label='修改账户登录密码时重置订阅地址'}
    {include file='admin/setting/input.tpl' id='subscribe_update_interval' label='客户端自动更新订阅的间隔（小时）'}
    {include file='admin/setting/input.tpl' id='subscribe_daily_rate' label='用户中心「日常」的最高倍率' guide='填 3，用户就能只订阅 3 倍以内的节点；留空不显示。'}
    {include file='admin/setting/input.tpl' id='subscribe_tags' label='用户挑节点用的标签' guide='写成 native=原生,unlock=全解锁：左边进订阅链接，字母开头，只用字母、数字和下划线，不能是两个大写字母；右边是节点名字里的字。'}
</div>

{include file='admin/setting/footer.tpl' url='/admin/setting/sub'}
