{include file='admin/header.tpl'}

<div class="page-wrapper">
    <div class="container-xl">
        <div class="page-header d-print-none text-white">
            <div class="row align-items-center">
                <div class="col">
                    <h2 class="page-title">
                        <span class="home-title">财务设置</span>
                    </h2>
                    <div class="page-pretitle my-3">
                        <span class="home-subtitle">设置站点的财务系统</span>
                    </div>
                </div>
                <div class="col-auto ms-auto d-print-none">
                    <div class="btn-list">
                        <a id="save-setting" href="#" class="btn btn-primary">
                            <i class="icon ti ti-device-floppy"></i>
                            保存
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="page-body">
        <div class="container-xl">
            <div class="row row-deck row-cards">
                <div class="col-md-12">
                    <div class="card">
                        <div class="card-header">
                            <ul class="nav nav-tabs card-header-tabs" data-bs-toggle="tabs">
                                <li class="nav-item">
                                    <a href="#gateway" class="nav-link active" data-bs-toggle="tab">网关选择</a>
                                </li>
                                <li class="nav-item">
                                    <a href="#f2f" class="nav-link" data-bs-toggle="tab">支付宝当面付</a>
                                </li>
                                <li class="nav-item">
                                    <a href="#stripe" class="nav-link" data-bs-toggle="tab">Stripe</a>
                                </li>
                                <li class="nav-item">
                                    <a href="#epay" class="nav-link" data-bs-toggle="tab">EPay</a>
                                </li>
                                <li class="nav-item">
                                    <a href="#paypal" class="nav-link" data-bs-toggle="tab">PayPal</a>
                                </li>
                                <li class="nav-item">
                                    <a href="#smogate" class="nav-link" data-bs-toggle="tab">Smogate</a>
                                </li>
                                <li class="nav-item">
                                    <a href="#cryptomus" class="nav-link" data-bs-toggle="tab">Cryptomus</a>
                                </li>
                                <li class="nav-item">
                                    <a href="#activation" class="nav-link" data-bs-toggle="tab">订单激活</a>
                                </li>
                            </ul>
                        </div>
                        <div class="card-body">
                            <div class="tab-content">
                                <div class="tab-pane active show" id="gateway">
                                    {foreach $payment_gateways as $key => $value}
                                    <div class="form-group mb-3 row">
                                        <div class="row align-items-center">
                                            <label class="form-label col col-form-label">{$key}</label>
                                            <label class="col-auto ms-auto form-check form-check-single form-switch">
                                                <input id="{$value}_enable" class="form-check-input" type="checkbox"
                                                       {if in_array($value, $active_payment_gateway)}checked="" {/if}>
                                            </label>
                                        </div>
                                    </div>
                                    {/foreach}
                                </div>
                                <div class="tab-pane" id="f2f">
                                    <div class="card-body">
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">App ID</label>
                                            <div class="col">
                                                <input id="f2f_pay_app_id" type="text" class="form-control"
                                                       value="{$settings['f2f_pay_app_id']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">PID</label>
                                            <div class="col">
                                                <input id="f2f_pay_pid" type="text" class="form-control"
                                                       value="{$settings['f2f_pay_pid']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">支付宝公钥</label>
                                            <div class="col">
                                                <input id="f2f_pay_public_key" type="text" class="form-control"
                                                       value="{$settings['f2f_pay_public_key']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">应用私钥</label>
                                            <div class="col">
                                                <input id="f2f_pay_private_key" type="text" class="form-control"
                                                       value="{$settings['f2f_pay_private_key']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">自定义回调地址（可选）</label>
                                            <div class="col">
                                                <input id="f2f_pay_notify_url" type="text" class="form-control"
                                                       value="{$settings['f2f_pay_notify_url']}">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="tab-pane" id="stripe">
                                    <div class="card-body">
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">API Key</label>
                                            <div class="col">
                                                <input id="stripe_api_key" type="text" class="form-control"
                                                       value="{$settings['stripe_api_key']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">Endpoint Secret</label>
                                            <div class="col">
                                                <input id="stripe_endpoint_secret" type="text" class="form-control"
                                                       value="{$settings['stripe_endpoint_secret']}">
                                            </div>
                                            <div class="col-auto">
                                                <button class="btn btn-primary"
                                                        hx-post="/admin/setting/billing/set_stripe_webhook" hx-swap="none"
                                                        hx-vals='js:{
                                                            stripe_api_key: document.getElementById("stripe_api_key").value
                                                        }'>
                                                    Set Webhook
                                                </button>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">网关货币</label>
                                            <div class="col">
                                                <input id="stripe_currency" type="text" class="form-control"
                                                       value="{$settings['stripe_currency']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">银行卡支付</label>
                                            <div class="col">
                                                <select id="stripe_card" class="col form-select"
                                                        value="{$settings['stripe_card']}">
                                                    <option value="0">停用</option>
                                                    <option value="1" {if $settings['stripe_card']}selected{/if}>启用
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">支付宝支付</label>
                                            <div class="col">
                                                <select id="stripe_alipay" class="col form-select"
                                                        value="{$settings['stripe_alipay']}">
                                                    <option value="0">停用</option>
                                                    <option value="1" {if $settings['stripe_alipay']}selected{/if}>
                                                        启用
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">微信支付</label>
                                            <div class="col">
                                                <select id="stripe_wechat" class="col form-select"
                                                        value="{$settings['stripe_wechat']}">
                                                    <option value="0">停用</option>
                                                    <option value="1" {if $settings['stripe_wechat']}selected{/if}>
                                                        启用
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">最低充值限额（整数）</label>
                                            <div class="col">
                                                <input id="stripe_min_recharge" type="text" class="form-control"
                                                       value="{$settings['stripe_min_recharge']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">最高充值限额（整数）</label>
                                            <div class="col">
                                                <input id="stripe_max_recharge" type="text" class="form-control"
                                                       value="{$settings['stripe_max_recharge']}">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="tab-pane" id="epay">
                                    <div class="card-body">
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">网关地址</label>
                                            <div class="col">
                                                <input id="epay_url" type="text" class="form-control"
                                                       value="{$settings['epay_url']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">商户ID</label>
                                            <div class="col">
                                                <input id="epay_pid" type="text" class="form-control"
                                                       value="{$settings['epay_pid']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">商户Key</label>
                                            <div class="col">
                                                <input id="epay_key" type="text" class="form-control"
                                                       value="{$settings['epay_key']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">签名方式</label>
                                            <div class="col">
                                                <input id="epay_sign_type" type="text" class="form-control"
                                                       value="{$settings['epay_sign_type']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">入账前向网关核对订单</label>
                                            <div class="col">
                                                <select id="epay_check_order" class="col form-select">
                                                    <option value="0">关闭</option>
                                                    <option value="1" {if $settings['epay_check_order']|default:false}selected{/if}>开启</option>
                                                </select>
                                                <small class="form-hint">网关要支持 api.php?act=order，网关地址要用 https</small>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">支付宝</label>
                                            <div class="col">
                                                <select id="epay_alipay" class="col form-select"
                                                        value="{$settings['epay_alipay']}">
                                                    <option value="0">停用</option>
                                                    <option value="1" {if $settings['epay_alipay']}selected{/if}>启用
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">微信支付</label>
                                            <div class="col">
                                                <select id="epay_wechat" class="col form-select"
                                                        value="{$settings['epay_wechat']}">
                                                    <option value="0">停用</option>
                                                    <option value="1" {if $settings['epay_wechat']}selected{/if}>启用
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">QQ钱包</label>
                                            <div class="col">
                                                <select id="epay_qq" class="col form-select"
                                                        value="{$settings['epay_qq']}">
                                                    <option value="0">停用</option>
                                                    <option value="1" {if $settings['epay_qq']}selected{/if}>启用
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">USDT</label>
                                            <div class="col">
                                                <select id="epay_usdt" class="col form-select"
                                                        value="{$settings['epay_usdt']}">
                                                    <option value="0">停用</option>
                                                    <option value="1" {if $settings['epay_usdt']}selected{/if}>启用
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="tab-pane" id="paypal">
                                    <div class="card-body">
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">Mode</label>
                                            <div class="col">
                                                <select id="paypal_mode" class="col form-select"
                                                        value="{$settings['paypal_mode']}">
                                                    <option value="sandbox">Sandbox</option>
                                                    <option value="live"
                                                            {if $settings['paypal_mode'] === 'live'}selected{/if}>Live
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">Client ID</label>
                                            <div class="col">
                                                <input id="paypal_client_id" type="text" class="form-control"
                                                       value="{$settings['paypal_client_id']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">Client Secret</label>
                                            <div class="col">
                                                <input id="paypal_client_secret" type="text" class="form-control"
                                                       value="{$settings['paypal_client_secret']}">
                                            </div>
                                            <div class="col-auto">
                                                <button class="btn btn-primary"
                                                        hx-post="/admin/setting/billing/set_paypal_webhook" hx-swap="none"
                                                        hx-vals='js:{
                                                            paypal_client_id: document.getElementById("paypal_client_id").value,
                                                            paypal_client_secret: document.getElementById("paypal_client_secret").value,
                                                        }'>
                                                    Set Webhook
                                                </button>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">Currency</label>
                                            <div class="col">
                                                <input id="paypal_currency" type="text" class="form-control"
                                                       value="{$settings['paypal_currency']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">Language</label>
                                            <div class="col">
                                                <input id="paypal_locale" type="text" class="form-control"
                                                       value="{$settings['paypal_locale']}">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="tab-pane" id="smogate">
                                    <div class="card-body">
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">App ID</label>
                                            <div class="col">
                                                <input id="smogate_app_id" type="text" class="form-control"
                                                       value="{$settings['smogate_app_id']}">
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">App Secret</label>
                                            <div class="col">
                                                <input id="smogate_app_secret" type="text" class="form-control"
                                                       value="{$settings['smogate_app_secret']}">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="tab-pane" id="cryptomus">
                                    <div class="card-body">
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">Api key</label>
                                            <div class="col">
                                                <input id="cryptomus_api_key" type="password" class="form-control"
                                                       value="{$settings['cryptomus_api_key']}">
                                                <span>You can find the API key in the settings of your personal account.</span>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">UUID</label>
                                            <div class="col">
                                                <input id="cryptomus_uuid" type="text" class="form-control"
                                                       value="{$settings['cryptomus_uuid']}">
                                                <span>You can find the UUID in the settings of your personal account.</span>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">Subtract</label>
                                            <div class="col">
                                                <input id="cryptomus_subtract" type="number" class="form-control"
                                                       value="{$settings['cryptomus_subtract']}">
                                                <span>How much commission does the client pay (0-100%)</span>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">Lifetime</label>
                                            <div class="col">
                                                <input id="cryptomus_lifetime" type="number" class="form-control"
                                                       value="{$settings['cryptomus_lifetime']}">
                                                <span>The lifespan of the issued invoice.(In seconds)</span>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">Currency</label>
                                            <div class="col">
                                                <input id="cryptomus_currency" type="text" class="form-control"
                                                       value="{$settings['cryptomus_currency']}">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="tab-pane" id="activation">
                                    <div class="card-body">
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">订单何时激活</label>
                                            <div class="col">
                                                <select id="activate_immediately" class="col form-select">
                                                    <option value="0" {if ! $settings['activate_immediately']}selected{/if}>等当前的时间流量包到期</option>
                                                    <option value="1" {if $settings['activate_immediately']}selected{/if}>付款后立即激活</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">没到期时买了另一个时间流量包</label>
                                            <div class="col">
                                                <select id="plan_change" class="col form-select">
                                                    <option value="stack" {if $settings['plan_change'] === 'stack'}selected{/if}>等级相同就累加天数，不同就作废</option>
                                                    <option value="credit" {if $settings['plan_change'] === 'credit'}selected{/if}>旧的作废，没用完的退进余额</option>
                                                    <option value="void" {if $settings['plan_change'] === 'void'}selected{/if}>旧的作废，不退</option>
                                                </select>
                                                <small class="form-hint">付款后立即激活时才有效。同一个等级里卖几档流量的，不要选累加天数</small>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">购买时间流量包时</label>
                                            <div class="col">
                                                <select id="purchase_resets_traffic" class="col form-select">
                                                    <option value="0" {if $settings['purchase_resets_traffic'] === 0}selected{/if}>在现有流量上增加</option>
                                                    <option value="1" {if $settings['purchase_resets_traffic'] === 1}selected{/if}>重置为套餐的流量</option>
                                                    <option value="2" {if $settings['purchase_resets_traffic'] === 2}selected{/if}>没到期时只加天数，流量和重置日不变</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 row">
                                            <label class="form-label col-3 col-form-label">用户可用等级天数换流量</label>
                                            <div class="col">
                                                <select id="enable_day_trade" class="col form-select">
                                                    <option value="0" {if ! $settings['enable_day_trade']}selected{/if}>关闭</option>
                                                    <option value="1" {if $settings['enable_day_trade']}selected{/if}>开启</option>
                                                </select>
                                                <small class="form-hint">只对按周期重置流量的套餐有效</small>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <script>
            $("#save-setting").click(function () {
                $.ajax({
                    url: '/admin/setting/billing',
                    type: 'POST',
                    dataType: "json",
                    data: {
                        {foreach $update_field as $key}
                            {$key}: $('#{$key}').val(),
                        {/foreach}
                        {foreach $payment_gateways as $key => $value}
                            {$value}: $("#{$value}_enable").is(":checked"),
                        {/foreach}
                    },
                    success: function (data) {
                        if (data.ret === 1) {
                            $('#success-message').text(data.msg);
                            successDialog.show();
                        } else {
                            $('#fail-message').text(data.msg);
                            failDialog.show();
                        }
                    }
                })
            });
        </script>

{include file='admin/footer.tpl'}
