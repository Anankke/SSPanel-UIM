<div class="card-inner">
    <h4>
        支付宝当面付
    </h4>
    <p class="card-heading"></p>
    <div id="smogate-scan" hidden>
        <div class="text-center"><p>支付宝扫描支付</p></div>
        <div id="smogate-qrcode"></div>
        <div class="text-center my-3"><p>付完款，这个页面会自动更新</p></div>
    </div>
    <button class="btn btn-flat waves-attach" type="button" onclick="payByQrCode(this, 'smogate', {$invoice->id}, encodeURI)">
        充值
    </button>
</div>
