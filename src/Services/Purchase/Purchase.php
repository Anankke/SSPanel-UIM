<?php

declare(strict_types=1);

namespace App\Services\Purchase;

use App\Models\Config;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Paylist;
use App\Models\Product;
use App\Models\User;
use App\Models\UserCoupon;
use App\Models\UserMoneyLog;
use App\Services\DB;
use App\Services\Entitlement;
use App\Services\NoticeLink;
use App\Services\Purse;
use App\Services\Reward;
use App\Services\Wallet;
use App\Utils\Tools;
use Illuminate\Database\Eloquent\Builder;
use Throwable;
use function bccomp;
use function bcsub;
use function count;
use function htmlspecialchars;
use function in_array;
use function intdiv;
use function json_decode;
use function max;
use function sprintf;
use function strtotime;
use function time;

/**
 * The only writer of the status of orders, invoices and payments, besides Refund for what has been activated.
 *
 * Every method is one transaction that may run again after a deadlock, so nothing in it may reach outside the database.
 * Rows are locked in the order order, invoice, paylist, user (by id), product, user_coupon, and before the first
 * plain read: that read fixes what all later plain reads of the transaction see.
 */
final class Purchase
{
    private const UNPAID_FOR = 86400;
    // A user who tops up after a failed renewal gets this long to buy something else first.
    private const TOPUP_GRACE = 600;

    /**
     * @throws Refused
     */
    public static function create(
        int $user_id,
        int $product_id,
        string $coupon_code,
        bool $auto_renew = false,
        ?int $days = null
    ): Invoice {
        $plans = self::plansOf($user_id);
        $mode = self::activateMode();

        $invoice = DB::connection()->transaction(static function () use (
            $user_id,
            $product_id,
            $coupon_code,
            $auto_renew,
            $days,
            $plans,
            $mode
        ): Invoice {
            Order::findAllLocked($plans);
            $user = User::findLocked($user_id) ?? throw new Refused('用户不存在');
            $product = Product::findLocked($product_id);

            if ($user->is_shadow_banned || ! $product?->status || $product->stock === 0) {
                throw new Refused('商品不存在或库存不足');
            }

            $period = $product->period($days) ?? throw new Refused('这个周期已经不卖了，请刷新页面重新选');
            $quote = Quote::of($user, $product, $period, $coupon_code);
            self::checkProductLimit($user, $product);

            $product->increment('sale_count', 1, $product->stock > 0 ? ['stock' => $product->stock - 1] : []);
            $quote->coupon?->increment('use_count');

            [$order, $invoice] = self::place([
                ...self::boughtBy($user, $product, $period),
                'coupon' => $quote->coupon->code ?? '',
                'price' => $quote->price,
                'activate_mode' => $mode,
                'auto_renew' => (int) ($auto_renew && $product->canAutoRenew()),
            ], 'product', [[self::lineOf($product, $period), $period->price]]);

            self::addOwnDiscount($invoice, $user, $quote);

            if ($quote->coupon !== null) {
                $invoice->addLine('优惠码 ' . $quote->coupon->code, '-' . $quote->discount);
                $invoice->save();
            }

            if (bccomp($quote->price, '0', 2) === 0) {
                self::settle($order, $invoice, 'paid_gateway');
            }

            return $invoice;
        }, 3);

        if ($invoice->isPaid()) {
            self::startPaid($user_id);
        }

        return $invoice;
    }

    public static function createTopup(int $user_id, string $amount): Invoice
    {
        $mode = self::activateMode();

        return DB::connection()->transaction(static fn (): Invoice => self::place([
            'user_id' => $user_id,
            'product_id' => 0,
            'product_type' => 'topup',
            'product_name' => '余额充值',
            'product_content' => Content::of('topup', ['amount' => $amount])->toJson('topup'),
            'coupon' => '',
            'price' => $amount,
            'activate_mode' => $mode,
        ], 'topup', [['余额充值', $amount]])[1], 3);
    }

    /**
     * Has the traffic of the plan that the user is on start over, at the price of now. The plan goes on as before.
     *
     * @throws Refused
     */
    public static function createReset(int $user_id): Invoice
    {
        return DB::connection()->transaction(static function () use ($user_id): Invoice {
            $user = User::findLocked($user_id) ?? throw new Refused('用户不存在');
            $product = $user->is_shadow_banned ? null : PlanValue::resettable($user);

            if ($product === null) {
                throw new Refused('现在的套餐不能单独重置流量');
            }

            $price = $product->content()->reset_price ?? '0';
            $quote = Quote::withoutCoupon($user->discount, $price);
            $name = '重置流量（' . $product->name . '）';

            [$order, $invoice] = self::place([
                'user_id' => $user->id,
                'product_id' => $product->id,
                'product_type' => 'reset',
                'product_name' => $name,
                'product_content' => '{}',
                'coupon' => '',
                'price' => $quote->price,
                'activate_mode' => 'now',
            ], 'product', [[$name, $price]]);
            self::addOwnDiscount($invoice, $user, $quote);

            if (bccomp($quote->price, '0', 2) === 0) {
                self::settle($order, $invoice, 'paid_gateway');
            }

            return $invoice;
        }, 3);
    }

    /**
     * Records that a gateway is about to be asked for the price of this invoice.
     *
     * @param string $amount the price as the gateway is asked for it, in its unit of the currency
     *
     * @throws Refused
     */
    public static function startPayment(
        Invoice $seen,
        int $payer_id,
        string $gateway,
        string $amount,
        string $currency
    ): Paylist {
        return DB::connection()->transaction(static function () use (
            $seen,
            $payer_id,
            $gateway,
            $amount,
            $currency
        ): Paylist {
            $invoice = Invoice::findLocked($seen->id);

            if ($invoice?->acceptsPayment() !== true) {
                throw new Refused('账单已支付或已取消');
            }

            if (bccomp($invoice->price, $seen->price, 2) !== 0) {
                throw new Refused('账单金额已变化，请刷新页面后重试');
            }

            return Paylist::query()->create([
                'userid' => $payer_id,
                'total' => $invoice->price,
                'invoice_id' => $invoice->id,
                'tradeno' => Tools::genRandomChar(20),
                'gateway' => $gateway,
                'asked_amount' => $amount,
                'asked_currency' => $currency,
            ]);
        }, 3);
    }

    public static function gatewayPaid(Paylist $attempt): void
    {
        $seen = Invoice::onWriteConnection()->find($attempt->invoice_id);
        $plans = self::plansOf($seen?->user_id);
        $ref_by = (int) User::query()->where('id', $attempt->userid)->value('ref_by');
        $rewarded = $ref_by > 0 && Config::obtain('invite_mode') === 'reward';

        DB::connection()->transaction(static function () use ($attempt, $seen, $plans, $ref_by, $rewarded): void {
            $order = self::lockOrder($seen?->order_id, $plans);
            $invoice = Invoice::findLocked($attempt->invoice_id);
            $paylist = Paylist::findLocked($attempt->id);

            // 每笔支付只入账一次，网关重复通知时不再处理
            if ($paylist?->status !== 0) {
                return;
            }

            // 先锁用户行，再数这个用户发过几次返利
            $users = User::findAllLocked([$paylist->userid, $ref_by, $order?->user_id]);
            $first = ! Paylist::query()->where('userid', $paylist->userid)->where('status', 1)->exists();

            $paylist->datetime = time();
            $paylist->status = 1;
            $paylist->save();

            $total = $paylist->total;

            if ($invoice?->acceptsPayment() === true
                && $order?->status === 'pending_payment'
                && bccomp($total, $invoice->price, 2) >= 0) {
                self::settle($order, $invoice, 'paid_gateway');
                $extra = bcsub($total, $invoice->price, 2);
                $remark = '超额支付账单 #' . $invoice->id;
            } else {
                $extra = $total;
                $remark = '账单 #' . $paylist->invoice_id . ' 已不收款，支付 ' . $paylist->tradeno . ' 转入余额';
            }

            // 付款的账号可能已经删了，钱没有地方退，只记下这笔支付
            if ($users->find($paylist->userid) === null) {
                return;
            }

            if (bccomp($extra, '0', 2) > 0) {
                Wallet::credit($paylist->userid, $extra, $remark);
            }

            if ($first && $ref_by > 0) {
                Reward::issueFirstPaymentReward($ref_by);
            }

            if ($rewarded && $invoice !== null) {
                Reward::issuePaybackReward($paylist->userid, $ref_by, $invoice->price, $invoice->id);
            }
        }, 3);

        self::startPaid($seen?->user_id);
    }

    /**
     * Pays as much of the invoice as the balance covers and returns the invoice after it.
     *
     * @param bool $in_part whether a balance that does not cover all of it may be used up
     *
     * @throws Refused
     */
    public static function payWithBalance(Invoice $seen, bool $in_part = true): Invoice
    {
        if ($seen->type === 'topup') {
            throw new Refused('该账单不支持使用余额支付');
        }

        $plans = self::plansOf($seen->user_id);

        $after = DB::connection()->transaction(static function () use ($seen, $plans, $in_part): Invoice {
            $order = self::lockOrder($seen->order_id, $plans);
            $invoice = Invoice::findLocked($seen->id);
            $user = User::findLocked($seen->user_id) ?? throw new Refused('用户不存在');

            if ($user->is_shadow_banned) {
                throw new Refused('支付失败，请稍后再试');
            }

            if ($invoice?->acceptsPayment() !== true || $order?->status !== 'pending_payment') {
                throw new Refused('账单已支付或已取消');
            }

            $money = sprintf('%.2F', $user->money);
            $price = $invoice->price;

            if (bccomp($money, $price, 2) >= 0) {
                Wallet::debit($user->id, $price, '支付账单 #' . $invoice->id);
                self::settle($order, $invoice, 'paid_balance');

                return $invoice;
            }

            $lacking = PlanValue::lacking($user, $price, PlanValue::returnedFor($user, $order));

            // What is left of the plan that ends comes in as the new one starts.
            if ($lacking === null) {
                self::settle($order, $invoice, 'paid_balance');
                Wallet::debit($user->id, $price, '支付账单 #' . $invoice->id);

                return $invoice;
            }

            if (! $in_part || bccomp($money, '0', 2) <= 0) {
                throw new Refused('余额不足，还差 ' . $lacking . ' 元');
            }

            Wallet::debit($user->id, $money, '支付账单 #' . $invoice->id);
            $invoice->addLine('余额部分支付', '-' . $money);
            $invoice->price = bcsub($price, $money, 2);
            $invoice->status = 'partially_paid';
            $invoice->pay_time = time();
            $invoice->update_time = time();
            $invoice->save();

            return $invoice;
        }, 3);

        if ($after->isPaid()) {
            self::startPaid($seen->user_id);
        }

        return $after;
    }

    /**
     * @throws Refused
     */
    public static function markPaid(int $invoice_id): void
    {
        $seen = Invoice::query()->find($invoice_id);
        $plans = self::plansOf($seen?->user_id);

        DB::connection()->transaction(static function () use ($invoice_id, $seen, $plans): void {
            $order = self::lockOrder($seen?->order_id, $plans);
            $invoice = Invoice::findLocked($invoice_id);

            if ($order === null || $invoice === null) {
                throw new Refused('账单不存在');
            }

            if ($invoice->isPaid()) {
                throw new Refused('不能标记已经支付的账单');
            }

            if (! $invoice->acceptsPayment() || $order->status !== 'pending_payment') {
                throw new Refused('关联订单已被取消，标记失败');
            }

            User::findLocked($order->user_id);
            self::settle($order, $invoice, 'paid_admin');
        }, 3);

        self::startPaid($seen?->user_id);
    }

    /**
     * Returns the invoice after it: cancelled, or refunded to the balance what had been paid of it.
     *
     * @param int|null $buyer_id the user who cancels, only an order of his own that waits for payment
     *
     * @throws Refused
     */
    public static function cancel(int $order_id, ?int $buyer_id = null): Invoice
    {
        $invoice_id = Invoice::query()->where('order_id', $order_id)->value('id');

        return DB::connection()->transaction(static function () use ($order_id, $buyer_id, $invoice_id): Invoice {
            $order = Order::findLocked($order_id);
            $invoice = Invoice::findLocked($invoice_id);

            if ($order === null || ($buyer_id !== null && $order->user_id !== $buyer_id)) {
                throw new Refused('订单不存在');
            }

            if ($buyer_id !== null && $order->status !== 'pending_payment') {
                throw new Refused('只能取消还没付款的订单');
            }

            if ($order->status !== 'pending_payment' && $order->status !== 'pending_activation') {
                throw new Refused('无法取消 ' . $order->status() . ' 状态的产品');
            }

            if ($invoice === null) {
                throw new Refused('关联账单不存在');
            }

            self::close($order, $invoice);

            return $invoice;
        }, 3);
    }

    /**
     * @return array<int> ids, oldest first
     */
    public static function ordersIn(string $status): array
    {
        return Order::query()->where('status', $status)->orderBy('id')->pluck('id')->all();
    }

    /**
     * Looks after an order that waits for payment: cancels it when nothing was paid of it for a day.
     */
    public static function chase(int $order_id): ?Order
    {
        $invoice_id = Invoice::query()->where('order_id', $order_id)->value('id');

        return DB::connection()->transaction(static function () use ($order_id, $invoice_id): ?Order {
            $order = Order::findLocked($order_id);
            $invoice = Invoice::findLocked($invoice_id);

            if ($order?->status !== 'pending_payment' || $invoice === null) {
                return null;
            }

            // 26.3 及更早的版本付款时只改账单，升级前最后几分钟付的订单还停在这里
            if ($invoice->isPaid()) {
                self::moveTo($order, 'pending_activation');

                return $order;
            }

            if (! $invoice->acceptsPayment() || $invoice->update_time + self::UNPAID_FOR >= time()) {
                return null;
            }

            self::close($order, $invoice);

            return $order;
        }, 3);
    }

    /**
     * Gives the user what a paid order bought. Returns false when the order has to wait or was activated before.
     */
    public static function activate(int $order_id): bool
    {
        $plans = self::plansOf(Order::query()->where('id', $order_id)->value('user_id'));

        return DB::connection()->transaction(static function () use ($order_id, $plans): bool {
            $order = self::lockOrder($order_id, $plans);

            return $order?->status === 'pending_activation' && self::start($order);
        }, 3);
    }

    /**
     * Activates what the user has paid for, oldest first. Only after the payment is committed: an activation that fails
     * must not undo it, and is left to the cron job, which reports it.
     */
    public static function startPaid(?int $user_id): void
    {
        $orders = Order::query()->where('user_id', $user_id)->where('status', 'pending_activation');

        foreach ($orders->orderBy('id')->pluck('id') as $id) {
            try {
                self::activate($id);
            } catch (Throwable) {
                continue;
            }
        }
    }

    /**
     * Turns the renewal of a plan on or off for its owner.
     *
     * @throws Refused
     */
    public static function setAutoRenew(int $order_id, int $user_id, bool $on): void
    {
        DB::connection()->transaction(static function () use ($order_id, $user_id, $on): void {
            $order = Order::findLocked($order_id);

            if ($order?->user_id !== $user_id || $order->product_type !== 'tabp') {
                throw new Refused('订单不存在');
            }

            if ($on && in_array($order->status, ['expired', 'cancelled', 'refunded'], true)) {
                throw new Refused('这个订单已经结束，不能再开启自动续费');
            }

            if ($on && Product::findLocked($order->product_id)?->canAutoRenew() !== true) {
                throw new Refused('这个套餐不能自动续费');
            }

            $order->auto_renew = (int) $on;
            $order->renew_notified = 0;
            $order->save();
        }, 3);
    }

    /**
     * Buys the plan of an order again from the balance.
     */
    public static function renew(int $order_id): ?Notice
    {
        $plans = self::plansOf(Order::query()->where('id', $order_id)->value('user_id'));
        $mode = self::activateMode();

        return DB::connection()->transaction(static function () use ($order_id, $plans, $mode): ?Notice {
            $order = self::lockOrder($order_id, $plans);

            if ($order?->auto_renew !== 1 || ! PlanTime::isDue($order)) {
                return null;
            }

            $user = User::findLocked($order->user_id);
            $product = Product::findLocked($order->product_id);

            if ($user === null || $product?->canAutoRenew() !== true) {
                $order->auto_renew = 0;
                $order->save();

                return new Notice(
                    $order->user_id,
                    '续费失败',
                    '你好，你购买的 ' . htmlspecialchars($order->product_name) . ' 现在不能自动续费，这次没有扣款。想继续使用，请登录用户中心选购套餐。',
                    NoticeLink::to('/user/product', '选购套餐')
                );
            }

            $period = PlanTime::renewalPeriod($order, $product);

            $quote = Quote::withoutCoupon($user->discount, $period->price);

            if (bccomp(sprintf('%.2F', $user->money), $quote->price, 2) < 0) {
                return self::renewalFailed($order, self::lineOf($product, $period), $quote->price);
            }

            if ($order->renew_notified === 1 && self::toppedUpJustNow($user)) {
                return null;
            }

            [$next, $invoice] = self::place([
                ...self::boughtBy($user, $product, $period),
                'coupon' => '',
                'price' => $quote->price,
                'activate_mode' => $mode,
                'auto_renew' => 1,
            ], 'product', [[self::lineOf($product, $period), $period->price]]);
            self::addOwnDiscount($invoice, $user, $quote);

            Wallet::debit($user->id, $quote->price, '自动续费账单 #' . $invoice->id);
            $product->increment('sale_count');
            $from = $order->status === 'activated' ? max(time(), PlanTime::endOf($order)) : time();
            self::retire($order);
            self::markPaidAs($next, $invoice, 'paid_balance');
            self::start($next, $from, true);

            return new Notice(
                $user->id,
                '续费成功',
                '你好，系统已经为你自动续费 ' . htmlspecialchars(self::lineOf($product, $period)) . '，金额 ' . $quote->price . ' 元。',
                NoticeLink::to('/user/order/' . $next->id . '/view', '查看订单')
            );
        }, 3);
    }

    /**
     * Starts the next traffic period of a plan, however many were missed.
     */
    public static function reset(int $order_id): ?Notice
    {
        return DB::connection()->transaction(static function () use ($order_id): ?Notice {
            $order = Order::findLocked($order_id);
            $now = time();

            if ($order === null || $order->next_reset_at === 0 || $order->next_reset_at > $now) {
                return null;
            }

            $user = User::findLocked($order->user_id);
            $content = $order->content();

            if (PlanTime::periodsEnded($order, $user !== null && strtotime($user->class_expire) > $now)) {
                $order->next_reset_at = 0;
                $order->save();

                return null;
            }

            $period = $content->reset_days * 86400;
            $order->next_reset_at += (intdiv($now - $order->next_reset_at, $period) + 1) * $period;
            $order->save();

            if ($user === null || PlanTime::periodOf($user)?->id !== $order->id) {
                return null;
            }

            Entitlement::resetTraffic($user, $content);

            return new Notice(
                $user->id,
                '流量重置通知',
                '你好，你购买的 ' . htmlspecialchars($order->product_name) . ' 进入新的周期，流量已经被重置为 ' . $content->bandwidth . 'GB。',
                NoticeLink::to('/user', '查看流量')
            );
        }, 3);
    }

    /**
     * Returns whether the plan of this order has just run out.
     */
    public static function expire(int $order_id): bool
    {
        return DB::connection()->transaction(static function () use ($order_id): bool {
            $order = Order::findLocked($order_id);

            if ($order?->status !== 'activated'
                || $order->product_type !== 'tabp'
                || PlanTime::endOf($order) >= time()) {
                return false;
            }

            self::moveTo($order, 'expired', $order->update_time);

            return true;
        }, 3);
    }

    /**
     * @throws Refused
     */
    public static function delete(int $order_id): void
    {
        $invoice_id = Invoice::query()->where('order_id', $order_id)->value('id');

        DB::connection()->transaction(static function () use ($order_id, $invoice_id): void {
            $order = Order::findLocked($order_id);
            $invoice = Invoice::findLocked($invoice_id);

            if ($order === null) {
                throw new Refused('订单不存在');
            }

            if ($invoice !== null && $order->status === 'pending_payment' && $invoice->acceptsPayment()) {
                self::close($order, $invoice);
            }

            $order->delete();
            $invoice?->delete();
        }, 3);
    }

    /**
     * The order for this product as it would be now, not placed.
     */
    public static function draft(User $user, Product $product, Period $period): Order
    {
        return new Order(self::boughtBy($user, $product, $period) + ['activate_mode' => self::activateMode()]);
    }

    /**
     * @throws Refused
     */
    private static function checkProductLimit(User $user, Product $product): void
    {
        $limit = json_decode($product->limit);

        if ($limit->class_required !== '' && $user->class < (int) $limit->class_required) {
            throw new Refused('你的账户等级不足，无法购买此商品');
        }

        if ($limit->node_group_required !== '' && $user->node_group !== (int) $limit->node_group_required) {
            throw new Refused('你所在的用户组无法购买此商品');
        }

        if ($limit->new_user_required !== 0 && ! $user->isNewUser()) {
            throw new Refused('此商品仅限新用户购买');
        }
    }

    private static function activateMode(): string
    {
        return Config::obtain('activate_immediately') ? 'now' : 'after_current';
    }

    /**
     * The plans of a user that paying for or starting another plan may change.
     *
     * @return array<int>
     */
    private static function plansOf(?int $user_id): array
    {
        return Order::query()->where('user_id', $user_id)
            ->where('product_type', 'tabp')
            ->where(static function (Builder $query): void {
                $query->where('status', 'activated')->orWhere('auto_renew', 1);
            })
            ->pluck('id')
            ->all();
    }

    /**
     * @param array<int> $plans
     */
    private static function lockOrder(?int $order_id, array $plans): ?Order
    {
        return $order_id === null ? null : Order::findAllLocked([$order_id, ...$plans])->find($order_id);
    }

    private static function lineOf(Product $product, Period $period): string
    {
        return $product->name . (count($product->periods()) > 1 ? '（' . $period->days . ' 天）' : '');
    }

    /**
     * @return array<string, int|string>
     */
    private static function boughtBy(User $user, Product $product, Period $period): array
    {
        return [
            'user_id' => $user->id,
            'product_id' => $product->id,
            'product_type' => $product->type,
            'product_name' => $product->name,
            'product_content' => $product->content()->lasting($period)->toJson($product->type),
        ];
    }

    /**
     * @param array<string, int|string> $bought
     * @param list<array{string, string}> $lines name and price
     *
     * @return array{Order, Invoice}
     */
    private static function place(array $bought, string $type, array $lines): array
    {
        $order = new Order($bought);
        $order->status = 'pending_payment';
        $order->create_time = time();
        $order->update_time = time();
        $order->save();

        $invoice = new Invoice();
        $invoice->type = $type;
        $invoice->user_id = $order->user_id;
        $invoice->order_id = $order->id;
        $invoice->content = '[]';
        $invoice->price = $order->price;
        $invoice->status = 'unpaid';
        $invoice->create_time = time();
        $invoice->update_time = time();
        $invoice->pay_time = 0;

        foreach ($lines as [$name, $price]) {
            $invoice->addLine($name, $price);
        }

        $invoice->save();

        return [$order, $invoice];
    }

    /**
     * The user chose and paid for this order: it takes over from the plans that renewed by themselves.
     */
    private static function settle(Order $order, Invoice $invoice, string $status): void
    {
        self::markPaidAs($order, $invoice, $status);

        if ($order->product_type === 'tabp') {
            $renewing = Order::query()->where('user_id', $order->user_id)
                ->where('auto_renew', 1)
                ->where('id', '!=', $order->id)
                ->pluck('id');
            Order::query()->whereIn('id', $renewing)->update(['auto_renew' => 0]);
        }

        // The plan that a reset was for may be over by now.
        if ($order->activate_mode === 'now' && ! self::start($order) && $order->product_type === 'reset') {
            self::close($order, $invoice);
        }
    }

    private static function markPaidAs(Order $order, Invoice $invoice, string $status): void
    {
        $invoice->status = $status;
        $invoice->pay_time = time();
        $invoice->update_time = time();
        $invoice->save();

        self::moveTo($order, 'pending_activation');
    }

    private static function moveTo(Order $order, string $status, ?int $at = null): void
    {
        $order->status = $status;
        $order->update_time = $at ?? time();
        $order->save();
    }

    private static function close(Order $order, Invoice $invoice): void
    {
        // 账单价格会减去余额付过的部分，订单价格才是一共要付多少
        $paid = match (true) {
            $invoice->isPaid() => $order->price,
            $invoice->status === 'partially_paid' => bcsub($order->price, $invoice->price, 2),
            default => null,
        };

        if ($paid === null) {
            $invoice->status = 'cancelled';
        } else {
            Wallet::credit($invoice->user_id, $paid, '账单 #' . $invoice->id . ' 退款至账户余额');
            $invoice->addLine('退款至账户余额', '-' . $paid);
            $invoice->status = 'refunded_balance';
        }

        $invoice->update_time = time();
        $invoice->save();

        self::moveTo($order, 'cancelled');
        self::undoSale($order);
    }

    private static function undoSale(Order $order): void
    {
        if ($order->product_type === 'reset' || $order->product_type === 'topup') {
            return;
        }

        $product = Product::findLocked($order->product_id);

        if ($product !== null) {
            $product->sale_count = max(0, $product->sale_count - 1);

            // A stock that was set after this order is without what the order had taken.
            if ($product->stock >= 0 && $product->update_time < $order->create_time) {
                $product->stock++;
            }

            $product->save();
        }

        if ($order->coupon !== '') {
            UserCoupon::query()->where('code', $order->coupon)->where('use_count', '>', 0)->decrement('use_count');
        }
    }

    private static function addOwnDiscount(Invoice $invoice, User $user, Quote $quote): void
    {
        if (bccomp($quote->own_discount, '0', 2) > 0) {
            $invoice->addLine('个人折扣 ' . $user->discount . '%', '-' . $quote->own_discount);
            $invoice->save();
        }
    }

    /**
     * Another order takes the place of this one, so it neither renews nor starts the traffic over any more.
     */
    private static function retire(Order $order): void
    {
        $order->auto_renew = 0;
        $order->next_reset_at = 0;
        self::moveTo($order, 'expired', $order->update_time);
    }

    private static function renewalFailed(Order $order, string $name, string $price): ?Notice
    {
        if ($order->renew_notified === 1) {
            return null;
        }

        $order->renew_notified = 1;
        $order->save();

        return new Notice(
            $order->user_id,
            '续费失败',
            '你好，系统为你自动续费 ' . htmlspecialchars($name) . ' 时发现余额不足，需要 ' . $price . ' 元，请及时充值，充值后系统会自动为你续费。',
            NoticeLink::to('/user/money', '去充值')
        );
    }

    private static function toppedUpJustNow(User $user): bool
    {
        return UserMoneyLog::query()->where('user_id', $user->id)
            ->where('purse', Purse::Money->value)
            ->where('amount', '>', 0)
            ->where('create_time', '>', time() - self::TOPUP_GRACE)
            ->exists();
    }

    /**
     * Returns false when the order has to wait. The time of the plan counts from $from.
     */
    private static function start(Order $order, ?int $from = null, bool $renewal = false): bool
    {
        $user = User::findLocked($order->user_id);
        $goes_on = $user !== null && ! $renewal && PlanValue::onlyExtends($user, $order) ? PlanTime::periodOf($user) : null;

        if ($user === null || ! self::fulfil($order, $user, $renewal)) {
            return false;
        }

        self::moveTo($order, 'activated', $from);
        $reset_days = $order->content()->reset_days;

        if ($reset_days > 0) {
            $order->next_reset_at = $goes_on->next_reset_at ?? $order->update_time + $reset_days * 86400;
            $order->save();
        }

        return true;
    }

    private static function fulfil(Order $order, User $user, bool $renewal): bool
    {
        $content = $order->content();

        switch ($order->product_type) {
            case 'tabp':
                $ends = ! $renewal && PlanValue::isEndedBy($user, $order);

                $only_extends = ! $renewal && PlanValue::onlyExtends($user, $order);

                if (! self::makeRoom($order, $user, $ends)) {
                    return false;
                }

                if ($only_extends) {
                    return Entitlement::addTime($user, $content);
                }

                Entitlement::applyPlan(
                    $user,
                    $content,
                    $renewal
                        || ($ends && Config::obtain('plan_change') !== 'stack')
                        || Config::obtain('purchase_resets_traffic') !== 0,
                    ! $ends
                );

                return true;
            case 'time':
                return Entitlement::addTime($user, $content);
            case 'bandwidth':
                Entitlement::addTraffic($user->id, Tools::gbToB($content->bandwidth));

                return true;
            case 'reset':
                return PlanValue::resettable($user)?->id === $order->product_id && Entitlement::clearUsed($user);
            case 'topup':
                Wallet::credit($user->id, (string) $content->amount, '充值订单 #' . $order->id);

                return true;
            default:
                return false;
        }
    }

    /**
     * A plan either waits until no other one runs, or ends those of another class. One whose class was ended early does
     * not hold up the next.
     *
     * @param bool $ends whether it ends the plan of the user, whatever the class
     */
    private static function makeRoom(Order $order, User $user, bool $ends): bool
    {
        $running = Order::query()->where('user_id', $order->user_id)
            ->where('status', 'activated')
            ->where('product_type', 'tabp')
            ->get();

        if ($order->activate_mode !== 'now') {
            if (! $running->every(static fn (Order $other): bool => PlanTime::endedEarly($other, $user))) {
                return false;
            }

            $running->each(self::retire(...));

            return true;
        }

        // An order from another panel comes with it: that one settled the plan before when the order was placed.
        $returned = $order->plan_credit ?? ($ends ? PlanValue::returnedFor($user, $order) ?? '0.00' : null);
        $order->plan_credit = $returned;

        if ($returned !== null && bccomp($returned, '0', 2) > 0) {
            Wallet::credit(
                $user->id,
                $returned,
                '换成订单 #' . $order->id . '，退回订单 #' . PlanValue::current($user)?->id . ' 没用完的部分'
            );
        }

        foreach ($running as $other) {
            if ($ends || $other->content()->class !== $order->content()->class) {
                self::retire($other);
            }
        }

        return true;
    }
}
