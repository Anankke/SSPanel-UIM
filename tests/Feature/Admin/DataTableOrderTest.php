<?php

declare(strict_types=1);

use App\Models\DetectBanLog;
use App\Models\DetectLog;
use App\Models\GiftCard;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payback;
use App\Models\Paylist;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserMoneyLog;
use App\Services\DB;
use App\Services\Purse;
use Psr\Http\Message\ResponseInterface;
use Ramsey\Uuid\Uuid;

const DATATABLE_ORDER_DETECT_LIST_ID = 990001;
const DATATABLE_ORDER_BAN_USER_ID = 990002;
const DATATABLE_ORDER_USER_NAME = 'datatable-order';
const DATATABLE_ORDER_PAYER_ID = 990003;

/**
 * Endpoint => [path, JSON key of the paginator, column keys in display order, search value].
 */
function dataTableOrderEndpoints(): array
{
    return [
        'detect log' => [
            '/admin/detect/log/ajax',
            'logs',
            ['id', 'user_id', 'node_id', 'node_name', 'list_id', 'rule_name', 'datetime'],
            (string) DATATABLE_ORDER_DETECT_LIST_ID,
        ],
        'detect ban log' => [
            '/admin/detect/ban/ajax',
            'bans',
            ['id', 'user_id', 'detect_number', 'ban_time', 'start_time', 'end_time', 'ban_end_time', 'all_detect_number'],
            (string) DATATABLE_ORDER_BAN_USER_ID,
        ],
        'users' => [
            '/admin/user/ajax',
            'users',
            [
                'op', 'id', 'user_name', 'email', 'money', 'ref_by', 'transfer_enable', 'transfer_used', 'class', 'is_admin',
                'is_banned', 'is_inactive', 'reg_date', 'class_expire',
            ],
            DATATABLE_ORDER_USER_NAME,
        ],
        'orders' => [
            '/admin/order/ajax',
            'orders',
            [
                'op', 'id', 'user_id', 'product_id', 'product_type', 'product_name', 'coupon', 'price', 'status', 'create_time',
                'update_time',
            ],
            (string) DATATABLE_ORDER_PAYER_ID,
        ],
        'invoices' => [
            '/admin/invoice/ajax',
            'invoices',
            ['op', 'id', 'user_id', 'order_id', 'price', 'status', 'create_time', 'update_time', 'pay_time'],
            (string) DATATABLE_ORDER_PAYER_ID,
        ],
        'gateway log' => [
            '/admin/gateway/ajax',
            'paylists',
            ['id', 'userid', 'total', 'status', 'gateway', 'tradeno', 'datetime', 'invoice_id'],
            (string) DATATABLE_ORDER_PAYER_ID,
        ],
        'money log' => [
            '/admin/money/ajax',
            'money_logs',
            ['id', 'user_id', 'purse', 'before', 'after', 'amount', 'remark', 'create_time'],
            (string) DATATABLE_ORDER_PAYER_ID,
        ],
        'rebates' => [
            '/admin/payback/ajax',
            'paybacks',
            ['id', 'total', 'userid', 'user_name', 'ref_by', 'ref_user_name', 'ref_get', 'invoice_id', 'datetime'],
            DATATABLE_ORDER_USER_NAME,
        ],
        'tickets' => [
            '/admin/ticket/ajax',
            'tickets',
            ['op', 'id', 'title', 'status', 'type', 'userid', 'datetime'],
            (string) DATATABLE_ORDER_PAYER_ID,
        ],
        'gift cards' => [
            '/admin/giftcard/ajax',
            'giftcards',
            ['op', 'id', 'card', 'balance', 'create_time', 'status', 'use_time', 'use_user'],
            'datatable-card',
        ],
    ];
}

function dataTableOrderSeed(): array
{
    $rows = [];

    foreach ([[5, 30, 1700000300], [3, 10, 1700000100], [5, 20, 1700000200], [1, 40, 1700000050]] as [$user, $node, $time]) {
        $log = new DetectLog();
        $log->user_id = $user;
        $log->node_id = $node;
        $log->list_id = DATATABLE_ORDER_DETECT_LIST_ID;
        $log->datetime = $time;
        $log->save();
        $rows['detect log'][] = ['id' => $log->id, 'user_id' => $user, 'node_id' => $node, 'datetime' => $time];
    }

    foreach ([
        [7, 60, 1700000300, 1700000900, 12],
        [2, 30, 1700000100, 1700000700, 4],
        [7, 10, 1700000200, 1700000400, 30],
        [1, 90, 1700000050, 1700000800, 4],
    ] as [$number, $banTime, $start, $end, $all]) {
        $ban = new DetectBanLog();
        $ban->user_id = DATATABLE_ORDER_BAN_USER_ID;
        $ban->detect_number = $number;
        $ban->ban_time = $banTime;
        $ban->start_time = $start;
        $ban->end_time = $end;
        $ban->all_detect_number = $all;
        $ban->save();
        $rows['detect ban log'][] = [
            'id' => $ban->id,
            'detect_number' => $number,
            'ban_time' => $banTime,
            'start_time' => $start,
            'end_time' => $end,
            'all_detect_number' => $all,
        ];
    }

    foreach ([
        ['carol', 12.5, 990011, 2, 'active', 0, '2026-03-01 00:00:00', '4200000001'],
        ['alice', 100, 990012, 0, 'banned_manual', 0, '2026-01-01 00:00:00', 'alice_im'],
        ['bob', 9, 990011, 2, 'banned_detect', 0, '2026-02-01 00:00:00', ''],
        ['dave', 0, 0, 1, 'active', 1, '2026-04-01 00:00:00', ''],
    ] as [$name, $money, $ref_by, $class, $standing, $inactive, $registered, $contact]) {
        $user = new User();
        $user->user_name = DATATABLE_ORDER_USER_NAME . '-' . $name;
        $user->email = $name . '@datatable-order.example';
        $user->pass = 'x';
        $user->passwd = bin2hex(random_bytes(16));
        $user->uuid = Uuid::uuid4()->toString();
        $user->api_token = bin2hex(random_bytes(32));
        $user->port = random_int(20000, 60000);
        $user->money = $money;
        $user->ref_by = $ref_by;
        $user->class = $class;
        $user->account_standing = $standing;
        $user->is_inactive = $inactive;
        $user->reg_date = $registered;
        $user->im_value = $contact;
        $user->save();
        $rows['users'][] = [
            'id' => $user->id,
            'user_name' => $user->user_name,
            'money' => $money,
            'ref_by' => $ref_by,
            'class' => $class,
            'is_banned' => $standing,
            'reg_date' => $registered,
        ];
    }

    foreach ([
        [990021, 'tabp', 'Monthly', 'spring-26', 12.5, 'activated', 1700000300],
        [990022, 'bandwidth', 'Extra traffic', '', 100, 'pending_payment', 1700000100],
        [990021, 'tabp', 'Monthly', '', 9, 'pending_activation', 1700000200],
        [0, 'topup', '余额充值', '', 30, 'cancelled', 1700000050],
    ] as [$product, $type, $name, $coupon, $price, $status, $time]) {
        $order = new Order();
        $order->user_id = DATATABLE_ORDER_PAYER_ID;
        $order->product_id = $product;
        $order->product_type = $type;
        $order->product_name = $name;
        $order->coupon = $coupon;
        $order->price = $price;
        $order->status = $status;
        $order->create_time = $time;
        $order->update_time = $time;
        $order->save();
        $rows['orders'][] = [
            'id' => $order->id,
            'product_id' => $product,
            'price' => $price,
            'status' => $status,
            'create_time' => $time,
        ];
    }

    foreach ([
        [990031, 12.5, 'paid_gateway', 1700000300],
        [990032, 100, 'unpaid', 0],
        [990033, 9, 'paid_balance', 1700000200],
        [990034, 30, 'cancelled', 0],
    ] as [$order, $price, $status, $paid]) {
        $invoice = new Invoice();
        $invoice->user_id = DATATABLE_ORDER_PAYER_ID;
        $invoice->order_id = $order;
        $invoice->price = $price;
        $invoice->status = $status;
        $invoice->create_time = 1700000000;
        $invoice->update_time = 1700000000;
        $invoice->pay_time = $paid;
        $invoice->save();
        $rows['invoices'][] = ['id' => $invoice->id, 'order_id' => $order, 'price' => $price, 'pay_time' => $paid];
    }

    foreach ([
        [12.5, 1, 'Epay', '4200002026122500001', 990041, 1700000300],
        [100, 0, 'Stripe', 'cs_datatable_a1', 990042, 1700000100],
        [9, 1, 'Stripe', 'cs_datatable_b2', 990043, 1700000200],
        [30, 0, 'Epay', 'datatable-0004', 990044, 1700000050],
    ] as [$total, $status, $gateway, $tradeno, $invoice, $time]) {
        $paylist = new Paylist();
        $paylist->userid = DATATABLE_ORDER_PAYER_ID;
        $paylist->total = $total;
        $paylist->status = $status;
        $paylist->gateway = $gateway;
        $paylist->tradeno = $tradeno;
        $paylist->invoice_id = $invoice;
        $paylist->datetime = $time;
        $paylist->save();
        $rows['gateway log'][] = [
            'id' => $paylist->id,
            'total' => $total,
            'status' => $status,
            'tradeno' => $tradeno,
            'datetime' => $time,
        ];
    }

    foreach ([
        [0, 12.5, 12.5, 'top-up 26'],
        [12.5, 112.5, 100, 'gift card'],
        [112.5, 103.5, -9, '购买商品'],
        [103.5, 133.5, 30, 'Gift from the site'],
    ] as [$before, $after, $amount, $remark]) {
        $log = new UserMoneyLog();
        $log->add(DATATABLE_ORDER_PAYER_ID, $before, $after, $amount, $remark, Purse::Money);
        $rows['money log'][] = ['id' => $log->id, 'before' => $before, 'after' => $after, 'amount' => $amount];
    }

    [$carol, $alice, $bob, $dave] = array_column($rows['users'], 'id');

    foreach ([
        [12.5, $carol, $alice, 1.25, 990051],
        [100, $bob, $alice, 10, 990052],
        [9, $alice, 990061, 0.9, 990053],
        [30, 990062, $dave, 3, 990054],
    ] as [$total, $payer, $referrer, $reward, $invoice]) {
        $payback = new Payback();
        $payback->add($total, $payer, $referrer, $reward, $invoice);
        $rows['rebates'][] = ['id' => $payback->id, 'total' => $total, 'ref_get' => $reward, 'invoice_id' => $invoice];
    }

    foreach ([
        ['Cannot connect', 'open_wait_admin', 'howto', 1700000300],
        ['Paid twice', 'closed', 'billing', 1700000100],
        ['Change of email', 'open_wait_user', 'account', 1700000200],
        ['Unable to connect', 'closed', 'other', 1700000050],
    ] as [$title, $status, $type, $time]) {
        $ticket = new Ticket();
        $ticket->title = $title;
        $ticket->userid = DATATABLE_ORDER_PAYER_ID;
        $ticket->status = $status;
        $ticket->type = $type;
        $ticket->datetime = $time;
        $ticket->save();
        $rows['tickets'][] = ['id' => $ticket->id, 'title' => $title, 'status' => $status, 'datetime' => $time];
    }

    foreach ([
        ['a7', 10, 0, 1700000300, 0],
        ['b3', 100, 1, 1700000100, 990071],
        ['a1', 50, 0, 1700000200, 0],
        ['c9', 5, 1, 1700000050, 990072],
    ] as [$card, $balance, $status, $time, $user]) {
        $gift = new GiftCard();
        $gift->card = 'datatable-card-' . $card;
        $gift->balance = $balance;
        $gift->status = $status;
        $gift->create_time = $time;
        $gift->use_time = 0;
        $gift->use_user = $user;
        $gift->save();
        $rows['gift cards'][] = [
            'id' => $gift->id,
            'card' => $gift->card,
            'balance' => $balance,
            'status' => $status,
            'use_user' => $user,
        ];
    }

    return $rows;
}

function dataTableOrderPayload(string $endpoint, string $column, string $dir): array
{
    [, , $columns, $search] = dataTableOrderEndpoints()[$endpoint];

    return [
        'draw' => '1',
        'start' => '0',
        'length' => '100',
        'search' => ['value' => $search, 'regex' => 'false'],
        'order' => [['column' => $column, 'dir' => $dir]],
        'columns' => array_map(static fn (string $data): array => ['data' => $data], $columns),
    ];
}

function dataTableOrderIds(string $endpoint, ResponseInterface $response): array
{
    $body = json_decode((string) $response->getBody(), true);
    $rows = is_array($body) ? $body[dataTableOrderEndpoints()[$endpoint][1]]['data'] ?? [] : [];

    return array_map('intval', array_column($rows, 'id'));
}

function dataTableOrderExpected(array $rows, string $field, string $dir): array
{
    usort($rows, static function (array $a, array $b) use ($field, $dir): int {
        $cmp = $dir === 'asc' ? $a[$field] <=> $b[$field] : $b[$field] <=> $a[$field];

        return $cmp !== 0 ? $cmp : $b['id'] <=> $a['id'];
    });

    return array_map('intval', array_column($rows, 'id'));
}

beforeEach(function () {
    DB::connection()->beginTransaction();

    $this->previousUser = $GLOBALS['user'] ?? null;
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;

    $this->rows = dataTableOrderSeed();
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

describe('admin DataTables server-side ordering', function () {
    it('orders rows by the requested column', function (string $endpoint, string $field, string $dir) {
        $index = (string) array_search($field, dataTableOrderEndpoints()[$endpoint][2], true);

        $path = dataTableOrderEndpoints()[$endpoint][0];
        $response = $this->post($path, dataTableOrderPayload($endpoint, $index, $dir));

        expect($response->getStatusCode())->toBe(200)
            ->and(dataTableOrderIds($endpoint, $response))
            ->toBe(dataTableOrderExpected($this->rows[$endpoint], $field, $dir));
    })->with([
        ['detect log', 'user_id'],
        ['detect log', 'node_id'],
        ['detect log', 'datetime'],
        ['detect ban log', 'detect_number'],
        ['detect ban log', 'ban_time'],
        ['detect ban log', 'start_time'],
        ['detect ban log', 'end_time'],
        ['detect ban log', 'all_detect_number'],
        ['users', 'user_name'],
        ['users', 'money'],
        ['users', 'class'],
        ['users', 'is_banned'],
        ['users', 'reg_date'],
        ['orders', 'product_id'],
        ['orders', 'price'],
        ['orders', 'status'],
        ['orders', 'create_time'],
        ['invoices', 'order_id'],
        ['invoices', 'price'],
        ['invoices', 'pay_time'],
        ['gateway log', 'total'],
        ['gateway log', 'status'],
        ['gateway log', 'datetime'],
        ['money log', 'before'],
        ['money log', 'amount'],
        ['rebates', 'total'],
        ['rebates', 'ref_get'],
        ['tickets', 'title'],
        ['tickets', 'status'],
        ['tickets', 'datetime'],
        ['gift cards', 'card'],
        ['gift cards', 'balance'],
        ['gift cards', 'status'],
        ['gift cards', 'use_user'],
    ])->with(['asc', 'desc']);

    it('falls back to ordering by id for columns it cannot sort by', function (
        string $endpoint,
        string $column,
        string $dir,
        string $expectedDir
    ) {
        $path = dataTableOrderEndpoints()[$endpoint][0];
        $response = $this->post($path, dataTableOrderPayload($endpoint, $column, $dir));

        expect($response->getStatusCode())->toBe(200)
            ->and(dataTableOrderIds($endpoint, $response))
            ->toBe(dataTableOrderExpected($this->rows[$endpoint], 'id', $expectedDir));
    })->with([
        'detect log default' => ['detect log', '0', 'desc', 'desc'],
        'detect log node_name' => ['detect log', '3', 'asc', 'asc'],
        'detect log rule_name' => ['detect log', '5', 'desc', 'desc'],
        'detect log out of range' => ['detect log', '99', 'asc', 'asc'],
        'detect log non-numeric' => ['detect log', 'name', 'asc', 'asc'],
        'detect log bad dir' => ['detect log', '0', 'sideways', 'desc'],
        'detect ban log default' => ['detect ban log', '0', 'desc', 'desc'],
        'detect ban log ban_end_time' => ['detect ban log', '6', 'asc', 'asc'],
        'detect ban log out of range' => ['detect ban log', '99', 'desc', 'desc'],
        'detect ban log non-numeric' => ['detect ban log', 'name', 'asc', 'asc'],
        'detect ban log bad dir' => ['detect ban log', '0', 'sideways', 'desc'],
        'users default' => ['users', '1', 'asc', 'asc'],
        'users op' => ['users', '0', 'desc', 'desc'],
        'users transfer_used' => ['users', '7', 'asc', 'asc'],
        'orders default' => ['orders', '1', 'desc', 'desc'],
        'orders op' => ['orders', '0', 'asc', 'asc'],
        'invoices default' => ['invoices', '1', 'desc', 'desc'],
        'invoices op' => ['invoices', '0', 'asc', 'asc'],
        'gateway log default' => ['gateway log', '0', 'desc', 'desc'],
        'money log default' => ['money log', '0', 'desc', 'desc'],
        'rebates default' => ['rebates', '0', 'desc', 'desc'],
        'tickets default' => ['tickets', '1', 'desc', 'desc'],
        'tickets op' => ['tickets', '0', 'asc', 'asc'],
        'gift cards default' => ['gift cards', '1', 'desc', 'desc'],
        'gift cards op' => ['gift cards', '0', 'asc', 'asc'],
    ]);
});

describe('admin DataTables server-side paging and search', function () {
    it('sends the asked page and counts all rows that match', function (string $endpoint) {
        $index = (string) array_search('id', dataTableOrderEndpoints()[$endpoint][2], true);
        $payload = ['draw' => '3', 'start' => '2', 'length' => '2'] + dataTableOrderPayload($endpoint, $index, 'asc');
        $response = $this->post(dataTableOrderEndpoints()[$endpoint][0], $payload);
        $body = json_decode((string) $response->getBody(), true);

        expect($response->getStatusCode())->toBe(200)
            ->and(dataTableOrderIds($endpoint, $response))
            ->toBe(array_slice(array_column($this->rows[$endpoint], 'id'), 2, 2))
            ->and($body['draw'])->toEqual(3)
            ->and($body['recordsFiltered'])->toBe(4)
            ->and($body['recordsTotal'])->toBeGreaterThanOrEqual(4);
    })->with(['users', 'orders', 'invoices', 'gateway log', 'money log', 'rebates', 'tickets', 'gift cards']);

    it('finds rows by what the table shows', function (string $endpoint, string $search, array $found) {
        $index = (string) array_search('id', dataTableOrderEndpoints()[$endpoint][2], true);
        $payload = ['search' => ['value' => $search]] + dataTableOrderPayload($endpoint, $index, 'desc');
        $response = $this->post(dataTableOrderEndpoints()[$endpoint][0], $payload);
        $ids = array_column($this->rows[$endpoint], 'id');

        expect($response->getStatusCode())->toBe(200)
            ->and(array_values(array_intersect($ids, dataTableOrderIds($endpoint, $response))))
            ->toBe(array_map(static fn (int $row): int => $ids[$row], $found));
    })->with([
        'user name' => ['users', 'ORDER-alice', [1]],
        'user email' => ['users', 'bob@datatable', [2]],
        'user contact' => ['users', '4200000001', [0]],
        'user inviter' => ['users', '990011', [0, 2]],
        'banned or inactive user' => ['users', '是', [1, 2, 3]],
        'order product name' => ['orders', 'monthly', [0, 2]],
        'order coupon' => ['orders', 'spring-26', [0]],
        'order product id' => ['orders', '990022', [1]],
        'order product type' => ['orders', '充值', [3]],
        'order status' => ['orders', '激活', [0, 2]],
        'order unknown number' => ['orders', '4200002026122500001', []],
        'invoice order id' => ['invoices', '990033', [2]],
        'invoice status' => ['invoices', '已支付', [0, 2]],
        'invoice unpaid' => ['invoices', '未支付', [1]],
        'gateway trade number' => ['gateway log', '4200002026122500001', [0]],
        'gateway name' => ['gateway log', 'stripe', [1, 2]],
        'gateway invoice id' => ['gateway log', '990044', [3]],
        'gateway status' => ['gateway log', '已支付', [0, 2]],
        'money remark' => ['money log', 'gift', [1, 3]],
        'rebate user name' => ['rebates', 'datatable-order-alice', [0, 1, 2]],
        'rebate invoice id' => ['rebates', '990054', [3]],
        'ticket title' => ['tickets', 'connect', [0, 3]],
        'ticket status' => ['tickets', '已结单', [1, 3]],
        'ticket type' => ['tickets', '其他', [3]],
        'gift card' => ['gift cards', 'CARD-a', [0, 2]],
        'gift card user' => ['gift cards', '990071', [1]],
        'gift card status' => ['gift cards', '未使用', [0, 2]],
    ]);

    it('reads the names of the rebates with the page', function () {
        $list = function (string $length): array {
            DB::connection()->flushQueryLog();
            $payload = ['length' => $length] + dataTableOrderPayload('rebates', '0', 'asc');
            $body = json_decode((string) $this->post('/admin/payback/ajax', $payload)->getBody(), true);
            $names = array_map(
                static fn (array $row): array => [$row['user_name'], $row['ref_user_name']],
                $body['paybacks']['data']
            );

            return [$names, count(DB::connection()->getQueryLog())];
        };

        DB::connection()->enableQueryLog();
        [$names, $queries] = $list('4');
        [, $queriesForOne] = $list('1');
        DB::connection()->disableQueryLog();

        expect($names)->toBe([
            ['datatable-order-carol', 'datatable-order-alice'],
            ['datatable-order-bob', 'datatable-order-alice'],
            ['datatable-order-alice', '已注销'],
            ['已注销', 'datatable-order-dave'],
        ])->and($queries)->toBe($queriesForOne);
    });

    it('leaves the time of an unpaid attempt empty', function () {
        Paylist::query()->where('userid', DATATABLE_ORDER_PAYER_ID)->limit(1)->update(['status' => 0, 'datetime' => 0]);
        $response = $this->post('/admin/gateway/ajax', dataTableOrderPayload('gateway log', '0', 'asc'));
        $times = array_column(json_decode((string) $response->getBody(), true)['paylists']['data'], 'datetime');

        expect($times)->toContain('')->and(implode($times))->not->toContain('1970');
    });

    it('names no date for an invoice nobody paid and a card nobody used', function (string $endpoint, string $field, array $dates) {
        GiftCard::query()->where('card', 'datatable-card-b3')->update(['use_time' => 1700000500]);
        $response = $this->post(dataTableOrderEndpoints()[$endpoint][0], dataTableOrderPayload($endpoint, '1', 'asc'));
        $shown = array_column(json_decode((string) $response->getBody(), true)[dataTableOrderEndpoints()[$endpoint][1]]['data'], $field);

        expect($shown)->toBe(array_map(static fn (int $time): string => $time === 0 ? '-' : date('Y-m-d H:i:s', $time), $dates));
    })->with([
        ['invoices', 'pay_time', [1700000300, 0, 1700000200, 0]],
        ['gift cards', 'use_time', [0, 1700000500, 0, 0]],
    ]);

    it('sends the columns of the user list only', function () {
        $response = $this->post('/admin/user/ajax', dataTableOrderPayload('users', '1', 'asc'));

        expect(array_keys(json_decode((string) $response->getBody(), true)['users']['data'][0]))
            ->toEqualCanonicalizing([...dataTableOrderEndpoints()['users'][2], 'u', 'd', 'account_standing']);
    });
});
