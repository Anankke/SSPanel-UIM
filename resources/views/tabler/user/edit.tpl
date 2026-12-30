{include file='user/header.tpl'}

<script src="//{$config['jsdelivr_url']}/npm/jquery@v4/dist/jquery.min.js"></script>
<script src="/assets/js/simplewebauthn.min.js"></script>

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title">资料修改</span>
                    </h2>
                    <div class="page-pretitle my-3">
                        <span class="home-subtitle">修改账户的部分信息</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            <div class="row row-deck row-cards">
                <div class="col-12">
                    <div class="card">
                        <ul class="nav nav-tabs nav-fill" data-bs-toggle="tabs" role="tablist">
                            <li class="nav-item" role="presentation">
                                <a href="#personal_information" class="nav-link active" data-bs-toggle="tab"
                                   aria-selected="true" role="tab">
                                    <i class="ti ti-chart-candle icon"></i>&nbsp;
                                    资料
                                </a>
                            </li>
                            <li class="nav-item" role="presentation">
                                <a href="#login_security" class="nav-link" data-bs-toggle="tab" aria-selected="true"
                                   role="tab">
                                    <i class="ti ti-shield-lock icon"></i>&nbsp;
                                    登录
                                </a>
                            </li>
                            <li class="nav-item" role="presentation">
                                <a href="#use_safety" class="nav-link" data-bs-toggle="tab" aria-selected="false"
                                   tabindex="-1" role="tab">
                                    <i class="ti ti-brand-telegram icon"></i>&nbsp;
                                    使用
                                </a>
                            </li>
                            <li class="nav-item" role="presentation">
                                <a href="#other_settings" class="nav-link" data-bs-toggle="tab" aria-selected="false"
                                   tabindex="-1" role="tab">
                                    <i class="ti ti-settings icon"></i>&nbsp;
                                    其他
                                </a>
                            </li>
                        </ul>
                        <div class="card-body">
                            <div class="tab-content">
                                <div class="tab-pane active show" id="personal_information" role="tabpanel">
                                    <div class="row row-deck row-cards">
                                        <div class="col-sm-12 col-md-6">
                                            <div class="card">
                                                <div class="card-body">
                                                    <h3 class="card-title">登录邮箱</h3>
                                                    <p>当前邮箱：<code id="email">{$user->email}</code></p>
                                                    <div class="mb-3">
                                                        <input id="new-email" type="email" class="form-control"
                                                               placeholder="新邮箱"
                                                               {if ! $config['enable_change_email']}disabled=""{/if}>
                                                    </div>
                                                    {if $public_setting['reg_email_verify'] && $config['enable_change_email']}
                                                    <div class="mb-3">
                                                        <input id="email-code" type="text" class="form-control"
                                                               placeholder="验证码">
                                                    </div>
                                                    {/if}
                                                </div>
                                                <div class="card-footer">
                                                    <div class="d-flex">
                                                        {if $public_setting['reg_email_verify'] && $config['enable_change_email']}
                                                        <button class="btn btn-link"
                                                                hx-post="/user/edit/send" hx-swap="none"
                                                                hx-vals='js:{ email: document.getElementById("new-email").value }'>
                                                            获取验证码
                                                        </button>
                                                        <button class="btn btn-primary ms-auto"
                                                                hx-post="/user/edit/email" hx-swap="none"
                                                                hx-vals='js:{
                                                                    newemail: document.getElementById("new-email").value,
                                                                    emailcode: document.getElementById("email-code").value
                                                                }'>
                                                            修改
                                                        </button>
                                                        {elseif $config['enable_change_email']}
                                                        <button class="btn btn-primary ms-auto"
                                                                hx-post="/user/edit/email" hx-swap="none"
                                                                hx-vals='js:{ newemail: document.getElementById("new-email").value }'>
                                                            修改
                                                        </button>
                                                        {else}
                                                        <button class="btn btn-primary ms-auto"
                                                                disabled>不允许修改
                                                        </button>
                                                        {/if}
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-sm-12 col-md-6">
                                            <div class="card">
                                                <div class="card-body">
                                                    <h3 class="card-title">用戶名</h3>
                                                    <p>当前用戶名：<code id="username">{$user->user_name}</code></p>
                                                    <div class="mb-3">
                                                        <input id="new-username" type="text" class="form-control"
                                                               placeholder="新用戶名" autocomplete="off">
                                                    </div>
                                                </div>
                                                <div class="card-footer">
                                                    <div class="d-flex">
                                                        <button class="btn btn-primary ms-auto"
                                                           hx-post="/user/edit/username" hx-swap="none"
                                                           hx-vals='js:{ newusername: document.getElementById("new-username").value }'>
                                                            修改
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        {if $user->im_type !== $im_types.None || $im_services}
                                        <div class="col-sm-12 col-md-6">
                                            <div class="card">
                                                <div class="card-body">
                                                    <h3 class="card-title">IM 账号绑定</h3>
                                                    {if $user->im_type !== $im_types.None}
                                                    <p>
                                                        当前绑定的 IM 服务：{$user->imType()}
                                                        <br>
                                                        账户 ID：<code>{$user->im_value}</code>
                                                    </p>
                                                    {else}
                                                    <div class="btn-list">
                                                        {foreach $im_services as $service}
                                                        {if $service === 'Telegram'}
                                                        <a class="btn btn-primary" id="telegram-link" target="_blank"
                                                           href="https://t.me/{$public_setting['telegram_bot']}?start={$telegram_code}">
                                                            绑定 Telegram
                                                        </a>
                                                        {else}
                                                        <button class="btn btn-primary"
                                                                hx-post="/oauth/{$service|lower}" hx-swap="none">
                                                            绑定 {$service}
                                                        </button>
                                                        {/if}
                                                        {/foreach}
                                                    </div>
                                                    {if $telegram_code !== null}
                                                    <p class="mt-3 mb-0">
                                                        打不开就把 <code id="telegram-code">/start {$telegram_code}</code> 私聊发给 @{$public_setting['telegram_bot']}。10 分钟内有效，只能用一次。
                                                    </p>
                                                    {/if}
                                                    {/if}
                                                </div>
                                                {if $user->im_type !== $im_types.None}
                                                <div class="card-footer">
                                                    <div class="d-flex">
                                                        <button class="btn btn-red ms-auto"
                                                                hx-post="/user/edit/unbind_im" hx-swap="none">
                                                            解绑
                                                        </button>
                                                    </div>
                                                </div>
                                                {/if}
                                            </div>
                                        </div>
                                        {/if}
                                    </div>
                                </div>
                                <div class="tab-pane" id="login_security" role="tabpanel">
                                    <div class="row row-deck row-cards">
                                        <div class="col-sm-12 col-md-6">
                                            <div class="card">
                                                <div class="card-body">
                                                    <h3 class="card-title">修改登录密码</h3>
                                                    <div class="mb-3">
                                                        <form>
                                                            <input id="password" type="password" class="form-control"
                                                                   placeholder="当前登录密码" autocomplete="off">
                                                        </form>
                                                    </div>
                                                    <div class="mb-3">
                                                        <form>
                                                            <input id="new_password" type="password"
                                                                   class="form-control" placeholder="输入新密码"
                                                                   autocomplete="off">
                                                        </form>
                                                    </div>
                                                    <div class="mb-3">
                                                        <form>
                                                            <input id="confirm_new_password" type="password"
                                                                   class="form-control" placeholder="再次输入新密码"
                                                                   autocomplete="off">
                                                        </form>
                                                    </div>
                                                </div>
                                                <div class="card-footer">
                                                    <div class="d-flex">
                                                        <button class="btn btn-primary ms-auto"
                                                                hx-post="/user/edit/password" hx-swap="none"
                                                                hx-vals='js:{
                                                                    new_password: document.getElementById("new_password").value,
                                                                    confirm_new_password: document.getElementById("confirm_new_password").value,
                                                                    password: document.getElementById("password").value
                                                                }'>
                                                            修改
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-sm-12 col-md-6">
                                            <div class="card">
                                                <div class="card-body">
                                                    <h3 class="card-title">TOTP
                                                        {if $totpDevices}
                                                            <span class="badge bg-green text-green-fg">已启用</span>
                                                        {else}
                                                            <span class="badge bg-red text-red-fg">未启用</span>
                                                        {/if}
                                                    </h3>
                                                    <p class="card-subtitle">TOTP 是一种基于时间的一次性密码算法，可以使用
                                                        Google Authenticator 或者 Authy
                                                        等客户端进行验证</p>
                                                </div>
                                                <div class="card-footer">
                                                    <div class="d-flex">
                                                        {if $totpDevices}
                                                            <button class="btn btn-red ms-auto"
                                                                    hx-delete="/user/totp"
                                                                    hx-confirm="确认禁用TOTP？"
                                                                    hx-swap="none">
                                                                禁用
                                                            </button>
                                                        {else}
                                                            <button class="btn btn-primary ms-auto" id="enableTotp">
                                                                启用
                                                            </button>
                                                        {/if}
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-sm-12 col-md-12">
                                            <div class="card">
                                                <div class="card-body">
                                                    <h3 class="card-title">Passkey</h3>
                                                    <p class="card-subtitle">Passkey
                                                        是一种新的身份验证标准，使用生物识别或者安全密钥进行身份验证以取代传统密码。</p>
                                                    <div class="row row-cols-1 row-cols-md-4 g-4">
                                                        {foreach $webauthnDevices as $device}
                                                            <div class="col">
                                                                <div class="card">
                                                                    <div class="card-body">
                                                                        <h5 class="card-title">{$device->name|default:'未命名'}</h5>
                                                                        <p class="card-text">
                                                                            添加时间: {$device->created_at}</p>
                                                                        <p class="card-text">
                                                                            上次使用: {$device->used_at|default:'从未使用'}</p>
                                                                        <button class="btn btn-danger"
                                                                                hx-delete="/user/webauthn/{$device->id}"
                                                                                hx-swap="none"
                                                                                hx-confirm="确认删除此设备？"
                                                                        >删除
                                                                        </button>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        {/foreach}
                                                    </div>
                                                </div>
                                                <div class="card-footer">
                                                    <div class="d-flex">
                                                        <button class="btn btn-primary ms-auto" id="webauthnReg">
                                                            注册 Passkey 设备
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-sm-12 col-md-12">
                                            <div class="card">
                                                <div class="card-body">
                                                    <h3 class="card-title">FIDO
                                                        {if $fidoDevices}
                                                            <span class="badge bg-green text-green-fg">已启用</span>
                                                        {else}
                                                            <span class="badge bg-red text-red-fg">未启用</span>
                                                        {/if}
                                                    </h3>
                                                    <p class="card-subtitle">FIDO2
                                                        是一种基于公钥加密的身份验证标准，可以提供更安全的登录方式。支持Yubikey等硬件安全密钥。</p>
                                                    {if $fidoDevices}
                                                        <div class="row row-cols-1 row-cols-md-4 g-4">
                                                            {foreach $fidoDevices as $device}
                                                                <div class="col">
                                                                    <div class="card">
                                                                        <div class="card-body">
                                                                            <h5 class="card-title">{$device->name|default:'未命名'}</h5>
                                                                            <p class="card-text">
                                                                                添加时间: {$device->created_at}</p>
                                                                            <p class="card-text">
                                                                                上次使用: {$device->used_at|default:'从未使用'}</p>
                                                                            <button class="btn btn-danger"
                                                                                    hx-delete="/user/fido/{$device->id}"
                                                                                    hx-swap="none"
                                                                                    hx-confirm="确认删除此设备？"
                                                                            >删除
                                                                            </button>
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            {/foreach}
                                                        </div>
                                                    {/if}
                                                </div>
                                                <div class="card-footer">
                                                    <div class="d-flex">
                                                        <button class="btn btn-primary ms-auto" id="fidoReg">
                                                            注册 FIDO 设备
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="tab-pane" id="use_safety" role="tabpanel">
                                    <div class="row row-deck row-cards">
                                        <div class="col-sm-12 col-md-6">
                                            <div class="card">
                                                <div class="card-body">
                                                    <h3 class="card-title">更换加密方式</h3>
                                                    <p>
                                                        不同的客户端支持的加密方式可能会有所不同，请参考客户端支持列表进行设置</p>
                                                    <div class="mb-3">
                                                        <select id="user-method" class="form-select">
                                                            {foreach $methods as $method}
                                                            <option value="{$method}"
                                                                    {if $user->method === $method}selected{/if}>
                                                                {$method}
                                                            </option>
                                                            {/foreach}
                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="card-footer">
                                                    <div class="d-flex">
                                                        <button class="btn btn-primary ms-auto"
                                                                hx-post="/user/edit/method" hx-swap="none"
                                                                hx-vals='js:{ method: document.getElementById("user-method").value }'>
                                                            修改
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-sm-12">
                                            <div class="card">
                                                <div class="card-body">
                                                    <h3 class="card-title">作废旧订阅</h3>
                                                    <p>订阅地址、连接密码和 UUID 一次全换掉，旧的订阅地址和已经导入的节点都不能再用。换完请把下面的新地址导入客户端</p>
                                                    <div class="input-group">
                                                        <input id="subscription-link" type="text" class="form-control" readonly
                                                               aria-label="订阅地址" value="{$subscription_link}">
                                                        <button class="btn copy" type="button" data-copies="subscription-link"
                                                                data-clipboard-text="{$subscription_link}">
                                                            复制
                                                        </button>
                                                    </div>
                                                </div>
                                                <div class="card-footer">
                                                    <div class="d-flex">
                                                        <button class="btn btn-primary ms-auto bg-red"
                                                                hx-post="/user/edit/subscription_reset" hx-swap="none">
                                                            全部换掉
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-sm-12 col-md-6">
                                            <div class="card">
                                                <div class="card-body">
                                                    <h3 class="card-title">重置订阅地址</h3>
                                                    <p>重置订阅地址后，旧的订阅地址将无法获取配置，但节点配置仍能使用。
                                                        要连旧节点配置一起作废，请用上面的「作废旧订阅」</p>
                                                </div>
                                                <div class="card-footer">
                                                    <div class="d-flex">
                                                        <button class="btn btn-primary ms-auto bg-red"
                                                                hx-post="/user/edit/url_reset" hx-swap="none">
                                                            重置
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-sm-12 col-md-6">
                                            <div class="card">
                                                <div class="card-body">
                                                    <h3 class="card-title">重置连接密码</h3>
                                                    <p>重置连接密码与UUID ，重置后需更新订阅，才能继续使用</p>
                                                    <p>当前连接密码：<code id="passwd" class="spoiler">{$user->passwd}</code></p>
                                                    <p>当前UUID：<code id="uuid" class="spoiler">{$user->uuid}</code></p>
                                                </div>
                                                <div class="card-footer">
                                                    <div class="d-flex">
                                                        <button class="btn btn-primary ms-auto bg-red"
                                                                hx-post="/user/edit/passwd_reset" hx-swap="none">
                                                            重置
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="tab-pane" id="other_settings" role="tabpanel">
                                    <div class="row row-deck row-cards">
                                        <div class="col-sm-12 col-md-6">
                                            <div class="card">
                                                <div class="card-body">
                                                    <h3 class="card-title">每日流量报告</h3>
                                                    <div class="mb-3">
                                                        <select id="daily-mail" class="form-select">
                                                            <option value="0"
                                                                    {if $user->daily_mail_enable === 0}selected{/if}>
                                                                不接收
                                                            </option>
                                                            <option value="1"
                                                                    {if $user->daily_mail_enable === 1}selected{/if}>
                                                                邮件接收
                                                            </option>
                                                            <option value="2"
                                                                    {if $user->daily_mail_enable === 2}selected{/if}>
                                                                IM 接收
                                                            </option>
                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="card-footer">
                                                    <div class="d-flex">
                                                        <button class="btn btn-primary ms-auto"
                                                                hx-post="/user/edit/daily_mail" hx-swap="none"
                                                                hx-vals='js:{ mail: document.getElementById("daily-mail").value }'>
                                                            修改
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        {if $reminds_expire || $reminds_traffic}
                                            <div class="col-sm-12 col-md-6">
                                                <div class="card">
                                                    <div class="card-body">
                                                        <h3 class="card-title">提醒</h3>
                                                        {if $reminds_expire}
                                                            <label class="form-check form-switch">
                                                                <input id="remind-expire" class="form-check-input" type="checkbox"{if $user->remind_expire} checked{/if}>
                                                                <span class="form-check-label">套餐快到期时提醒我</span>
                                                            </label>
                                                        {/if}
                                                        {if $reminds_traffic}
                                                            <label class="form-check form-switch">
                                                                <input id="remind-traffic" class="form-check-input" type="checkbox"{if $user->remind_traffic} checked{/if}>
                                                                <span class="form-check-label">剩余流量不多时提醒我</span>
                                                            </label>
                                                        {/if}
                                                    </div>
                                                    <div class="card-footer">
                                                        <div class="d-flex">
                                                            <button class="btn btn-primary ms-auto"
                                                                    hx-post="/user/edit/reminders" hx-swap="none"
                                                                    hx-vals='js:{
                                                                        {if $reminds_expire}remind_expire: document.getElementById("remind-expire").checked ? 1 : 0,{/if}
                                                                        {if $reminds_traffic}remind_traffic: document.getElementById("remind-traffic").checked ? 1 : 0,{/if}
                                                                    }'>
                                                                修改
                                                            </button>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        {/if}
                                        {if $can_trade_days}
                                            <div class="col-sm-12 col-md-6">
                                                <div class="card">
                                                    <div class="card-body">
                                                        <h3 class="card-title">{$auto_day_trade_name}</h3>
                                                        <p>剩余流量不多时{$auto_day_trade_name}：用掉一些等级天数，加一些流量。只对按周期重置流量的套餐有效，换完会通知你</p>
                                                        <div class="mb-3">
                                                            <select id="auto-day-trade" class="form-select">
                                                                <option value="0" {if ! $user->auto_day_trade}selected{/if}>关闭</option>
                                                                <option value="1" {if $user->auto_day_trade}selected{/if}>开启</option>
                                                            </select>
                                                        </div>
                                                    </div>
                                                    <div class="card-footer">
                                                        <div class="d-flex">
                                                            <button class="btn btn-primary ms-auto"
                                                                    hx-post="/user/edit/auto_day_trade" hx-swap="none"
                                                                    hx-vals='js:{ on: document.getElementById("auto-day-trade").value }'>
                                                                修改
                                                            </button>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        {/if}
                                        <div class="col-sm-12 col-md-6">
                                            <div class="card">
                                                <div class="card-body">
                                                    <h3 class="card-title">偏好的联系方式</h3>
                                                    <p>当 IM 未绑定时站点依然会向账户邮箱发送通知信息</p>
                                                    <div class="mb-3">
                                                        <select id="contact-method" class="form-select">
                                                            <option value="1"
                                                                    {if $user->contact_method === 1}selected{/if}>
                                                                邮件
                                                            </option>
                                                            <option value="2"
                                                                    {if $user->contact_method === 2}selected{/if}>
                                                                IM
                                                            </option>
                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="card-footer">
                                                    <div class="d-flex">
                                                        <button class="btn btn-primary ms-auto"
                                                                hx-post="/user/edit/contact_method" hx-swap="none"
                                                                hx-vals='js:{ contact: document.getElementById("contact-method").value }'>
                                                            修改
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-sm-12 col-md-6">
                                            <div class="card">
                                                <div class="card-body">
                                                    <h3 class="card-title">修改主题</h3>
                                                    <div class="mb-3">
                                                        <select id="user-theme" class="form-select">
                                                            <option value="">跟随站点</option>
                                                            {foreach $themes as $theme}
                                                            <option value="{$theme}"
                                                                    {if $user->theme === $theme}selected{/if}>{$theme}
                                                            </option>
                                                            {/foreach}
                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="card-footer">
                                                    <div class="d-flex">
                                                        <button class="btn btn-primary ms-auto"
                                                                hx-post="/user/edit/theme" hx-swap="none"
                                                                hx-vals='js:{ theme: document.getElementById("user-theme").value }'>
                                                            修改
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-sm-12 col-md-6">
                                            <div class="card">
                                                <div class="card-body">
                                                    <h3 class="card-title">修改主题模式</h3>
                                                    <div class="mb-3">
                                                        <select id="theme-mode" class="form-select">
                                                            <option value="2" {if $user->is_dark_mode === 2}selected{/if}>
                                                                自动
                                                            </option>
                                                            <option value="0" {if $user->is_dark_mode === 0}selected{/if}>
                                                                浅色
                                                            </option>
                                                            <option value="1" {if $user->is_dark_mode === 1}selected{/if}>
                                                                深色
                                                            </option>
                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="card-footer">
                                                    <div class="d-flex">
                                                        <button class="btn btn-primary ms-auto"
                                                                hx-post="/user/edit/theme_mode" hx-swap="none"
                                                                hx-vals='js:{ theme_mode: document.getElementById("theme-mode").value }'>
                                                            修改
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        {if $config['enable_kill']}
                                        <div class="col-sm-12 col-md-6">
                                            <div class="card">
                                                <div class="card-stamp">
                                                    <div class="card-stamp-icon bg-red">
                                                        <i class="ti ti-circle-x"></i>
                                                    </div>
                                                </div>
                                                <div class="card-body">
                                                    <h3 class="card-title">删除账户数据</h3>
                                                </div>
                                                <div class="card-footer">
                                                    <button class="btn btn-red" data-bs-toggle="modal"
                                                       data-bs-target="#destroy-account">
                                                        <i class="ti ti-trash icon"></i>
                                                        确认删除
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                        {/if}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {if $config['enable_kill']}
    <div class="modal modal-blur fade" id="destroy-account" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-sm modal-dialog-centered" role="document">
            <div class="modal-content">
                <button class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                <div class="modal-status bg-danger"></div>
                <div class="modal-body text-center py-4">
                    <i class="ti ti-alert-circle icon mb-2 text-danger icon-lg" style="font-size:3.5rem;"></i>
                    <h3>删除确认</h3>
                    <div class="text-secondary">
                        请确认是否真的要删除你的账户，此操作无法撤销，你的所有账户数据将会被从服务器上彻底删除
                    </div>
                    <div class="py-3">
                        <form>
                            <input id="confirm_kill_password" type="password" class="form-control"
                                   placeholder="输入登录密码" autocomplete="off">
                        </form>
                    </div>
                </div>
                <div class="modal-footer">
                    <div class="w-100">
                        <div class="row">
                            <div class="col">
                                <button class="btn w-100" data-bs-dismiss="modal">
                                    取消
                                </button>
                            </div>
                            <div class="col">
                                <button href="#" class="btn btn-danger w-100" data-bs-dismiss="modal"
                                        hx-post="/user/edit/kill" hx-swap="none"
                                        hx-vals='js:{ password: document.getElementById("confirm_kill_password").value }'>
                                    确认
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    {/if}

    <div class="modal" id="totpModal">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">设置TOTP</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body text-center">
                    <div class="row">
                        <div class="col-md-12">
                            <p>请使用 Google Authenticator 或者 Authy 扫描下面的二维码</p>
                        </div>
                        <div class="col-md-12 d-flex justify-content-center align-items-center">
                            <div id="qrcode"></div>
                        </div>
                        <div class="col-md-12">
                            <p>若无法扫描二维码，可以手动输入以下密钥</p>
                            <p id="totpSecret"></p>
                        </div>
                        <div class="col-md-12">
                            <input type="text" id="totpCode" placeholder="输入TOTP代码" class="form-control mx-auto">
                        </div>
                    </div>
                    <div id="qrcode"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-primary" id="submitTotp">提交</button>
                </div>
            </div>
        </div>
    </div>

    {include file='user/footer.tpl'}
    <script>
        const askedTab = '#' + new URLSearchParams(location.search).get('tab');
        const askedTabLink = [...document.querySelectorAll('[data-bs-toggle="tab"]')].find((link) => link.hash === askedTab);

        if (askedTabLink) {
            tabler.bootstrap.Tab.getOrCreateInstance(askedTabLink).show();
        }

        {if $telegram_code !== null}
        renewTelegramCode();
        {/if}

        {if not $totpDevices}
        const totpModal = () => tabler.bootstrap.Modal.getOrCreateInstance(document.getElementById('totpModal'), {
            backdrop: 'static',
            keyboard: false
        });

        document.getElementById('enableTotp').addEventListener('click', () => startTotp(() => totpModal().show()));
        document.getElementById('submitTotp').addEventListener('click', () => confirmTotp(() => totpModal().hide()));
        {/if}

        document.getElementById('fidoReg').addEventListener('click', () => registerDevice('/user/fido'));
        document.getElementById('webauthnReg').addEventListener('click', () => registerDevice('/user/webauthn'));
    </script>
