<div class="card-inner">
    <p class="card-heading">Stripe</p>
    <div class="pay-buttons">
        <button class="btn btn-flat" type="button"
                hx-post="/user/payment/purchase/stripe" hx-swap="none" hx-disabled-elt="this"
                hx-vals='js:{
                    invoice_id: {$invoice->id},
                }'>
            <i class="icon icon-lg">credit_card</i> 银联、Mastercard、Visa
        </button>
    </div>
</div>
