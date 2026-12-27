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
        <p>付完款，这个页面会自动更新</p>
    </div>
</div>

<script src="/assets/js/qrcode.min.js"></script>
