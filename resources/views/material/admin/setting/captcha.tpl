{include file='admin/setting/header.tpl' title='人机验证设置' tabs=[
    'captcha' => '验证设置',
    'turnstile' => 'Turnstile',
    'geetest' => 'Geetest',
    'hcaptcha' => 'hCaptcha',
    'recaptcha_enterprise' => 'reCAPTCHA Enterprise'
]}

<div class="tab-pane fade active in" id="captcha">
    {include file='admin/setting/select.tpl' id='captcha_provider' label='验证码提供商' options=[
        'turnstile' => 'Turnstile',
        'geetest' => 'Geetest',
        'hcaptcha' => 'hCaptcha',
        'recaptcha_enterprise' => 'reCAPTCHA Enterprise'
    ]}
    {include file='admin/setting/select.tpl' id='enable_reg_captcha' label='注册验证码'}
    {include file='admin/setting/select.tpl' id='enable_login_captcha' label='登录验证码'}
    {include file='admin/setting/select.tpl' id='enable_checkin_captcha' label='签到验证码'}
    {include file='admin/setting/select.tpl' id='enable_reset_password_captcha' label='重置密码验证码'}
</div>

<div class="tab-pane fade" id="turnstile">
    {include file='admin/setting/input.tpl' id='turnstile_sitekey' label='Site Key'}
    {include file='admin/setting/input.tpl' id='turnstile_secret' label='Secret'}
</div>

<div class="tab-pane fade" id="geetest">
    {include file='admin/setting/input.tpl' id='geetest_id' label='ID'}
    {include file='admin/setting/input.tpl' id='geetest_key' label='Key'}
</div>

<div class="tab-pane fade" id="hcaptcha">
    {include file='admin/setting/input.tpl' id='hcaptcha_sitekey' label='Site Key'}
    {include file='admin/setting/input.tpl' id='hcaptcha_secret' label='Secret'}
</div>

<div class="tab-pane fade" id="recaptcha_enterprise">
    {include file='admin/setting/input.tpl' id='recaptcha_enterprise_key_id' label='Key'}
    {include file='admin/setting/input.tpl' id='recaptcha_enterprise_project_id' label='Project ID'}
    {include file='admin/setting/input.tpl' id='recaptcha_enterprise_api_key' label='API Key'}
</div>

{include file='admin/setting/footer.tpl' url='/admin/setting/captcha'}
