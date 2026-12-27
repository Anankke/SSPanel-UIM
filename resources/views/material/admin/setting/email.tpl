{include file='admin/setting/header.tpl' title='邮件设置' tabs=[
    'email' => '邮件设置',
    'limit' => '发送限制',
    'smtp' => 'SMTP',
    'mailgun' => 'Mailgun',
    'sendgrid' => 'Sendgrid',
    'postal' => 'Postal',
    'ses' => 'AWS SES',
    'mailchimp' => 'Mailchimp',
    'alibabacloud' => 'AlibabaCloud DM',
    'postmark' => 'Postmark',
    'resend' => 'Resend',
    'mailkube' => 'Mailkube'
]}

<div class="tab-pane fade active in" id="email">
    {include file='admin/setting/select.tpl' id='email_driver' label='邮件服务提供商' options=[
        'none' => 'None',
        'smtp' => 'SMTP',
        'mailgun' => 'Mailgun',
        'sendgrid' => 'Sendgrid',
        'postal' => 'Postal',
        'ses' => 'AWS SES',
        'mailchimp' => 'Mailchimp',
        'alibabacloud' => 'AlibabaCloud DM',
        'resend' => 'Resend',
        'postmark' => 'Postmark',
        'mailkube' => 'Mailkube'
    ]}
    {include file='admin/setting/input.tpl' id='recipient' label='测试邮件接收地址'}
    <div class="form-group">
        <button class="btn btn-brand" type="button" id="test-email"
                hx-post="/admin/setting/test/email" hx-swap="none" hx-disabled-elt="this"
                hx-vals='js:{
                    {foreach $update_field as $key}
                        {$key}: document.getElementById("{$key}").value,
                    {/foreach}
                    recipient: document.getElementById("recipient").value,
                }'>发送测试邮件</button>
    </div>
</div>

<div class="tab-pane fade" id="limit">
    {include file='admin/setting/input.tpl' id='email_verify_code_ttl' label='邮箱验证码有效期（秒）'}
    {include file='admin/setting/input.tpl' id='email_password_reset_ttl' label='邮箱重设密码链接有效期（秒）'}
    {include file='admin/setting/input.tpl' id='email_request_ip_limit' label='单个IP每小时可请求的发信次数'}
    {include file='admin/setting/input.tpl' id='email_request_address_limit' label='单个邮箱地址每小时可请求的发信次数'}
</div>

<div class="tab-pane fade" id="smtp">
    {include file='admin/setting/input.tpl' id='smtp_host' label='Host'}
    {include file='admin/setting/input.tpl' id='smtp_username' label='Username'}
    {include file='admin/setting/input.tpl' id='smtp_password' label='Password'}
    {include file='admin/setting/select.tpl' id='smtp_port' label='Port' options=[
        '465' => '465',
        '587' => '587',
        '443' => '443',
        '80' => '80',
        '2525' => '2525',
        '25' => '25'
    ]}
    {include file='admin/setting/input.tpl' id='smtp_name' label='Name'}
    {include file='admin/setting/input.tpl' id='smtp_sender' label='Sender'}
    {include file='admin/setting/input.tpl' id='smtp_reply_to' label='Reply-To'}
    {include file='admin/setting/select.tpl' id='smtp_ssl' label='Enable TLS/SSL'}
    {include file='admin/setting/input.tpl' id='smtp_bbc' label='BCC'}
</div>

<div class="tab-pane fade" id="mailgun">
    {include file='admin/setting/input.tpl' id='mailgun_key' label='Api Key'}
    {include file='admin/setting/input.tpl' id='mailgun_domain' label='Domain'}
    {include file='admin/setting/input.tpl' id='mailgun_sender' label='Sender'}
    {include file='admin/setting/input.tpl' id='mailgun_sender_name' label='Sender Name'}
</div>

<div class="tab-pane fade" id="sendgrid">
    {include file='admin/setting/input.tpl' id='sendgrid_key' label='Api Key'}
    {include file='admin/setting/input.tpl' id='sendgrid_sender' label='Sender'}
    {include file='admin/setting/input.tpl' id='sendgrid_name' label='Name'}
</div>

<div class="tab-pane fade" id="postal">
    {include file='admin/setting/input.tpl' id='postal_host' label='Host'}
    {include file='admin/setting/input.tpl' id='postal_key' label='Api Key'}
    {include file='admin/setting/input.tpl' id='postal_sender' label='Sender'}
    {include file='admin/setting/input.tpl' id='postal_name' label='Name'}
</div>

<div class="tab-pane fade" id="ses">
    {include file='admin/setting/input.tpl' id='aws_ses_access_key_id' label='Access Key ID'}
    {include file='admin/setting/input.tpl' id='aws_ses_access_key_secret' label='Access Key Secret'}
    {include file='admin/setting/input.tpl' id='aws_ses_region' label='Region'}
    {include file='admin/setting/input.tpl' id='aws_ses_sender' label='Sender'}
</div>

<div class="tab-pane fade" id="mailchimp">
    {include file='admin/setting/input.tpl' id='mailchimp_key' label='Api Key'}
    {include file='admin/setting/input.tpl' id='mailchimp_from_email' label='From Email'}
    {include file='admin/setting/input.tpl' id='mailchimp_from_name' label='From Name'}
</div>

<div class="tab-pane fade" id="alibabacloud">
    {include file='admin/setting/input.tpl' id='alibabacloud_dm_access_key_id' label='Access Key ID'}
    {include file='admin/setting/input.tpl' id='alibabacloud_dm_access_key_secret' label='Access Key Secret'}
    {include file='admin/setting/input.tpl' id='alibabacloud_dm_endpoint' label='Endpoint'}
    {include file='admin/setting/input.tpl' id='alibabacloud_dm_account_name' label='Account Name'}
    {include file='admin/setting/input.tpl' id='alibabacloud_dm_from_alias' label='From Alias'}
</div>

<div class="tab-pane fade" id="postmark">
    {include file='admin/setting/input.tpl' id='postmark_key' label='Api Key'}
    {include file='admin/setting/input.tpl' id='postmark_sender' label='发件人'}
    {include file='admin/setting/input.tpl' id='postmark_stream' label='Stream'}
</div>

<div class="tab-pane fade" id="resend">
    {include file='admin/setting/input.tpl' id='resend_api_key' label='Api Key'}
    {include file='admin/setting/input.tpl' id='resend_from' label='From'}
</div>

<div class="tab-pane fade" id="mailkube">
    {include file='admin/setting/input.tpl' id='mailkube_api_key' label='Api Key'}
    {include file='admin/setting/input.tpl' id='mailkube_from' label='From'}
</div>

{include file='admin/setting/footer.tpl' url='/admin/setting/email'}
