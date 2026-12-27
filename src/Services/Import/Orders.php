<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payback;
use App\Models\Paylist;
use App\Models\Product;
use App\Services\Purchase\Content;
use App\Services\Purchase\Period;
use function array_diff_key;
use function array_flip;
use function bcadd;
use function bccomp;
use function bcsub;
use function count;
use function json_encode;
use const JSON_THROW_ON_ERROR;

/**
 * Paid orders with their invoices, and one running order for everybody who has a plan: renewals and the start of the
 * traffic go by it.
 */
final class Orders
{
    private const ROWS_AT_ONCE = 200;
    private const DAY = 86400;

    /**
     * @var array<string, int> number of the payment => order id
     */
    private array $by_trade_no = [];

    /**
     * @var array<int, true> ids of the users whose plan renews
     */
    private array $renewing = [];

    /**
     * @var array<int, true> ids of the users who have paid for a plan that has not started
     */
    private array $followed = [];

    /**
     * @var list<array<string, mixed>>
     */
    private array $orders = [];

    /**
     * @var list<array<string, mixed>>
     */
    private array $invoices = [];

    /**
     * @var list<array<string, mixed>>
     */
    private array $payments = [];

    /**
     * @param array<int, string> $coupon_codes coupon id => code
     */
    public function __construct(private readonly Shop $shop, private readonly array $coupon_codes, private readonly int $now)
    {
    }

    /**
     * @param list<OldUser> $users
     *
     * @return array{orders: int, given: int, opening: int} how many came over, how many were made for a plan without an order, and
     *     how many of the first are still to be activated
     */
    public function add(OldSite $site, array $users): array
    {
        $with_plan = [];
        $this->renewing = [];

        foreach ($users as $user) {
            if ($user->renews) {
                $this->renewing[$user->id] = true;
            }

            if ($user->hasAccess($this->now)) {
                $with_plan[$user->id] = $user;
            }
        }

        $running = array_flip($this->running($site, $with_plan));
        $given = array_diff_key($with_plan, array_flip($running));
        $last_id = $opening = 0;
        $late = [];

        foreach ($site->orders() as $order) {
            $last_id = $order->id;
            $opening += (int) ($order->opening !== null);

            // The plan that it follows has to have the lower number.
            if ($order->opening !== null && isset($given[$order->user_id])) {
                $late[] = $order;
            } else {
                $this->addOne($order, $order->id, isset($running[$order->id]) ? $with_plan[$running[$order->id]] : null);
            }
        }

        foreach ($given as $user) {
            $last_id += 1;
            $this->give($user, $last_id);
        }

        foreach ($late as $order) {
            $last_id += 1;
            $this->addOne($order, $last_id, null);
        }

        $this->flush();

        return ['orders' => count($this->by_trade_no), 'given' => count($given), 'opening' => $opening];
    }

    /**
     * @param iterable<OldCommission> $commissions
     */
    public function addCommissions(iterable $commissions): int
    {
        $rows = [];
        $count = 0;

        foreach ($commissions as $commission) {
            $rows[] = [
                'total' => $commission->total,
                'userid' => $commission->user_id,
                'ref_by' => $commission->inviter_id,
                'ref_get' => $commission->reward,
                'invoice_id' => $this->by_trade_no[$commission->trade_no] ?? 0,
                'datetime' => $commission->at,
            ];
            $count++;

            if (count($rows) === self::ROWS_AT_ONCE) {
                Rows::add(Payback::class, $rows);
                $rows = [];
            }
        }

        Rows::add(Payback::class, $rows);

        return $count;
    }

    /**
     * The last order of the plan that each user has got. One for a while does not explain a plan without end, or the reverse.
     *
     * @param array<int, OldUser> $users by id
     *
     * @return array<int, int> user id => order id
     */
    private function running(OldSite $site, array $users): array
    {
        $running = [];

        foreach ($site->orders() as $order) {
            $user = $users[$order->user_id] ?? null;

            if ($order->kind === 'plan' && $order->opening !== null) {
                $this->followed[$order->user_id] = true;
            } elseif ($user !== null && $order->kind === 'plan' && $order->plan_id === $user->plan_id
                && ($order->days === OldOrder::LASTING) === ($user->expires_at === null)) {
                $running[$user->id] = $order->id;
            }
        }

        return $running;
    }

    private function addOne(OldOrder $order, int $id, ?OldUser $user): void
    {
        $this->by_trade_no[$order->trade_no] = $id;
        $product = $this->shop->product($order->plan_id, $order->kind === 'reset' ? null : $order->days);
        $days = $order->days === OldOrder::LASTING ? Shop::LASTING_DAYS : $order->days;
        $name = $product->name ?? '旧站的套餐 #' . $order->plan_id;

        [$type, $name, $content] = match ($order->kind) {
            'topup' => ['topup', '余额充值', ['amount' => bcadd($order->price, $order->opening->bonus ?? '0', 2)]],
            'reset' => ['reset', '重置流量（' . $name . '）', []],
            default => ['tabp', $name, null],
        };

        $this->write(
            [
                'id' => $id,
                'user_id' => $order->user_id,
                'product_id' => $type === 'topup' ? 0 : $product->id ?? 0,
                'product_type' => $type,
                'product_name' => $name,
                'product_content' => $content === null
                    ? self::snapshot($product, new Period($days, $order->price))
                    : json_encode($content, JSON_THROW_ON_ERROR),
                'coupon' => $this->coupon_codes[$order->coupon_id] ?? '',
                'price' => $order->price,
                'create_time' => $order->created_at,
                'auto_renew' => (int) (($user !== null || $order->opening !== null) && $type === 'tabp'
                    && $this->renews($order->user_id, $order->plan_id, $order->opening)),
            ],
            $order->paid_at,
            $type === 'tabp' ? $days : null,
            $user,
            $order->opening
        );
        $this->invoice($order, $id, $name, $type);
    }

    /**
     * An order for a plan that nobody paid for: the administrator or a gift card gave it.
     */
    private function give(OldUser $user, int $id): void
    {
        $product = $user->plan_id === null
            ? null
            : $this->shop->product($user->plan_id, $user->expires_at === null ? OldOrder::LASTING : null);
        $days = $user->expires_at === null ? Shop::LASTING_DAYS : $product?->content()->time ?? 30;

        $this->write(
            [
                'id' => $id,
                'user_id' => $user->id,
                'product_id' => $product->id ?? 0,
                'product_type' => 'tabp',
                'product_name' => $product->name ?? ($user->plan_id === null ? '旧站管理员开通' : '旧站的套餐 #' . $user->plan_id),
                'product_content' => self::snapshot($product, new Period($days, '0.00')),
                'coupon' => '',
                'price' => '0.00',
                'create_time' => $this->now,
                'auto_renew' => (int) $this->renews($user->id, (int) $user->plan_id, null),
            ],
            $this->now,
            $days,
            $user
        );
        $this->invoices[] = self::invoiceRow($id, $user->id, 'product', [['旧站开通', '0.00']], '0.00', 'paid_admin', $this->now, $this->now);
    }

    /**
     * Of the plans of a user the last one that he paid for renews, whether it has started or not.
     */
    private function renews(int $user_id, int $plan_id, ?OldOpening $opening): bool
    {
        return isset($this->renewing[$user_id]) && $this->shop->isRenewable($plan_id)
            && ($opening !== null || ! isset($this->followed[$user_id]));
    }

    /**
     * @param array<string, mixed> $row
     * @param int|null $days of a plan, null for anything else
     * @param OldUser|null $user whose plan runs by this order
     * @param OldOpening|null $opening null when the user has got what he paid for
     */
    private function write(array $row, int $paid_at, ?int $days, ?OldUser $user, ?OldOpening $opening = null): void
    {
        $runs = $user !== null && $days !== null;
        // A plan ends its days after update_time: this puts the end where the old site had it.
        $starts_at = $runs && $user->expires_at !== null ? $user->expires_at - $days * self::DAY : $paid_at;

        $this->orders[] = [
            ...$row,
            'status' => match (true) {
                $opening !== null => 'pending_activation',
                $days === null || $runs => 'activated',
                default => 'expired',
            },
            'update_time' => $starts_at,
            'activate_mode' => 'now',
            'renew_notified' => 0,
            'plan_credit' => $opening?->plan_credit,
            'next_reset_at' => $runs && Content::read($row['product_content'])->reset_days > 0 ? (int) $user->next_reset_at : 0,
        ];

        if (count($this->orders) >= self::ROWS_AT_ONCE) {
            $this->flush();
        }
    }

    private function invoice(OldOrder $order, int $id, string $name, string $type): void
    {
        $paid = bcsub($order->price, $order->by_old_plan, 2);
        $by_balance = bcsub($paid, $order->by_gateway, 2);
        $has_gateway = bccomp($order->by_gateway, '0', 2) > 0;
        $lines = [[$name, $order->price]];

        if (bccomp($order->by_old_plan, '0', 2) > 0) {
            $lines[] = ['旧套餐折抵', '-' . $order->by_old_plan];
        }

        if ($has_gateway && bccomp($by_balance, '0', 2) > 0) {
            $lines[] = ['余额部分支付', '-' . $by_balance];
        }

        $this->invoices[] = self::invoiceRow(
            $id,
            $order->user_id,
            $type === 'topup' ? 'topup' : 'product',
            $lines,
            $has_gateway ? $order->by_gateway : $paid,
            $has_gateway ? 'paid_gateway' : 'paid_balance',
            $order->created_at,
            $order->paid_at
        );

        if ($has_gateway) {
            $this->payments[] = [
                'userid' => $order->user_id,
                'total' => $order->by_gateway,
                'status' => 1,
                'invoice_id' => $id,
                'tradeno' => $order->trade_no,
                'gateway' => $order->gateway,
                'datetime' => $order->paid_at,
            ];
        }
    }

    /**
     * An invoice has the number of its order.
     *
     * @param list<array{string, string}> $lines name and price
     *
     * @return array<string, mixed>
     */
    private static function invoiceRow(
        int $id,
        int $user_id,
        string $type,
        array $lines,
        string $price,
        string $status,
        int $created_at,
        int $paid_at
    ): array {
        $content = [];

        foreach ($lines as $index => [$name, $amount]) {
            $content[] = ['content_id' => $index, 'name' => $name, 'price' => $amount];
        }

        return [
            'id' => $id,
            'type' => $type,
            'user_id' => $user_id,
            'order_id' => $id,
            'content' => json_encode($content, JSON_THROW_ON_ERROR),
            'price' => $price,
            'status' => $status,
            'create_time' => $created_at,
            'update_time' => $paid_at,
            'pay_time' => $paid_at,
        ];
    }

    private static function snapshot(?Product $product, Period $bought): string
    {
        $content = $product?->content() ?? Content::read('{}');

        return $content->lasting($product?->period($bought->days) ?? $bought)->toJson('tabp');
    }

    private function flush(): void
    {
        Rows::add(Order::class, $this->orders);
        Rows::add(Invoice::class, $this->invoices);
        Rows::add(Paylist::class, $this->payments);
        $this->orders = [];
        $this->invoices = [];
        $this->payments = [];
    }
}
