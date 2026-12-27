<div class="card-inner">
    <p class="card-heading">Cryptomus</p>
    <div class="pay-buttons">
        <button class="btn btn-flat" type="button"
                hx-post="/user/payment/purchase/cryptomus" hx-swap="none" hx-disabled-elt="this"
                hx-vals='js:{
                    price: {$invoice->price},
                    invoice_id: {$invoice->id},
                    type: "cryptomus"
                }'>
            <i class="icon icon-lg">currency_bitcoin</i> 加密货币
        </button>
    </div>
</div>
