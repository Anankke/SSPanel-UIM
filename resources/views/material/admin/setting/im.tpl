{include file='admin/setting/header.tpl' title='IM 设置' tabs=[
    'notification' => 'Notification',
    'telegram' => 'Telegram Bot',
    'discord' => 'Discord Bot',
    'slack' => 'Slack Bot'
]}

{$settings['group_id_allowed_to_join'] = $settings['group_id_allowed_to_join']|join:','}

<div class="tab-pane fade active in" id="notification">
    {include file='admin/setting/select.tpl' id='im_bot_group_notify_add_node' label='Node Addition'}
    {include file='admin/setting/select.tpl' id='im_bot_group_notify_update_node' label='Node Update'}
    {include file='admin/setting/select.tpl' id='im_bot_group_notify_delete_node' label='Node Deletion'}
    {include file='admin/setting/select.tpl' id='im_bot_group_notify_node_gfwed' label='Node GFWed'}
    {include file='admin/setting/select.tpl' id='im_bot_group_notify_node_ungfwed' label='Node UnGFWed'}
    {include file='admin/setting/select.tpl' id='im_bot_group_notify_node_online' label='Node Online'}
    {include file='admin/setting/select.tpl' id='im_bot_group_notify_node_offline' label='Node Offline'}
    {include file='admin/setting/select.tpl' id='im_bot_group_notify_daily_job' label='Daily Job'}
    {include file='admin/setting/select.tpl' id='im_bot_group_notify_diary' label='System Diary'}
    {include file='admin/setting/select.tpl' id='im_bot_group_notify_ann_create' label='Announcement Creation'}
    {include file='admin/setting/select.tpl' id='im_bot_group_notify_ann_update' label='Announcement Update'}
</div>

<div class="tab-pane fade" id="telegram">
    {include file='admin/setting/input.tpl' id='telegram_token' label='Bot Token'}
    <div class="form-group">
        <button class="btn btn-brand" type="button"
                hx-post="/admin/setting/im/set_webhook/telegram" hx-swap="none" hx-disabled-elt="this"
                hx-vals='js:{ bot_token: document.getElementById("telegram_token").value }'>Set Webhook</button>
    </div>
    {include file='admin/setting/input.tpl' id='telegram_webhook_token' label='Webhook Token' disabled=true}
    <div class="form-group">
        <button class="btn btn-brand" type="button"
                hx-post="/admin/setting/im/reset_webhook_token/telegram" hx-swap="none" hx-disabled-elt="this">Reset Webhook Token</button>
    </div>
    {include file='admin/setting/input.tpl' id='telegram_bot' label='Bot Account Username' disabled=true}
    {include file='admin/setting/input.tpl' id='telegram_chatid' label='Group ID'}
    {if $telegram_group !== null}
        <div class="form-group">
            <button class="btn btn-brand" type="button" data-id="{$telegram_group.id}"
                    onclick="setValue('telegram_chatid', this.dataset.id)">填入「{$telegram_group.title}」</button>
        </div>
    {/if}
    {include file='admin/setting/select.tpl' id='enable_telegram_group_notify' label='Enable Telegram group notify'}
    {include file='admin/setting/select.tpl' id='telegram_unbind_kick_member' label='解绑 Telegram 账户后自动踢出群组'}
    {include file='admin/setting/select.tpl' id='telegram_group_bound_user' label='仅允许已绑定 Telegram 账户的用户加入群组'}
    {include file='admin/setting/select.tpl' id='enable_welcome_message' label='Telegram 机器人发送欢迎消息'}
    {include file='admin/setting/select.tpl' id='telegram_group_quiet' label='Telegram 机器人在群组中不回应'}
    {include file='admin/setting/select.tpl' id='allow_to_join_new_groups' label='允许 Bot 加入下方配置之外的群组'}
    {include file='admin/setting/input.tpl' id='group_id_allowed_to_join' label='允许加入的群组 ID' guide='多个 ID 用英文逗号分隔'}
    {include file='admin/setting/select.tpl' id='help_any_command' label='允许任意未知的命令触发 /help 的回复'}
    {include file='admin/setting/input.tpl' id='telegram_chat_id' label='Telegram Chat ID(Group/DM)'}
    <div class="form-group">
        <button class="btn btn-brand" type="button"
                hx-post="/admin/setting/test/telegram" hx-swap="none" hx-disabled-elt="this"
                hx-vals='js:{ telegram_chat_id: document.getElementById("telegram_chat_id").value }'>Send Test Message</button>
    </div>
</div>

<div class="tab-pane fade" id="discord">
    {include file='admin/setting/input.tpl' id='discord_bot_token' label='Bot Token'}
    {include file='admin/setting/input.tpl' id='discord_client_id' label='Client ID'}
    {include file='admin/setting/input.tpl' id='discord_client_secret' label='Client Secret'}
    {include file='admin/setting/input.tpl' id='discord_guild_id' label='Guild ID'}
    {include file='admin/setting/input.tpl' id='discord_channel_id' label='Discord Channel ID'}
    {include file='admin/setting/select.tpl' id='enable_discord_channel_notify' label='Enable Discord channel notify'}
    {include file='admin/setting/input.tpl' id='discord_recipient' label='Discord User ID/Channel ID'}
    <div class="form-group">
        <button class="btn btn-brand" type="button"
                hx-post="/admin/setting/test/discord" hx-swap="none" hx-disabled-elt="this"
                hx-vals='js:{ discord_channel_id: document.getElementById("discord_recipient").value }'>Send Test Message</button>
    </div>
</div>

<div class="tab-pane fade" id="slack">
    {include file='admin/setting/input.tpl' id='slack_token' label='App Token'}
    {include file='admin/setting/input.tpl' id='slack_client_id' label='Client ID'}
    {include file='admin/setting/input.tpl' id='slack_client_secret' label='Client Secret'}
    {include file='admin/setting/input.tpl' id='slack_team_id' label='Team ID'}
    {include file='admin/setting/input.tpl' id='slack_channel_id' label='Slack Channel ID'}
    {include file='admin/setting/select.tpl' id='enable_slack_channel_notify' label='Enable Slack channel notify'}
    {include file='admin/setting/input.tpl' id='slack_recipient' label='Slack User ID/Channel ID'}
    <div class="form-group">
        <button class="btn btn-brand" type="button"
                hx-post="/admin/setting/test/slack" hx-swap="none" hx-disabled-elt="this"
                hx-vals='js:{ slack_channel_id: document.getElementById("slack_recipient").value }'>Send Test Message</button>
    </div>
</div>

{include file='admin/setting/footer.tpl' url='/admin/setting/im'}
