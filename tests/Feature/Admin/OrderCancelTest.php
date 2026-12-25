<?php

declare(strict_types=1);

use App\Models\Invoice;
use App\Models\User;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    $this->previousUser = $GLOBALS['user'] ?? null;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('gives back all that was paid for a cancelled order', function (string $balance, string $left, string $status) {
    $user = User::find(paymentUser($balance)->id);
    $user->is_admin = 1;
    $user->isLogin = true;
    $GLOBALS['user'] = $user;
    $invoice = paymentInvoice($user, '10');

    $this->post('/user/invoice/pay_balance', ['invoice_id' => (string) $invoice->id]);

    expect(User::find($user->id)->money)->toBe((float) $left)
        ->and($invoice->fresh()->status)->toBe($status);

    Invoice::where('id', $invoice->id)->where('status', 'partially_paid')->update(['status' => 'paid_gateway']);
    $this->post('/admin/order/' . $invoice->order_id . '/cancel');

    expect($invoice->fresh()->status)->toBe('refunded_balance')
        ->and(User::find($user->id)->money)->toBe((float) $left + 10);
})->with([
    'from the balance alone' => ['12', '2', 'paid_balance'],
    'from the balance and a gateway' => ['4', '0', 'partially_paid'],
]);
