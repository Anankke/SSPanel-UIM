<div class="card-inner">
    <p class="card-heading">PayPal</p>
    <div id="paypal-button-container"></div>
</div>

<script src="https://www.paypal.com/sdk/js?client-id={$public_setting['paypal_client_id']}&currency={$public_setting['paypal_currency']}"></script>
<script>
    paypal.Buttons({
        createOrder() {
            return fetch('/user/payment/purchase/paypal', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({
                    invoice_id: {$invoice->id},
                }),
            })
                .then((response) => response.json())
                .then((order) => {
                    if (order.ret === 0) {
                        showResult(false, order.msg);
                        throw new Error(order.msg);
                    }

                    return order.id;
                });
        },
        onApprove() {
            window.location.href = '/user/invoice';
        },
    }).render('#paypal-button-container');
</script>
