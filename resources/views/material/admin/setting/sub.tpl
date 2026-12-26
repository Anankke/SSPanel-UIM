{include file='admin/setting/header.tpl' title='订阅设置' tabs=[
    'sub' => '订阅设置'
]}

<div class="tab-pane fade active in" id="sub">
    {include file='admin/setting/select.tpl' id='enable_ss_sub' label='Enable Shadowsocks Subscription'}
    {include file='admin/setting/select.tpl' id='enable_v2_sub' label='Enable Vmess Subscription'}
    {include file='admin/setting/select.tpl' id='enable_trojan_sub' label='Enable Trojan Subscription'}
    {include file='admin/setting/select.tpl' id='enable_forced_replacement' label='修改账户登录密码时重置订阅地址'}
    {include file='admin/setting/input.tpl' id='subscribe_update_interval' label='客户端自动更新订阅的间隔（小时）'}
</div>

{include file='admin/setting/footer.tpl' url='/admin/setting/sub'}
