<div class="card-inner">
    <p class="card-heading">在线支付</p>
    <div class="pay-buttons">
        {foreach [
            ['setting' => 'epay_alipay', 'type' => 'alipay', 'image' => 'alipay', 'title' => '支付宝'],
            ['setting' => 'epay_wechat', 'type' => 'wxpay', 'image' => 'wechat', 'title' => '微信支付'],
            ['setting' => 'epay_qq', 'type' => 'qqpay', 'image' => 'qq', 'title' => 'QQ 钱包'],
            ['setting' => 'epay_usdt', 'type' => 'usdt', 'image' => 'tether', 'title' => 'USDT']
        ] as $channel}
            {if $public_setting[$channel['setting']]}
                <button class="btn btn-flat" type="button"
                        hx-post="/user/payment/purchase/epay" hx-swap="none" hx-disabled-elt="this"
                        hx-vals='js:{
                            invoice_id: {$invoice->id},
                            type: "{$channel['type']}",
                        }'>
                    <img src="/images/{$channel['image']}.svg" alt=""> {$channel['title']}
                </button>
            {/if}
        {/foreach}
    </div>
</div>
