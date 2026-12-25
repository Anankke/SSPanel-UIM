<script src="//{$config['jsdelivr_url']}/npm/jquery/dist/jquery.min.js"></script>

<div class="card-inner">
    <h4>
        支付宝当面付
    </h4>
    <p class="card-heading"></p>
    <div id="f2f-qrcode"></div>
    <button class="btn btn-flat waves-attach" id="f2fpay-button" type="button" onclick="f2fpay();">
        生成付款QR Code
    </button>
</div>

<script>
    function f2fpay() {
        $.ajax({
            type: "POST",
            url: "/user/payment/purchase/f2f",
            dataType: "json",
            data: {
                invoice_id: {$invoice->id},
            },
            success: (data) => {
                if (data.ret === 1) {
                    $('#f2fpay-button').remove();
                    $('#f2f-qrcode')
                        .before('<div class="text-center"><p>手机支付宝扫描支付</p></div>')
                        .after('<div class="text-center my-3"><p>支付成功后请手动刷新页面</p></div>');
                    new QRCode("f2f-qrcode", {
                        text: data.qrcode,
                        width: 200,
                        height: 200,
                        colorDark: '#000000',
                        colorLight: '#ffffff',
                        correctLevel: QRCode.CorrectLevel.H,
                    });
                } else {
                    $('#fail-message').text(data.msg);
                    failDialog.show();
                }
            }
        })
    }
</script>
