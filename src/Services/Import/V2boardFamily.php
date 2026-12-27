<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Services\Purchase\Period;
use Generator;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Parsedown;
use stdClass;
use function array_filter;
use function array_map;
use function array_values;
use function bcdiv;
use function ceil;
use function count;
use function html_entity_decode;
use function htmlspecialchars;
use function implode;
use function is_array;
use function is_string;
use function json_decode;
use function max;
use function nl2br;
use function preg_replace;
use function preg_split;
use function round;
use function strip_tags;
use function strtolower;
use function trim;
use const ENT_HTML5;
use const ENT_QUOTES;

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

    // What v2_order.status says.
    private const OPENING = 1;
    private const OPENED = 3;
    private const PAID = [3, 4];

    private const WITHDRAW_METHODS = ['支付宝', 'USDT', 'Paypal'];
    // What v2_order.commission_status says until the inviter has got it.
    private const UNPAID_COMMISSION = [0, 1];

    // More than anybody needs, where the old site has no limit.
    private const NO_LIMIT = '100000';

    /**
     * @var array<string, mixed>
     */
    protected readonly array $config;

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

    public function obstacles(): array
    {
        $opening = $this->db->table('v2_order')->where('status', self::OPENING)->count();

        return $opening === 0 ? [] : ['旧站有 ' . $opening . ' 张订单付了款还在开通，等它们开通完再导'];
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

        foreach ($this->db->table('v2_user')->lazyById(1000) as $row) {
            $commission = (int) $row->commission_balance;
            $merged = $this->letsWithdraw() ? 0 : $commission;
            $expires_at = $row->expired_at === null ? null : (int) $row->expired_at;

            yield new OldUser(
                id: (int) $row->id,
                email: strtolower(trim($row->email)),
                password_hash: ($row->password_algo ?? '') === '' ? $row->password : null,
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
            $by_old_plan = (int) ($row->surplus_amount ?? 0) - (int) ($row->refund_amount ?? $row->surplus_credit ?? 0);

            yield new OldOrder(
                id: (int) $row->id,
                kind: match ($row->period) {
                    'reset_price', 'reset_traffic' => 'reset',
                    'deposit' => 'topup',
                    default => 'plan',
                },
                user_id: (int) $row->user_id,
                plan_id: (int) $row->plan_id,
                days: self::PERIODS[$row->period] ?? OldOrder::LASTING,
                trade_no: $row->trade_no,
                price: self::yuan((int) $row->total_amount + (int) $row->balance_amount + $by_old_plan),
                by_gateway: self::yuan((int) $row->total_amount),
                by_old_plan: self::yuan($by_old_plan),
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
        return array_values($this->db->table('v2_coupon')->orderBy('id')->get()->map(function (stdClass $row): OldCoupon {
            $is_percentage = (int) $row->type === 2;

            return new OldCoupon(
                id: (int) $row->id,
                code: $row->code,
                is_percentage: $is_percentage,
                value: $is_percentage ? (string) (int) $row->value : self::yuan((int) $row->value),
                plan_ids: self::ids($row->limit_plan_ids),
                uses_left: $row->limit_use === null ? null : (int) $row->limit_use,
                uses_per_user: $row->limit_use_with_user === null ? null : (int) $row->limit_use_with_user,
                is_enabled: (int) $row->show === 1,
                unfit: match (true) {
                    self::decode($row->limit_period) !== [] => '只限某几种周期',
                    (int) $row->started_at > $this->now => '还没到开始时间',
                    default => '',
                },
                created_at: (int) $row->created_at,
                expires_at: (int) $row->ended_at,
            );
        })->all());
    }

    public function inviteCodes(): array
    {
        $codes = [];

        foreach ($this->db->table('v2_invite_code')->where('status', 0)->orderBy('pv')->orderByDesc('id')->get() as $row) {
            $codes[(int) $row->user_id] = $row->code;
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
    }

    public function leftBehind(): array
    {
        return array_filter([
            ...$this->nodeRows()->leftBehind(),
            '支付方式（配置要在新站重新填）' => $this->db->table('v2_payment')->count(),
            '礼品卡（只能用一次、不限条件、送整元余额的才带）' => $this->otherGiftCards(),
            '没付款的订单（扣住的余额已还给用户）' => $this->db->table('v2_order')->where('status', 0)->count(),
            '有个人折扣的用户' => $this->db->table('v2_user')->where('discount', '>', 0)->count(),
            '有个人返利比例的用户' => $this->db->table('v2_user')->whereNotNull('commission_rate')->count(),
            '还没到账的返利（旧站等三天才发，请先在旧站发完）' => $this->db->table('v2_order')->where('status', self::OPENED)
                ->whereIn('commission_status', self::UNPAID_COMMISSION)
                ->whereNotNull('invite_user_id')
                ->where('commission_balance', '>', 0)
                ->count(),
            '带 onclick 按钮的知识库文章（新站没有旧主题的那几个函数，要自己改）' => $this->db->table('v2_knowledge')
                ->where('body', 'like', '%onclick=%')
                ->count(),
            '路由规则' => $this->db->table('v2_server_route')->count(),
            '多出来的邀请码（每人只留一个）' => $this->db->table('v2_invite_code')->where('status', 0)->count()
                - count($this->inviteCodes()),
            '自己关掉到期提醒的用户（新站没有这个开关，会照发）' => $this->sendsReminders()
                ? $this->db->table('v2_user')->where('remind_expire', 0)->count()
                : 0,
        ]);
    }

    public function settings(): array
    {
        $on = fn (string $name, bool $default = false): bool => (int) ($this->config[$name] ?? $default) === 1;
        // Of several levels of inviters, only the first one is there here.
        $share = $on('commission_distribution_enable') ? (float) ($this->config['commission_distribution_l1'] ?? 0) / 100 : 1;
        $rate = (float) ($this->config['invite_commission'] ?? 10) / 100 * $share;

        return [
            'appName' => (string) $this->config['app_name'],
            'plan_change' => $on('surplus_enable', true) ? 'credit' : 'void',
            'purchase_resets_traffic' => $on('renew_order_event_id') ? '1' : '2',
            'reg_mode' => match (true) {
                $on('stop_register') => 'close',
                $on('invite_force') => 'invite',
                default => 'open',
            },
            'reg_email_verify' => (string) (int) $on('email_verify'),
            'invite_mode' => $rate > 0 ? 'reward' : 'reg_only',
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
        ];
    }

    public function warnings(): array
    {
        $warnings = [];
        $merged = $this->letsWithdraw() ? 0 : $this->db->table('v2_user')->where('commission_balance', '>', 0)->count();

        if ($merged > 0) {
            $warnings[] = '旧站关了提现，' . $merged . ' 个用户的佣金已经并进余额';
        }

        if (($this->config['try_out_plan_id'] ?? 0) > 0) {
            $warnings[] = '旧站给新注册的人送试用套餐，新站请在后台「注册」设置里填新用户的等级、天数和流量';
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
