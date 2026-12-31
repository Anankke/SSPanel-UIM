{include file='user/header.tpl'}

{function name=device_list devices=[] path=''}
    {foreach $devices as $device}
        <div class="cardbtn-edit">
            <p>
                <strong>{$device->name|default:'未命名'}</strong><br>
                {if $path === '/user/fido'}安全密钥，不能直接登录<br>{elseif ! $device->is_second_factor}用它登录过一次，才当第二步<br>{/if}
                添加时间：{$device->created_at}<br>
                上次使用：{$device->used_at|default:'从未使用'}
            </p>
            <div class="account-flex">
                <button class="btn btn-flat" type="button" title="删除" aria-label="删除" data-title="删除「{$device->name|default:'未命名'}」"
                        onclick="deleteDevice('{$path}/{$device->id}', this.dataset.title)"><i class="icon icon-lg">delete</i></button>
            </div>
        </div>
    {/foreach}
{/function}

<main class="content">
    <div class="content-header ui-content-header">
        <div class="container">
            <h1 class="content-heading">修改资料</h1>
        </div>
    </div>
    <div class="container">
        <section class="content-inner margin-top-no">
            <div class="row">
                <div class="col-xx-12 col-sm-6">
                    <div class="card margin-bottom-no" data-tab="use_safety">
                        <div class="card-main">
                            <div class="card-inner">
                                <div class="cardbtn-edit">
                                    <div class="card-heading">作废旧订阅</div>
                                    <div class="account-flex">
                                        <span>全部换掉</span>
                                        <button class="btn btn-flat" type="button" aria-label="作废旧订阅"
                                                hx-post="/user/edit/subscription_reset" hx-swap="none" hx-disabled-elt="this"><i class="icon icon-lg">autorenew</i></button>
                                    </div>
                                </div>
                                <p>订阅地址、连接密码和 UUID 一次全换掉，旧的订阅地址和已经导入的节点都不能再用。换完请把下面的新地址导入客户端。</p>
                                <div class="form-group form-group-label">
                                    <label class="floating-label" for="subscription-link">订阅地址</label>
                                    <input class="form-control maxwidth-edit" id="subscription-link" type="text" readonly
                                           value="{$subscription_link}">
                                </div>
                                <button class="copy btn btn-flat btn-brand" type="button" data-copies="subscription-link"
                                        data-clipboard-text="{$subscription_link}">复制</button>
                            </div>
                        </div>
                    </div>
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <div class="cardbtn-edit">
                                    <div class="card-heading">连接密码</div>
                                    <div class="account-flex">
                                        <span>重置</span>
                                        <button class="btn btn-flat" type="button" aria-label="重置连接密码"
                                                hx-post="/user/edit/passwd_reset" hx-swap="none" hx-disabled-elt="this"><i class="icon icon-lg">autorenew</i></button>
                                    </div>
                                </div>
                                <p>当前连接密码：<code id="passwd" class="spoiler" tabindex="0">{$user->passwd}</code></p>
                                <p>当前 UUID：<code id="uuid" class="spoiler" tabindex="0">{$user->uuid}</code></p>
                                <p>重置后需更新订阅，才能继续使用。</p>
                            </div>
                        </div>
                    </div>
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <div class="cardbtn-edit">
                                    <div class="card-heading">订阅地址</div>
                                    <div class="account-flex">
                                        <span>重置</span>
                                        <button class="btn btn-flat" type="button" aria-label="重置订阅地址"
                                                hx-post="/user/edit/url_reset" hx-swap="none" hx-disabled-elt="this"><i class="icon icon-lg">autorenew</i></button>
                                    </div>
                                </div>
                                <p>重置订阅地址后，旧的订阅地址将无法获取配置，但节点配置仍能使用。要连旧节点配置一起作废，请用上面的「作废旧订阅」。</p>
                            </div>
                        </div>
                    </div>
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <div class="cardbtn-edit">
                                    <div class="card-heading">加密方式</div>
                                    <button class="btn btn-flat" type="button" title="修改加密方式" aria-label="修改加密方式"
                                            hx-post="/user/edit/method" hx-swap="none" hx-disabled-elt="this"
                                            hx-vals='js:{ method: document.getElementById("user-method").value }'><span class="icon">check</span></button>
                                </div>
                                <p>请选择客户端支持的加密方式。</p>
                                <div class="form-group form-group-label">
                                    <label class="floating-label" for="user-method">加密方式</label>
                                    <select class="form-control maxwidth-edit" id="user-method">
                                        {foreach $methods as $method}
                                            <option value="{$method}"{if $user->method === $method} selected{/if}>{$method}</option>
                                        {/foreach}
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <div class="cardbtn-edit">
                                    <div class="card-heading">每日流量报告</div>
                                    <button class="btn btn-flat" type="button" title="修改每日流量报告" aria-label="修改每日流量报告"
                                            hx-post="/user/edit/daily_mail" hx-swap="none" hx-disabled-elt="this"
                                            hx-vals='js:{ mail: document.getElementById("daily-mail").value }'><span class="icon">check</span></button>
                                </div>
                                <div class="form-group form-group-label">
                                    <label class="floating-label" for="daily-mail">接收设置</label>
                                    <select class="form-control maxwidth-edit" id="daily-mail">
                                        <option value="0"{if $user->daily_mail_enable === 0} selected{/if}>不接收</option>
                                        <option value="1"{if $user->daily_mail_enable === 1} selected{/if}>邮件接收</option>
                                        <option value="2"{if $user->daily_mail_enable === 2} selected{/if}>IM 接收</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>
                    {if $reminds_expire || $reminds_traffic}
                        <div class="card margin-bottom-no">
                            <div class="card-main">
                                <div class="card-inner">
                                    <div class="cardbtn-edit">
                                        <div class="card-heading">提醒</div>
                                        <button class="btn btn-flat" type="button" title="修改提醒" aria-label="修改提醒"
                                                hx-post="/user/edit/reminders" hx-swap="none" hx-disabled-elt="this"
                                                hx-vals='js:{
                                                    {if $reminds_expire}remind_expire: document.getElementById("remind-expire").checked ? 1 : 0,{/if}
                                                    {if $reminds_traffic}remind_traffic: document.getElementById("remind-traffic").checked ? 1 : 0,{/if}
                                                }'><span class="icon">check</span></button>
                                    </div>
                                    {if $reminds_expire}
                                        <div class="checkbox switch">
                                            <label for="remind-expire">
                                                <input class="access-hide" id="remind-expire" type="checkbox"{if $user->remind_expire} checked{/if}><span class="switch-toggle"></span>套餐快到期时提醒我
                                            </label>
                                        </div>
                                    {/if}
                                    {if $reminds_traffic}
                                        <div class="checkbox switch">
                                            <label for="remind-traffic">
                                                <input class="access-hide" id="remind-traffic" type="checkbox"{if $user->remind_traffic} checked{/if}><span class="switch-toggle"></span>剩余流量不多时提醒我
                                            </label>
                                        </div>
                                    {/if}
                                </div>
                            </div>
                        </div>
                    {/if}
                    {if $can_trade_days}
                        <div class="card margin-bottom-no">
                            <div class="card-main">
                                <div class="card-inner">
                                    <div class="cardbtn-edit">
                                        <div class="card-heading">{$auto_day_trade_name}</div>
                                        <button class="btn btn-flat" type="button" title="修改{$auto_day_trade_name}" aria-label="修改{$auto_day_trade_name}"
                                                hx-post="/user/edit/auto_day_trade" hx-swap="none" hx-disabled-elt="this"
                                                hx-vals='js:{ on: document.getElementById("auto-day-trade").value }'><span class="icon">check</span></button>
                                    </div>
                                    <p>剩余流量不多时{$auto_day_trade_name}：用掉一些等级天数，加一些流量。只对按周期重置流量的套餐有效，换完会通知你。</p>
                                    <div class="form-group form-group-label">
                                        <label class="floating-label" for="auto-day-trade">{$auto_day_trade_name}</label>
                                        <select class="form-control maxwidth-edit" id="auto-day-trade">
                                            <option value="0"{if ! $user->auto_day_trade} selected{/if}>关闭</option>
                                            <option value="1"{if $user->auto_day_trade} selected{/if}>开启</option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </div>
                    {/if}
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <div class="cardbtn-edit">
                                    <div class="card-heading">偏好的联系方式</div>
                                    <button class="btn btn-flat" type="button" title="修改偏好的联系方式" aria-label="修改偏好的联系方式"
                                            hx-post="/user/edit/contact_method" hx-swap="none" hx-disabled-elt="this"
                                            hx-vals='js:{ contact: document.getElementById("contact-method").value }'><span class="icon">check</span></button>
                                </div>
                                <p>未绑定 IM 时，通知仍会发送到账户邮箱。</p>
                                <div class="form-group form-group-label">
                                    <label class="floating-label" for="contact-method">联系方式</label>
                                    <select class="form-control maxwidth-edit" id="contact-method">
                                        <option value="1"{if $user->contact_method === 1} selected{/if}>邮件</option>
                                        <option value="2"{if $user->contact_method === 2} selected{/if}>IM</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>
                    {if $user->im_type !== $im_types.None || $im_services}
                        <div class="card margin-bottom-no">
                            <div class="card-main">
                                <div class="card-inner">
                                    <div class="cardbtn-edit">
                                        <div class="card-heading">IM 账号绑定</div>
                                        {if $user->im_type !== $im_types.None}
                                            <div class="account-flex">
                                                <span>解绑</span>
                                                <button class="btn btn-flat" type="button" aria-label="解绑 IM 账号"
                                                        hx-post="/user/edit/unbind_im" hx-swap="none" hx-disabled-elt="this"><i class="icon icon-lg">not_interested</i></button>
                                            </div>
                                        {/if}
                                    </div>
                                    {if $user->im_type !== $im_types.None}
                                        <p>当前绑定的 IM 服务：{$user->imType()}</p>
                                        <p>账户 ID：<code>{$user->im_value}</code></p>
                                    {else}
                                        <p>
                                            {foreach $im_services as $service}
                                                {if $service === 'Telegram'}
                                                    <a class="btn btn-brand" id="telegram-link" target="_blank"
                                                       href="https://t.me/{$public_setting['telegram_bot']}?start={$telegram_code}">绑定 Telegram</a>
                                                {else}
                                                    <button class="btn btn-brand" type="button"
                                                            hx-post="/oauth/{$service|lower}" hx-swap="none" hx-disabled-elt="this">绑定 {$service}</button>
                                                {/if}
                                            {/foreach}
                                        </p>
                                        {if $telegram_code !== null}
                                            <p>打不开就把 <code id="telegram-code">/start {$telegram_code}</code> 私聊发给 @{$public_setting['telegram_bot']}。10 分钟内有效，只能用一次。</p>
                                        {/if}
                                    {/if}
                                </div>
                            </div>
                        </div>
                    {/if}
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <div class="cardbtn-edit">
                                    <div class="card-heading">主题</div>
                                    <button class="btn btn-flat" type="button" title="修改主题" aria-label="修改主题"
                                            hx-post="/user/edit/theme" hx-swap="none" hx-disabled-elt="this"
                                            hx-vals='js:{ theme: document.getElementById("user-theme").value }'><span class="icon">check</span></button>
                                </div>
                                <div class="form-group form-group-label">
                                    <label class="floating-label" for="user-theme">主题</label>
                                    <select class="form-control maxwidth-edit" id="user-theme">
                                        <option value="">跟随站点</option>
                                        {foreach $themes as $theme}
                                            <option value="{$theme}"{if $user->theme === $theme} selected{/if}>{$theme}</option>
                                        {/foreach}
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <div class="cardbtn-edit">
                                    <div class="card-heading">主题模式</div>
                                    <button class="btn btn-flat" type="button" title="修改主题模式" aria-label="修改主题模式"
                                            hx-post="/user/edit/theme_mode" hx-swap="none" hx-disabled-elt="this"
                                            hx-vals='js:{ theme_mode: document.getElementById("theme-mode").value }'><span class="icon">check</span></button>
                                </div>
                                <div class="form-group form-group-label">
                                    <label class="floating-label" for="theme-mode">主题模式</label>
                                    <select class="form-control maxwidth-edit" id="theme-mode">
                                        <option value="2"{if $user->is_dark_mode === 2} selected{/if}>自动</option>
                                        <option value="0"{if $user->is_dark_mode === 0} selected{/if}>浅色</option>
                                        <option value="1"{if $user->is_dark_mode === 1} selected{/if}>深色</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xx-12 col-sm-6">
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <div class="cardbtn-edit">
                                    <div class="card-heading">登录邮箱</div>
                                    {if $config['enable_change_email']}
                                        <button class="btn btn-flat" type="button" title="修改邮箱" aria-label="修改邮箱" onclick="changeEmail()"><span class="icon">check</span></button>
                                    {/if}
                                </div>
                                <p>当前邮箱：<code id="email">{$user->email}</code></p>
                                {if $config['enable_change_email']}
                                    <div class="form-group form-group-label">
                                        <label class="floating-label" for="new-email">新邮箱</label>
                                        <input class="form-control maxwidth-edit" id="new-email" type="email" inputmode="email">
                                    </div>
                                    {if $public_setting['reg_email_verify']}
                                        <div class="form-group form-group-label">
                                            <label class="floating-label" for="email-code">验证码</label>
                                            <input class="form-control maxwidth-edit" id="email-code" type="text" autocomplete="one-time-code">
                                        </div>
                                        <button class="btn btn-block btn-brand-accent" type="button"
                                                hx-post="/user/edit/send" hx-swap="none" hx-disabled-elt="this"
                                                hx-vals='js:{ email: document.getElementById("new-email").value }'>获取验证码</button>
                                    {/if}
                                {else}
                                    <p>不允许修改邮箱。</p>
                                {/if}
                            </div>
                        </div>
                    </div>
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <div class="cardbtn-edit">
                                    <div class="card-heading">用户名</div>
                                    <button class="btn btn-flat" type="button" title="修改用户名" aria-label="修改用户名"
                                            hx-post="/user/edit/username" hx-swap="none" hx-disabled-elt="this"
                                            hx-vals='js:{ newusername: document.getElementById("new-username").value }'><span class="icon">check</span></button>
                                </div>
                                <p>当前用户名：<code id="username">{$user->user_name}</code></p>
                                <div class="form-group form-group-label">
                                    <label class="floating-label" for="new-username">新用户名</label>
                                    <input class="form-control maxwidth-edit" id="new-username" type="text" autocomplete="off">
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="card margin-bottom-no" data-tab="login_security">
                        <div class="card-main">
                            <div class="card-inner">
                                <form action="javascript:void(0);">
                                    <div class="cardbtn-edit">
                                        <div class="card-heading">登录密码</div>
                                        <button class="btn btn-flat" type="submit" title="修改登录密码" aria-label="修改登录密码"
                                                hx-post="/user/edit/password" hx-swap="none" hx-disabled-elt="this" hx-vals='js:{
                                                    new_password: document.getElementById("new_password").value,
                                                    confirm_new_password: document.getElementById("confirm_new_password").value,
                                                    password: document.getElementById("password").value,
                                                }'><span class="icon">check</span></button>
                                    </div>
                                    <div class="form-group form-group-label">
                                        <label class="floating-label" for="password">当前登录密码</label>
                                        <input class="form-control maxwidth-edit" id="password" type="password" autocomplete="current-password">
                                    </div>
                                    <div class="form-group form-group-label">
                                        <label class="floating-label" for="new_password">新密码</label>
                                        <input class="form-control maxwidth-edit" id="new_password" type="password" autocomplete="new-password">
                                    </div>
                                    <div class="form-group form-group-label">
                                        <label class="floating-label" for="confirm_new_password">再次输入新密码</label>
                                        <input class="form-control maxwidth-edit" id="confirm_new_password" type="password" autocomplete="new-password">
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <div class="cardbtn-edit">
                                    <div class="card-heading">TOTP <code class="card-tag {if $totpDevices}tag-green{else}tag-red{/if}">{if $totpDevices}已启用{else}未启用{/if}</code></div>
                                    {if $totpDevices}
                                        <div class="account-flex">
                                            <span>禁用</span>
                                            <button class="btn btn-flat" type="button" aria-label="禁用 TOTP"
                                                    onclick="deleteDevice('/user/totp', '禁用 TOTP')"><i class="icon icon-lg">not_interested</i></button>
                                        </div>
                                    {else}
                                        <div class="text-nowrap">
                                            <span>启用</span>&nbsp;
                                            <button class="btn btn-flat" type="button" aria-label="启用 TOTP" id="enableTotp"><span class="icon">add</span></button>
                                        </div>
                                    {/if}
                                </div>
                                <p>登录时需要再输入 Google Authenticator 或者 Authy 等客户端生成的验证码。</p>
                            </div>
                        </div>
                    </div>
                    <div class="card margin-bottom-no">
                        <div class="card-main">
                            <div class="card-inner">
                                <div class="cardbtn-edit">
                                    <div class="card-heading">通行密钥</div>
                                    <div class="text-nowrap">
                                        <span>添加</span>&nbsp;
                                        <button class="btn btn-flat" type="button" aria-label="添加通行密钥" id="webauthnReg"><span class="icon">add</span></button>
                                    </div>
                                </div>
                                <p>可以直接登录，也当密码登录的第二步。</p>
                                {if ($webauthnDevices || $fidoDevices) && ! $totpDevices}
                                    <p><strong>请再启用 TOTP，换设备、换网址时用它登录。</strong></p>
                                {/if}
                                {device_list devices=$webauthnDevices path='/user/webauthn'}
                                {device_list devices=$fidoDevices path='/user/fido'}
                                <button class="btn btn-flat" type="button" id="fidoReg">添加老式安全密钥</button>
                            </div>
                        </div>
                    </div>
                    {if $config['enable_kill']}
                        <div class="card margin-bottom-no">
                            <div class="card-main">
                                <div class="card-inner">
                                    <div class="cardbtn-edit">
                                        <div class="card-heading">删除账户数据</div>
                                        <div class="account-flex">
                                            <span>注销账号</span>
                                            <button class="btn btn-flat" type="button" aria-label="注销账号" data-toggle="modal"
                                                    data-target="#destroy-account"><i class="icon icon-lg">not_interested</i></button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    {/if}
                </div>
            </div>
        </section>
    </div>
</main>

{if $config['enable_kill']}
    <dialog class="modal-dialog modal-xs" id="destroy-account">
        <div class="modal-content">
            <div class="modal-heading">
                <a class="modal-close" data-dismiss="modal">×</a>
                <h2 class="modal-title">删除确认</h2>
            </div>
            <div class="modal-inner">
                <p>请确认是否真的要删除你的账户，此操作无法撤销，你的所有账户数据将会被从服务器上彻底删除</p>
                <div class="form-group form-group-label">
                    <label class="floating-label" for="confirm_kill_password">输入登录密码</label>
                    <input class="form-control maxwidth-edit" id="confirm_kill_password" type="password"
                           autocomplete="off">
                </div>
            </div>
            <div class="modal-footer">
                <p class="text-right">
                    <button class="btn btn-flat" data-dismiss="modal" type="button">取消</button>
                    <button class="btn btn-flat btn-red" data-dismiss="modal" type="button"
                            hx-post="/user/edit/kill" hx-swap="none" hx-disabled-elt="this"
                            hx-vals='js:{ password: document.getElementById("confirm_kill_password").value }'>确认</button>
                </p>
            </div>
        </div>
    </dialog>
{/if}

<dialog class="modal-dialog modal-xs" id="identity-dialog">
    <div class="modal-content">
        <div class="modal-heading">
            <a class="modal-close" data-dismiss="modal">×</a>
            <h2 class="modal-title" id="identity-title"></h2>
        </div>
        <div class="modal-inner">
            <form id="identity-form">
                {if ! $method['require']}
                    <div class="form-group form-group-label">
                        <label class="floating-label" for="identity_password">登录密码</label>
                        <input class="form-control maxwidth-edit" id="identity_password" type="password" autocomplete="current-password" required>
                    </div>
                {elseif $method['elsewhere']}
                    <p>{$none_here}</p>
                {else}
                    {if $method['totp']}
                        <div class="form-group form-group-label">
                            <label class="floating-label" for="identity_code">TOTP 验证码</label>
                            <input class="form-control maxwidth-edit" id="identity_code" type="text" inputmode="numeric" autocomplete="one-time-code" required>
                        </div>
                    {/if}
                    {if $method['fido']}
                        <button class="btn btn-block btn-brand" type="button" id="identity-key">用通行密钥或安全密钥验证本人</button>
                    {/if}
                {/if}
            </form>
            <button class="btn btn-block btn-brand" type="button" id="identity-next" hidden>已验证，点这里添加</button>
        </div>
        <div class="modal-footer">
            <p class="text-right">
                <button class="btn btn-flat" data-dismiss="modal" type="button">取消</button>
                <button class="btn btn-flat btn-brand-accent" id="identity-submit" type="submit" form="identity-form">确认</button>
            </p>
        </div>
    </div>
</dialog>

{if ! $totpDevices}
    <dialog class="modal-dialog modal-xs" id="totpModal" data-static>
        <div class="modal-content">
            <div class="modal-heading">
                <a class="modal-close" data-dismiss="modal">×</a>
                <h2 class="modal-title">设置 TOTP</h2>
            </div>
            <div class="modal-inner">
                <p>请使用 Google Authenticator 或者 Authy 扫描下面的二维码</p>
                <div class="qr-center" id="qrcode"></div>
                <p>若无法扫描二维码，可以手动输入以下密钥</p>
                <p><code id="totpSecret"></code></p>
                <div class="form-group form-group-label">
                    <label class="floating-label" for="totpCode">输入 TOTP 代码</label>
                    <input class="form-control maxwidth-edit" id="totpCode" type="text" inputmode="numeric"
                           autocomplete="one-time-code">
                </div>
            </div>
            <div class="modal-footer">
                <p class="text-right">
                    <button class="btn btn-flat" data-dismiss="modal" type="button">取消</button>
                    <button class="btn btn-flat btn-brand-accent" id="submitTotp" type="button">提交</button>
                </p>
            </div>
        </div>
    </dialog>
{/if}

{include file='user/footer.tpl'}

<script src="/assets/js/simplewebauthn.min.js"></script>
{if ! $totpDevices}
    <script src="/assets/js/qrcode.min.js"></script>
{/if}
{if $telegram_code !== null}
    <script>renewTelegramCode();</script>
{/if}
{literal}
    <script>
        document.querySelector(`[data-tab="${CSS.escape(new URLSearchParams(location.search).get('tab'))}"]`)?.scrollIntoView({ block: 'center' });
        const identity = document.getElementById('identity-dialog');
        window.identityDialog = { show: () => identity.showModal(), hide: () => identity.close() };
        document.getElementById('webauthnReg').addEventListener('click', () => registerDevice('/user/webauthn'));
        document.getElementById('fidoReg').addEventListener('click', () => registerDevice('/user/fido'));
        document.getElementById('enableTotp')?.addEventListener('click', () => startTotp(() => document.getElementById('totpModal').showModal()));
        document.getElementById('submitTotp')?.addEventListener('click', () => confirmTotp(() => document.getElementById('totpModal').close()));
    </script>
{/literal}
