{include file='admin/setting/header.tpl' title='邀请设置' tabs=[
    'invite' => '邀请奖励',
    'rebate' => '返利'
]}

<div class="tab-pane fade active in" id="invite">
    {include file='admin/setting/input.tpl' id='invite_min_class' label='邀请人至少几级（不够级的邀请不生效）'}
    {include file='admin/setting/input.tpl' id='invite_code_limit' label='每人最多建几条邀请链接' guide='只管新建，已经有的都照样有效；最少 1 条'}
    {include file='admin/setting/input.tpl' id='invite_reg_money_reward' label='被邀请者初始账户余额（元）'}
    {include file='admin/setting/input.tpl' id='invite_reg_traffic_reward' label='被邀请者注册时，邀请者流量奖励（GB）'}
    {include file='admin/setting/input.tpl' id='invite_pay_traffic_reward' label='被邀请者首次付款时，邀请者流量奖励（GB）'}
</div>

<div class="tab-pane fade" id="rebate">
    {include file='admin/setting/select.tpl' id='invite_mode' label='返利模式' options=[
        'reg_only' => '不返利',
        'reward' => '被邀请用户支付账单时返利'
    ]}
    {include file='admin/setting/select.tpl' id='invite_reward_mode' label='返利奖励模式' options=[
        'reward_count' => '限制返利次数',
        'reward_total' => '限制返利金额'
    ]}
    {include file='admin/setting/input.tpl' id='invite_reward_rate' label='返利比例' guide='10% 填 0.1'}
    {include file='admin/setting/input.tpl' id='invite_reward_count_limit' label='返利次数限制'}
    {include file='admin/setting/input.tpl' id='invite_reward_total_limit' label='返利金额限制'}
    {include file='admin/setting/input.tpl' id='withdraw_min' label='满多少元能提现' guide='0 为不能，返利直接进余额'}
    <div class="form-group form-group-label">
        <label class="floating-label" for="withdraw_methods">提现方式，一行一种</label>
        <textarea class="form-control maxwidth-edit" id="withdraw_methods" rows="3">{$settings['withdraw_methods']}</textarea>
    </div>
</div>

{include file='admin/setting/footer.tpl' url='/admin/setting/ref'}
