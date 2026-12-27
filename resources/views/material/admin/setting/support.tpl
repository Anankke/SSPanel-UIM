{include file='admin/setting/header.tpl' title='客服设置' tabs=[
    'support' => '网页客服',
    'ticket' => '工单'
]}

<div class="tab-pane fade active in" id="support">
    {include file='admin/setting/select.tpl' id='live_chat' label='客服系统提供商' options=[
        'none' => 'None',
        'crisp' => 'Crisp',
        'livechat' => 'LiveChat'
    ]}
    {include file='admin/setting/input.tpl' id='crisp_id' label='Crisp ID'}
    {include file='admin/setting/input.tpl' id='livechat_license' label='LiveChat License'}
</div>

<div class="tab-pane fade" id="ticket">
    {include file='admin/setting/select.tpl' id='enable_ticket' label='启用工单系统'}
    {include file='admin/setting/select.tpl' id='mail_ticket' label='启用工单邮件提醒'}
    {include file='admin/setting/input.tpl' id='ticket_limit' label='用户工单配额（每月）'}
    {include file='admin/setting/input.tpl' id='ticket_auto_close_days' label='客服回复后几天没有下文就关闭工单（0 为不关闭）'}
</div>

{include file='admin/setting/footer.tpl' url='/admin/setting/support'}
