{include file='admin/setting/header.tpl' title='定时任务设置' tabs=[
    'daily_job' => '每日任务',
    'finance_mail' => '财务报告',
    'detect' => '审计任务',
    'inactive' => '闲置账号检测'
]}

<div class="tab-pane fade active in" id="daily_job">
    {include file='admin/setting/input.tpl' id='daily_job_hour' label='每日任务执行时间(小时)'}
    {include file='admin/setting/input.tpl' id='daily_job_minute' label='每日任务执行时间(分钟)'}
</div>

<div class="tab-pane fade" id="finance_mail">
    {include file='admin/setting/select.tpl' id='enable_daily_finance_mail' label='是否启用每日财务报告'}
    {include file='admin/setting/select.tpl' id='enable_weekly_finance_mail' label='是否启用每周财务报告'}
    {include file='admin/setting/select.tpl' id='enable_monthly_finance_mail' label='是否启用每月财务报告'}
</div>

<div class="tab-pane fade" id="detect">
    {include file='admin/setting/select.tpl' id='enable_detect_gfw' label='是否启用节点被墙检测'}
    {include file='admin/setting/select.tpl' id='enable_detect_ban' label='是否启用审计封禁'}
</div>

<div class="tab-pane fade" id="inactive">
    {include file='admin/setting/select.tpl' id='enable_detect_inactive_user' label='是否启用闲置账号检测'}
    {include file='admin/setting/input.tpl' id='detect_inactive_user_checkin_days' label='未签到时长(天)'}
    {include file='admin/setting/input.tpl' id='detect_inactive_user_login_days' label='未登录时长(天)'}
    {include file='admin/setting/input.tpl' id='detect_inactive_user_use_days' label='未使用时长(天)'}
    {include file='admin/setting/select.tpl' id='remove_inactive_user_link_and_invite' label='是否启用移除闲置账号订阅链接与邀请码'}
</div>

{include file='admin/setting/footer.tpl' url='/admin/setting/cron'}
