<?php

declare(strict_types=1);

use App\Models\Order;
use App\Models\Paylist;
use App\Models\User;
use App\Services\DB;
use App\Services\View;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    View::$beginTime = microtime(true);
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->user = User::find(paymentUser('0')->id);
    $this->user->isLogin = true;
    $GLOBALS['user'] = $this->user;
    $this->waiting = fn (int $id): bool => json_decode((string) $this->get('/user/invoice/' . $id . '/status')->getBody(), true)['waiting'];
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('waits until an invoice is paid or cancelled', function (string $status, bool $waiting) {
    expect(($this->waiting)(paymentInvoice($this->user, '10', $status)->id))->toBe($waiting);
})->with([
    ['unpaid', true],
    ['partially_paid', true],
    ['paid_gateway', false],
    ['cancelled', false],
]);

it('waits until a top-up is in the balance', function () {
    $invoice = paymentInvoice($this->user, '10', 'paid_gateway');
    $invoice->type = 'topup';
    $invoice->save();
    $order = (new Order())->find($invoice->order_id);
    $order->status = 'pending_activation';
    $order->save();

    expect(($this->waiting)($invoice->id))->toBeTrue();

    $order->status = 'activated';
    $order->save();

    expect(($this->waiting)($invoice->id))->toBeFalse();
});

it('says nothing about the invoice of someone else', function () {
    expect(($this->waiting)(paymentInvoice(paymentUser('0'), '10')->id))->toBeFalse();
});

it('watches an invoice whose payment has begun, and the last top-up', function (string $theme) {
    $this->user->theme = $theme;
    $invoice = paymentInvoice($this->user, '10');
    $page = fn (string $path): string => (string) $this->get($path)->getBody();
    $watch = 'watchInvoice(' . $invoice->id . ')';

    expect($page('/user/invoice/' . $invoice->id . '/view'))->toContain('</html>')->not->toContain($watch)
        ->and($page('/user/money'))->toContain('</html>')->not->toContain('watchInvoice');

    Paylist::query()->create(['userid' => $this->user->id, 'total' => 10, 'invoice_id' => $invoice->id, 'tradeno' => 'wait', 'gateway' => 'EPay']);
    $invoice->type = 'topup';
    $invoice->save();

    expect($page('/user/invoice/' . $invoice->id . '/view'))->toContain($watch)
        ->and($page('/user/money'))->toContain($watch);
})->with(['tabler', 'material']);
