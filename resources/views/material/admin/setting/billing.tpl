{include file='admin/setting/header.tpl' title='财务设置' tabs=[
    'gateway' => '网关选择',
    'f2f' => '支付宝当面付',
    'stripe' => 'Stripe',
    'epay' => 'EPay',
    'paypal' => 'PayPal',
    'smogate' => 'Smogate',
    'cryptomus' => 'Cryptomus',
    'activation' => '订单激活'
]}

<div class="tab-pane fade active in" id="gateway">
    {foreach $payment_gateways as $name => $gateway}
        <div class="form-group">
            <div class="checkbox switch">
                <label for="{$gateway}_enable">
                    <input class="access-hide" id="{$gateway}_enable" type="checkbox"{if in_array($gateway, $active_payment_gateway)} checked{/if}><span class="switch-toggle"></span>{$name}
                </label>
            </div>
        </div>
    {/foreach}
</div>

<div class="tab-pane fade" id="f2f">
    {include file='admin/setting/input.tpl' id='f2f_pay_app_id' label='App ID'}
    {include file='admin/setting/input.tpl' id='f2f_pay_pid' label='PID'}
    {include file='admin/setting/input.tpl' id='f2f_pay_public_key' label='支付宝公钥'}
    {include file='admin/setting/input.tpl' id='f2f_pay_private_key' label='应用私钥'}
    {include file='admin/setting/input.tpl' id='f2f_pay_notify_url' label='自定义回调地址（可选）'}
</div>

<div class="tab-pane fade" id="stripe">
    {include file='admin/setting/input.tpl' id='stripe_api_key' label='API Key'}
    {include file='admin/setting/input.tpl' id='stripe_endpoint_secret' label='Endpoint Secret'}
    <div class="form-group">
        <button class="btn btn-brand" type="button"
                hx-post="/admin/setting/billing/set_stripe_webhook" hx-swap="none" hx-disabled-elt="this"
                hx-vals='js:{ stripe_api_key: document.getElementById("stripe_api_key").value }'>Set Webhook</button>
    </div>
    {include file='admin/setting/input.tpl' id='stripe_currency' label='网关货币'}
    {include file='admin/setting/select.tpl' id='stripe_card' label='银行卡支付'}
    {include file='admin/setting/select.tpl' id='stripe_alipay' label='支付宝支付'}
    {include file='admin/setting/select.tpl' id='stripe_wechat' label='微信支付'}
    {include file='admin/setting/input.tpl' id='stripe_min_recharge' label='最低充值限额（整数）'}
    {include file='admin/setting/input.tpl' id='stripe_max_recharge' label='最高充值限额（整数）'}
</div>

<div class="tab-pane fade" id="epay">
    {include file='admin/setting/input.tpl' id='epay_url' label='网关地址'}
    {include file='admin/setting/input.tpl' id='epay_pid' label='商户ID'}
    {include file='admin/setting/input.tpl' id='epay_key' label='商户Key'}
    {include file='admin/setting/input.tpl' id='epay_sign_type' label='签名方式'}
    {include file='admin/setting/select.tpl' id='epay_check_order' label='入账前向网关核对订单' guide='网关要支持 api.php?act=order，网关地址要用 https'}
    {include file='admin/setting/select.tpl' id='epay_alipay' label='支付宝'}
    {include file='admin/setting/select.tpl' id='epay_wechat' label='微信支付'}
    {include file='admin/setting/select.tpl' id='epay_qq' label='QQ钱包'}
    {include file='admin/setting/select.tpl' id='epay_usdt' label='USDT'}
</div>

<div class="tab-pane fade" id="paypal">
    {include file='admin/setting/select.tpl' id='paypal_mode' label='Mode' options=[
        'sandbox' => 'Sandbox',
        'live' => 'Live'
    ]}
    {include file='admin/setting/input.tpl' id='paypal_client_id' label='Client ID'}
    {include file='admin/setting/input.tpl' id='paypal_client_secret' label='Client Secret'}
    <div class="form-group">
        <button class="btn btn-brand" type="button"
                hx-post="/admin/setting/billing/set_paypal_webhook" hx-swap="none" hx-disabled-elt="this"
                hx-vals='js:{
                    paypal_client_id: document.getElementById("paypal_client_id").value,
                    paypal_client_secret: document.getElementById("paypal_client_secret").value,
                }'>Set Webhook</button>
    </div>
    {include file='admin/setting/input.tpl' id='paypal_currency' label='Currency'}
    {include file='admin/setting/input.tpl' id='paypal_locale' label='Language'}
</div>

<div class="tab-pane fade" id="smogate">
    {include file='admin/setting/input.tpl' id='smogate_app_id' label='App ID'}
    {include file='admin/setting/input.tpl' id='smogate_app_secret' label='App Secret'}
</div>

<div class="tab-pane fade" id="cryptomus">
    {include file='admin/setting/input.tpl' id='cryptomus_api_key' label='Api key' type='password' guide='You can find the API key in the settings of your personal account.'}
    {include file='admin/setting/input.tpl' id='cryptomus_uuid' label='UUID' guide='You can find the UUID in the settings of your personal account.'}
    {include file='admin/setting/input.tpl' id='cryptomus_subtract' label='Subtract' type='number' guide='How much commission does the client pay (0-100%)'}
    {include file='admin/setting/input.tpl' id='cryptomus_lifetime' label='Lifetime' type='number' guide='The lifespan of the issued invoice (in seconds)'}
    {include file='admin/setting/input.tpl' id='cryptomus_currency' label='Currency'}
</div>

<div class="tab-pane fade" id="activation">
    {include file='admin/setting/select.tpl' id='activate_immediately' label='订单何时激活' options=['等当前的时间流量包到期', '付款后立即激活']}
    {include file='admin/setting/select.tpl' id='plan_change' label='没到期时买了另一个时间流量包' options=['stack' => '等级相同就累加天数，不同就作废', 'credit' => '旧的作废，没用完的退进余额', 'void' => '旧的作废，不退'] guide='付款后立即激活时才有效。同一个等级里卖几档流量的，不要选累加天数'}
    {include file='admin/setting/select.tpl' id='purchase_resets_traffic' label='购买时间流量包时' options=['在现有流量上增加', '重置为套餐的流量', '没到期时只加天数，流量和重置日不变']}
    {include file='admin/setting/select.tpl' id='enable_day_trade' label='用户可用等级天数换流量' options=['关闭', '开启'] guide='只对按周期重置流量的套餐有效'}
</div>

{include file='admin/setting/footer.tpl' url='/admin/setting/billing'}
