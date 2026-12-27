<div class="card-inner">
    <p class="card-heading">支付宝当面付</p>
    <div class="pay-buttons">
        <button class="btn btn-flat" type="button"
                onclick="payByQrCode(this, '{$gateway}', {$invoice->id}{if $encode}, encodeURI{/if})">
            <img src="/images/alipay.svg" alt=""> 支付宝
        </button>
    </div>
    <div class="pay-qrcode" id="{$gateway}-scan" hidden>
        <p>手机支付宝扫描支付</p>
        <div id="{$gateway}-qrcode"></div>
        <p>支付成功后请手动刷新页面</p>
    </div>
</div>

<script src="/assets/js/qrcode.min.js"></script>
