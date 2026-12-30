<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Services\Purchase\Period;
use App\Services\SiteImage;
use App\Utils\LegacyPassword;
use Generator;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Parsedown;
use stdClass;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_map;
use function array_reduce;
use function array_values;
use function bcadd;
use function bcdiv;
use function bcmul;
use function ceil;
use function count;
use function explode;
use function html_entity_decode;
use function htmlspecialchars;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function min;
use function nl2br;
use function preg_match;
use function preg_replace;
use function preg_split;
use function round;
use function sprintf;
use function strip_tags;
use function strtolower;
use function trim;
use const ENT_HTML5;
use const ENT_QUOTES;
use const JSON_THROW_ON_ERROR;

/**
 * What V2Board, its forks and Xboard have in common: tables that only ever added to those of V2Board.
 */
abstract class V2boardFamily implements OldSite
{
    // What v2_plan.reset_traffic_method says.
    protected const FIRST_OF_MONTH = 0;
    protected const DAY_OF_EXPIRY = 1;
    protected const FIRST_OF_YEAR = 3;
    protected const DATE_OF_EXPIRY = 4;

    // What v2_order.status says.
    protected const OPENED = 3;
    protected const REPLACED = 4;

    // Xboard has other names for them, and keeps the old ones in orders that it did not know what to do with.
    private const PERIODS = [
        'month_price' => 30,
        'monthly' => 30,
        'quarter_price' => 90,
        'quarterly' => 90,
        'half_year_price' => 180,
        'half_yearly' => 180,
        'year_price' => 365,
        'yearly' => 365,
        'two_year_price' => 730,
        'two_yearly' => 730,
        'three_year_price' => 1095,
        'three_yearly' => 1095,
    ];

    private const LASTING = ['onetime_price' => Shop::LASTING_DAYS, 'onetime' => Shop::LASTING_DAYS];
    private const OPENING = 1;
    private const TOPUP = 'deposit';
    private const PAID = [self::OPENING, self::OPENED, self::REPLACED];
    // What v2_order.type says of one for the plan that the user has.
    private const RENEWAL = 2;

    // Those that it lets sign up until somebody changes the list.
    private const MAIL_SUFFIXES = ['gmail.com', 'qq.com', '163.com', 'yahoo.com', 'sina.com', '126.com', 'outlook.com', 'yeah.net', 'foxmail.com'];

    private const WITHDRAW_METHODS = ['支付宝', 'USDT', 'Paypal'];
    // What v2_order.commission_status says until the inviter has got it.
    private const COMMISSION_WAITS = 0;
    private const COMMISSION_IS_DUE = 1;

    private const FOREIGN_CALLS = '/\bonclick\s*+=\s*+["\']?+\s*+(?!(?:window\.)?(?:copy|jump)\s*\()/i';

    // More than anybody needs, where the old site has no limit.
    private const NO_LIMIT = '100000';

    /**
     * @var array<string, mixed>
     */
    protected readonly array $config;

    private ?V2boardPayments $payments = null;

    /**
     * @var list<OldCommission>|null
     */
    private ?array $unpaid_commissions = null;

    /**
     * @param array<string, mixed> $config the settings of the old site
     * @param array<string, string|null> $templates by the names that the old site has for them
     */
    final public function __construct(
        protected readonly Connection $db,
        array $config,
        protected readonly int $now,
        protected readonly array $templates = [],
    ) {
        $this->config = array_filter($config, static fn (mixed $value): bool => $value !== null) + $this->defaults();
    }

    public function serverToken(): string
    {
        return (string) ($this->config['server_token'] ?? '');
    }

    public function addresses(): array
    {
        $panel = self::origin((string) ($this->config['app_url'] ?? ''));

        return array_filter([
            'webAPIUrl' => $panel,
            // One of several is as good as another.
            'subUrl' => self::origin(explode(',', (string) ($this->config['subscribe_url'] ?? ''))[0]) ?: $panel,
        ]);
    }

    public function obstacles(): array
    {
        $lost = $this->db->table('v2_order')->where('status', self::OPENING)
            ->where('period', '!=', self::TOPUP)
            ->whereNotIn('plan_id', $this->db->table('v2_plan')->pluck('id')->all())
            ->pluck('trade_no');

        return $lost->isEmpty() ? [] : [
            '旧站有 ' . $lost->count() . ' 张订单付了款，套餐却已经删了，开通不了。请先在旧站把钱退给用户，再把订单取消：' . $lost->implode('、'),
        ];
    }

    /**
     * @return Generator<int, OldUser>
     */
    public function users(): Generator
    {
        // An unpaid order holds back what was to come from the balance.
        $held = $this->db->table('v2_order')->where('status', 0)->where('balance_amount', '>', 0)
            ->get(['user_id', 'balance_amount'])
            ->groupBy('user_id')
            ->map(static fn (Collection $orders): int => (int) $orders->sum('balance_amount'));

        $due = [];

        foreach ($this->unpaidCommissions() as $unpaid) {
            $due[$unpaid->inviter_id] = ($due[$unpaid->inviter_id] ?? 0) + (int) bcmul($unpaid->reward, '100');
        }

        foreach ($this->db->table('v2_user')->lazyById(1000) as $row) {
            $commission = (int) $row->commission_balance + ($due[$row->id] ?? 0);
            $merged = $this->letsWithdraw() ? 0 : $commission;
            $expires_at = $row->expired_at === null ? null : (int) $row->expired_at;

            yield new OldUser(
                id: (int) $row->id,
                email: strtolower(trim($row->email)),
                password_hash: self::passwordHash($row),
                uuid: strtolower($row->uuid),
                subscribe_token: $row->token,
                balance: self::yuan((int) $row->balance + $held->get($row->id, 0) + $merged),
                commission: self::yuan($commission - $merged),
                up: (int) $row->u,
                down: (int) $row->d,
                traffic: (int) $row->transfer_enable,
                plan_id: $row->plan_id === null ? null : (int) $row->plan_id,
                group_id: $row->group_id === null ? null : (int) $row->group_id,
                expires_at: $expires_at,
                next_reset_at: $expires_at === null || $expires_at < $this->now ? null : $this->nextReset($row, $expires_at),
                speed_limit: (int) $row->speed_limit,
                device_limit: (int) ($row->device_limit ?? 0),
                renews: (int) ($row->auto_renewal ?? 0) === 1,
                is_banned: (int) $row->banned === 1,
                is_admin: (int) $row->is_admin === 1,
                is_staff: (int) $row->is_staff === 1,
                invited_by: $row->invite_user_id === null ? null : (int) $row->invite_user_id,
                telegram_id: $row->telegram_id === null ? null : (string) $row->telegram_id,
                remark: (string) $row->remarks,
                registered_at: (int) $row->created_at,
                last_login_at: (int) $row->last_login_at,
                last_used_at: (int) $row->t,
                discount: max(0, min(100, (int) $row->discount)),
                commission_rate: sprintf('%.2F', max(0, min(100, (float) $row->commission_rate)) * $this->firstShare()),
                commission_type: (int) $row->commission_type,
                wants_expiry_reminders: (int) ($row->remind_expire ?? 1) === 1,
                wants_traffic_reminders: (int) ($row->remind_traffic ?? 1) === 1,
            );
        }
    }

    public function plans(): array
    {
        $in_use = $this->db->table('v2_user')->whereNotNull('plan_id')
            ->where(function (Builder $query): void {
                $query->where('expired_at', '>=', $this->now)->orWhereNull('expired_at');
            })
            ->get(['plan_id'])
            ->countBy('plan_id');

        $rows = $this->db->table('v2_plan')->orderBy('id')->get()->sortBy(static fn (stdClass $row): int => (int) $row->sort);

        return array_values($rows->map(function (stdClass $row) use ($in_use): OldPlan {
            $prices = $this->prices($row);
            $periods = [];

            foreach (self::PERIODS as $name => $days) {
                if (isset($prices[$name])) {
                    $periods[] = new Period($days, $prices[$name]);
                }
            }

            return new OldPlan(
                id: (int) $row->id,
                name: $row->name,
                description: self::plainLines($this->describe($row)),
                group_id: (int) $row->group_id,
                traffic_gb: (int) $row->transfer_enable,
                speed_limit: (int) $row->speed_limit,
                device_limit: (int) ($row->device_limit ?? 0),
                reset_days: match ($this->resetMethod($row)) {
                    self::FIRST_OF_MONTH, self::DAY_OF_EXPIRY => 30,
                    self::FIRST_OF_YEAR, self::DATE_OF_EXPIRY => 365,
                    default => 0,
                },
                periods: $periods,
                lasting_price: $prices['onetime_price'] ?? $prices['onetime'] ?? null,
                reset_price: $prices['reset_price'] ?? $prices['reset_traffic'] ?? null,
                is_sold: (int) $row->show === 1 && (int) ($row->sell ?? 1) === 1,
                is_renewable: (int) $row->renew === 1,
                stock: $row->capacity_limit === null
                    ? -1
                    : max(0, (int) $row->capacity_limit - $in_use->get($row->id, 0)),
                created_at: (int) $row->created_at,
            );
        })->all());
    }

    /**
     * @return Generator<int, OldOrder>
     */
    public function orders(): Generator
    {
        $gateways = $this->db->table('v2_payment')->pluck('name', 'id');

        foreach ($this->db->table('v2_order')->whereIn('status', self::PAID)->lazyById(1000) as $row) {
            $refund = (int) ($row->refund_amount ?? $row->surplus_credit ?? 0);
            $by_old_plan = (int) ($row->surplus_amount ?? 0) - $refund;
            $days = self::PERIODS[$row->period] ?? OldOrder::LASTING;
            $goes_on = $row->period === self::TOPUP || ((int) $row->type === self::RENEWAL && $days !== OldOrder::LASTING);

            yield new OldOrder(
                id: (int) $row->id,
                kind: match ($row->period) {
                    'reset_price', 'reset_traffic' => 'reset',
                    self::TOPUP => 'topup',
                    default => 'plan',
                },
                user_id: (int) $row->user_id,
                plan_id: (int) $row->plan_id,
                days: $days,
                trade_no: $row->trade_no,
                price: self::yuan((int) $row->total_amount + (int) $row->balance_amount + $by_old_plan),
                by_gateway: self::yuan((int) $row->total_amount),
                by_old_plan: self::yuan($by_old_plan),
                opening: (int) $row->status !== self::OPENING ? null : new OldOpening(
                    $goes_on ? null : self::yuan($refund),
                    $row->period === self::TOPUP ? $this->topupBonus((int) $row->total_amount) : '0.00'
                ),
                gateway: (string) $gateways->get($row->payment_id, ''),
                coupon_id: $row->coupon_id === null ? null : (int) $row->coupon_id,
                created_at: (int) $row->created_at,
                paid_at: (int) ($row->paid_at ?? $row->updated_at),
            );
        }
    }

    public function nodes(): array
    {
        return $this->nodeRows()->all();
    }

    public function lostNodes(): array
    {
        return $this->nodeRows()->lost();
    }

    public function coupons(): array
    {
        return array_values($this->db->table('v2_coupon')->orderBy('id')->get()->map(static function (stdClass $row): OldCoupon {
            $is_percentage = (int) $row->type === 2;
            $names = self::decode($row->limit_period);
            $periods = array_values(array_intersect_key(self::PERIODS + self::LASTING, array_flip($names)));

            return new OldCoupon(
                id: (int) $row->id,
                code: $row->code,
                is_percentage: $is_percentage,
                value: $is_percentage ? (string) (int) $row->value : self::yuan((int) $row->value),
                plan_ids: self::ids($row->limit_plan_ids),
                uses_left: $row->limit_use === null ? null : (int) $row->limit_use,
                uses_per_user: $row->limit_use_with_user === null ? null : (int) $row->limit_use_with_user,
                is_enabled: (int) $row->show === 1,
                unfit: $names !== [] && $periods === [] ? '只限重置流量包' : '',
                created_at: (int) $row->created_at,
                expires_at: (int) $row->ended_at,
                starts_at: (int) $row->started_at,
                periods: $periods,
            );
        })->all());
    }

    public function inviteCodes(): array
    {
        $codes = [];

        foreach ($this->db->table('v2_invite_code')->where('status', 0)->orderByDesc('pv')->orderBy('id')->get() as $row) {
            $codes[(int) $row->user_id][] = $row->code;
        }

        return $codes;
    }

    /**
     * @return Generator<int, OldTicket>
     */
    public function tickets(): Generator
    {
        foreach ($this->db->table('v2_ticket')->orderBy('id')->get()->chunk(500) as $tickets) {
            $messages = $this->db->table('v2_ticket_message')->whereIn('ticket_id', $tickets->pluck('id')->all())
                ->orderBy('id')
                ->get()
                ->groupBy('ticket_id');

            foreach ($tickets as $row) {
                $comments = array_values(array_map(static fn (stdClass $message): array => [
                    'by_user' => (int) $message->user_id === (int) $row->user_id,
                    'text' => $message->message,
                    'at' => (int) $message->created_at,
                ], $messages->get($row->id)?->all() ?? []));

                yield new OldTicket(
                    id: (int) $row->id,
                    user_id: (int) $row->user_id,
                    title: $row->subject,
                    is_closed: (int) $row->status === 1,
                    // reply_status means the opposite in the fork.
                    waits_for_admin: $comments === [] || $comments[count($comments) - 1]['by_user'],
                    messages: $comments,
                    created_at: (int) $row->created_at,
                );
            }
        }
    }

    public function notices(): array
    {
        return array_values($this->db->table('v2_notice')->orderByDesc('id')->get()->map(static fn (stdClass $row): OldText => new OldText(
            (int) $row->id,
            $row->title,
            strip_tags($row->content) === $row->content ? nl2br(htmlspecialchars($row->content)) : $row->content,
            0,
            (int) $row->show === 1,
            (int) $row->created_at,
        ))->all());
    }

    public function articles(): array
    {
        return array_values($this->db->table('v2_knowledge')->orderBy('sort')->orderBy('id')->get()->map(static fn (stdClass $row): OldText => new OldText(
            (int) $row->id,
            '【' . $row->category . '】' . $row->title,
            (new Parsedown())->text($row->body),
            (int) $row->sort,
            (int) $row->show === 1,
            (int) $row->updated_at,
        ))->all());
    }

    /**
     * @return Generator<int, OldCommission>
     */
    public function commissions(): Generator
    {
        foreach ($this->db->table('v2_commission_log')->lazyById(1000) as $row) {
            yield new OldCommission(
                (int) $row->user_id,
                (int) $row->invite_user_id,
                $row->trade_no,
                self::yuan((int) $row->order_amount),
                self::yuan((int) $row->get_amount),
                (int) $row->created_at,
            );
        }

        yield from $this->unpaidCommissions();
    }

    public function leftBehind(): array
    {
        return array_filter([
            ...$this->nodeRows()->leftBehind(),
            '支付方式（新站没有这种网关，或者同一种已经带了另一个账号的，或者没有填全）' => $this->payments()->left(),
            '礼品卡（只能用一次、不限条件、送整元余额的才带）' => $this->otherGiftCards(),
            '没付款的订单（扣住的余额已还给用户）' => $this->db->table('v2_order')->where('status', 0)->count(),
            '等你确认的返利（旧站关了自动确认，请先在旧站确认或者驳回）' => $this->confirmsCommissions()
                ? 0
                : $this->commissionedOrders()->where('commission_status', self::COMMISSION_WAITS)->whereIn('status', [self::OPENING, ...$this->rewarded()])->count(),
            '按钮用 onclick 调别的函数的知识库文章（新站只有旧主题的 copy 和 jump，要自己改）' => $this->db->table('v2_knowledge')
                ->pluck('body')
                ->filter(static fn (string $body): bool => preg_match(self::FOREIGN_CALLS, $body) === 1)
                ->count(),
            '路由规则' => $this->db->table('v2_server_route')->count(),
        ]);
    }

    public function settings(): array
    {
        $on = fn (string $name, bool $default = false): bool => (int) ($this->config[$name] ?? $default) === 1;
        $rate = (float) ($this->config['invite_commission'] ?? 10) / 100 * $this->firstShare();
        $rewards = $rate > 0 || ($this->firstShare() > 0 && $this->db->table('v2_user')->where('commission_rate', '>', 0)->exists());

        return [
            'appName' => (string) $this->config['app_name'],
            'site_logo' => $this->logo(),
            'plan_change' => $on('surplus_enable', true) ? 'credit' : 'void',
            'purchase_resets_traffic' => $on('renew_order_event_id') ? '1' : '2',
            'reg_mode' => match (true) {
                $on('stop_register') => 'close',
                $on('invite_force') => 'invite',
                default => 'open',
            },
            'reg_email_verify' => (string) (int) $on('email_verify'),
            'invite_code_limit' => (string) max(1, (int) ($this->config['invite_gen_limit'] ?? 5)),
            'invite_mode' => $rewards ? 'reward' : 'reg_only',
            'invite_reward_mode' => 'reward_count',
            'invite_reward_rate' => (string) round($rate, 4),
            'invite_reward_count_limit' => $on('commission_first_time_enable', true) ? '1' : self::NO_LIMIT,
            // It lets you withdraw any amount when the minimum is 0, here that means none.
            'withdraw_min' => $this->letsWithdraw() ? (string) max(1, (int) ceil((float) ($this->config['commission_withdraw_limit'] ?? 100))) : '0',
            'withdraw_methods' => implode("\n", $this->withdrawMethods()),
            'expire_remind_days' => $this->sendsReminders() ? '1' : '0',
            'notify_limit_mode' => $this->sendsReminders() ? 'per' : '',
            // It writes when 80 % are used.
            'notify_limit_value' => '20',
            'traffic_log' => '1',
            'traffic_log_retention_days' => '62',
            'ticket_limit' => self::NO_LIMIT,
            'ticket_auto_close_days' => '1',
            'enable_login_bind_ip' => '0',
            'enable_login_bind_device' => '0',
            ...$this->mail(),
            ...$this->captcha(),
            ...$this->mailFilter(),
            ...$this->payments()->settings(),
        ];
    }

    public function trial(): ?OldTrial
    {
        $plan_id = (int) ($this->config['try_out_plan_id'] ?? 0);

        return $plan_id > 0 ? new OldTrial($plan_id, (float) ($this->config['try_out_hour'] ?? 1)) : null;
    }

    public function warnings(): array
    {
        $warnings = [];
        $merged = $this->letsWithdraw() ? 0 : $this->db->table('v2_user')->where('commission_balance', '>', 0)->count();

        if ($merged > 0) {
            $warnings[] = '旧站关了提现，' . $merged . ' 个用户的佣金已经并进余额';
        }

        $unpaid = $this->unpaidCommissions();

        if ($unpaid !== []) {
            $sum = array_reduce($unpaid, static fn (string $sum, OldCommission $commission): string => bcadd($sum, $commission->reward, 2), '0');
            $warnings[] = '旧站等三天才发的返利还有 ' . count($unpaid) . ' 笔没到账，一共 ' . $sum . ' 元，已经直接发给邀请人';
        }

        if ($this->logo() !== '' && self::origin($this->logo()) === self::origin((string) ($this->config['app_url'] ?? ''))) {
            $warnings[] = 'LOGO 的图片还在旧站上（' . $this->logo() . '），域名指到新站以后就打不开了。请把图片放进新站的 public/local/，再在后台「设置 → 站点」里改成新地址';
        }

        if ($this->mail() === []) {
            $warnings[] = '没有带过来：发信，旧站后台没有填发信服务器，请在新站后台「设置 → 邮件」里填';
        }

        if ((int) ($this->config['email_gmail_limit_enable'] ?? 0) === 1) {
            $warnings[] = '没有带过来：旧站不收 @ 前面有点或者加号的邮箱，新站没有这个限制';
        }

        if ($this->hasCaptcha() && $this->captcha() === []) {
            $warnings[] = '没有带过来：人机验证，旧站用的是 reCAPTCHA，新站没有这一种。现在注册不用验证，要的话在新站后台「设置 → 验证」里换一家';
        }

        $gateways = $this->payments()->names();

        if ($gateways !== []) {
            $warnings[] = '支付方式带过来了：' . implode('、', $gateways) . '，都还没有启用。请在后台「设置 → 财务」里核对以后再打开'
                . (in_array('Stripe', $gateways, true) ? '；Stripe 先点一次「Set Webhook」，不然付了款不会到账' : '');
        }

        return $warnings;
    }

    /**
     * @return array<string, int|string> what a setting is when the administrator never touched it
     */
    abstract protected function defaults(): array;

    abstract protected function nodeRows(): V2boardNodes;

    /**
     * @return array<string, numeric-string> what v2_order.period calls it => yuan
     */
    abstract protected function prices(stdClass $plan): array;

    /**
     * When the old site would next start the traffic over, for a plan that has not ended.
     */
    abstract protected function nextReset(stdClass $user, int $expires_at): ?int;

    /**
     * How many unused gift cards there are that giftCards() leaves out.
     */
    abstract protected function otherGiftCards(): int;

    /**
     * What the page of the plan says, as HTML or as a list in JSON.
     */
    protected function describe(stdClass $plan): string
    {
        return (string) $plan->content;
    }

    /**
     * What v2_order.status says of the orders that it gives the inviter something for.
     *
     * @return list<int>
     */
    protected function rewarded(): array
    {
        return [self::OPENED];
    }

    protected function resetMethod(stdClass $plan): int
    {
        return (int) ($plan->reset_traffic_method ?? $this->config['reset_traffic_method']);
    }

    /**
     * @return numeric-string
     */
    protected static function yuan(int $cents): string
    {
        return bcdiv((string) $cents, '100', 2);
    }

    /**
     * @return array<mixed>
     */
    protected static function decode(?string $json): array
    {
        $value = json_decode((string) $json, true);

        return is_array($value) ? $value : [];
    }

    private function confirmsCommissions(): bool
    {
        return (int) ($this->config['commission_auto_check_enable'] ?? 1) === 1;
    }

    private function commissionedOrders(): Builder
    {
        return $this->db->table('v2_order')->whereNotNull('invite_user_id')->where('commission_balance', '>', 0);
    }

    /**
     * What the old site would give for the orders so far, to whom its own job would.
     *
     * @return list<OldCommission>
     */
    private function unpaidCommissions(): array
    {
        return $this->unpaid_commissions ??= $this->findUnpaidCommissions();
    }

    /**
     * @return list<OldCommission>
     */
    private function findUnpaidCommissions(): array
    {
        $orders = $this->commissionedOrders()->where(function (Builder $query): void {
            $query->where('commission_status', self::COMMISSION_IS_DUE);

            if ($this->confirmsCommissions()) {
                $query->orWhere(function (Builder $query): void {
                    $query->where('commission_status', self::COMMISSION_WAITS)->whereIn('status', [self::OPENING, ...$this->rewarded()]);
                });
            }
        })->orderBy('id')->get(['user_id', 'invite_user_id', 'trade_no', 'total_amount', 'commission_balance']);
        $inviters = $orders->isEmpty() ? [] : $this->db->table('v2_user')->pluck('invite_user_id', 'id')->all();
        $commissions = [];

        foreach ($orders as $order) {
            $inviter_id = (int) $order->invite_user_id;

            foreach ($this->commissionShares() as $share) {
                // A level that gets nothing does not hand on to the inviter of the inviter.
                if ($share === 0 || ! array_key_exists($inviter_id, $inviters)) {
                    continue;
                }

                $commissions[] = new OldCommission(
                    (int) $order->user_id,
                    $inviter_id,
                    $order->trade_no,
                    self::yuan((int) $order->total_amount),
                    self::yuan((int) round((int) $order->commission_balance * $share / 100)),
                    $this->now
                );
                $inviter_id = (int) $inviters[$inviter_id];
            }
        }

        return $commissions;
    }

    /**
     * Of several levels of inviters, only the first one is there here.
     */
    private function firstShare(): float
    {
        return $this->commissionShares()[0] / 100;
    }

    /**
     * @return non-empty-list<int> per cent for each level of inviters
     */
    private function commissionShares(): array
    {
        return (int) ($this->config['commission_distribution_enable'] ?? 0) !== 1 ? [100] : array_map(
            fn (int $level): int => (int) ($this->config['commission_distribution_l' . $level] ?? 0),
            [1, 2, 3]
        );
    }

    /**
     * @return numeric-string
     */
    private function topupBonus(int $paid): string
    {
        $bonus = 0;

        foreach ((array) ($this->config['deposit_bounus'] ?? []) as $tier) {
            [$from, $gives] = [...explode(':', (string) $tier), '0'];

            if ($tier !== null && $paid >= (int) ((float) $from * 100)) {
                $bonus = max($bonus, (int) ((float) $gives * 100));
            }
        }

        return self::yuan($bonus);
    }

    private function logo(): string
    {
        $logo = trim((string) ($this->config['logo'] ?? ''));

        return SiteImage::isAddress($logo) ? $logo : '';
    }

    /**
     * @return array<string, string>
     */
    private function mail(): array
    {
        $host = trim((string) ($this->config['email_host'] ?? ''));
        $port = (int) ($this->config['email_port'] ?? 0);
        $encryption = strtolower((string) ($this->config['email_encryption'] ?? ''));
        $username = (string) ($this->config['email_username'] ?? '');

        return $host === '' ? [] : [
            'email_driver' => 'smtp',
            'smtp_host' => $host,
            'smtp_port' => (string) $port,
            'smtp_username' => $username,
            'smtp_password' => (string) ($this->config['email_password'] ?? ''),
            'smtp_sender' => (string) ($this->config['email_from_address'] ?? '') ?: $username,
            'smtp_name' => (string) $this->config['app_name'],
            // It means TLS from the first byte here, except on 587. Without it STARTTLS is still used where the server has it.
            'smtp_ssl' => (string) (int) ($port === 465 || $encryption === 'ssl' || ($encryption === 'tls' && $port === 587)),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function mailFilter(): array
    {
        if ((int) ($this->config['email_whitelist_enable'] ?? 0) !== 1) {
            return [];
        }

        $suffixes = $this->config['email_whitelist_suffix'] ?? self::MAIL_SUFFIXES;
        $suffixes = is_array($suffixes) ? $suffixes : (self::decode((string) $suffixes) ?: explode(',', (string) $suffixes));
        $suffixes = array_map(static fn (mixed $suffix): string => strtolower(trim((string) $suffix)), $suffixes);

        return [
            'mail_filter' => '1',
            'mail_filter_list' => json_encode(array_values(array_filter($suffixes)), JSON_THROW_ON_ERROR),
        ];
    }

    private function hasCaptcha(): bool
    {
        return (int) ($this->config['captcha_enable'] ?? $this->config['recaptcha_enable'] ?? 0) === 1;
    }

    /**
     * @return array<string, string>
     */
    private function captcha(): array
    {
        return ($this->config['captcha_type'] ?? '') !== 'turnstile' ? [] : [
            'captcha_provider' => 'turnstile',
            'turnstile_sitekey' => (string) ($this->config['turnstile_site_key'] ?? ''),
            'turnstile_secret' => (string) ($this->config['turnstile_secret_key'] ?? ''),
            // It asks before it sends any code by mail, and that takes one in both cases.
            'enable_reg_captcha' => (string) (int) $this->hasCaptcha(),
            'enable_reset_password_captcha' => (string) (int) $this->hasCaptcha(),
        ];
    }

    private function payments(): V2boardPayments
    {
        return $this->payments ??= new V2boardPayments($this->db->table('v2_payment')->get());
    }

    private function sendsReminders(): bool
    {
        return (int) $this->config['remind_mail_enable'] === 1;
    }

    private function letsWithdraw(): bool
    {
        return (int) ($this->config['withdraw_close_enable'] ?? 0) !== 1;
    }

    /**
     * @return array<string>
     */
    private function withdrawMethods(): array
    {
        $methods = $this->config['commission_withdraw_method'] ?? self::WITHDRAW_METHODS;

        return array_filter(is_array($methods) ? $methods : self::decode((string) $methods), is_string(...));
    }

    /**
     * As .config.php wants it, whose addresses all begin with https://.
     */
    private static function origin(string $url): string
    {
        return preg_match('~^\s*(?:https?://)?([^/\s]+)~i', $url, $match) === 1 ? 'https://' . strtolower($match[1]) : '';
    }

    /**
     * The name of any other algorithm does nothing there either.
     */
    private static function passwordHash(stdClass $user): string
    {
        return match ($user->password_algo) {
            'md5', 'sha256' => LegacyPassword::imported($user->password_algo, $user->password, ''),
            'md5salt' => LegacyPassword::imported('md5', $user->password, (string) $user->password_salt),
            'sha256salt' => LegacyPassword::imported('sha256', $user->password, (string) $user->password_salt),
            default => $user->password,
        };
    }

    /**
     * The text of a plan is HTML, or a JSON list of {feature, support} that some themes read.
     */
    private static function plainLines(string $content): string
    {
        $list = json_decode($content, true);

        if (is_array($list)) {
            $lines = array_map(static fn (mixed $item): string => is_array($item)
                ? (string) ($item['feature'] ?? $item['name'] ?? $item['title'] ?? '')
                : (string) $item, $list);
        } else {
            $text = preg_replace('~<br\s*/?>|</(?:p|div|li|h\d|tr)>~i', "\n", $content);
            $lines = preg_split('/\R/u', html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5)) ?: [];
        }

        return implode("\n", array_filter(array_map(trim(...), $lines), static fn (string $line): bool => $line !== ''));
    }

    /**
     * @return list<int>
     */
    private static function ids(?string $json): array
    {
        return array_map(static fn (mixed $id): int => (int) $id, array_values(self::decode($json)));
    }
}
