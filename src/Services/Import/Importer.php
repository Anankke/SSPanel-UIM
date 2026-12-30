<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Models\Config;
use App\Models\Docs;
use App\Models\Node;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\DB;
use App\Services\TableLocks;
use Illuminate\Database\Schema\Blueprint;
use function array_any;
use function array_column;
use function array_filter;
use function array_find;
use function array_unique;
use function array_values;
use function ceil;
use function count;
use function fmod;
use function implode;
use function iterator_count;
use function iterator_to_array;
use function max;

/**
 * Fills an empty site from another one, all of it or nothing.
 */
final class Importer
{
    private const EMPTY_TABLES = [User::class, Product::class, Order::class, Node::class, Docs::class];
    private const NUMBERED_TABLES = ['user', 'product', 'order', 'invoice', 'node', 'docs'];

    /**
     * Whether this site has data already, wherever it came from.
     */
    public static function isFilled(): bool
    {
        return array_any(self::EMPTY_TABLES, static fn (string $model): bool => $model::query()->exists());
    }

    /**
     * Reads all of the old site and changes nothing: what cannot be brought over has to show before this site is emptied.
     *
     * @throws ImportRefused
     */
    public static function check(OldSite $site): void
    {
        $obstacles = $site->obstacles();

        if ($obstacles !== []) {
            throw new ImportRefused(implode("\n", $obstacles));
        }

        $plans = $site->plans();
        $users = iterator_to_array($site->users(), false);
        Access::of(self::groups($users, $plans), $site->nodes());

        $site->templates();

        foreach ([
            $site->orders(), $site->tickets(), $site->commissions(), $site->inviteCodes(), $site->coupons(), $site->notices(),
            $site->articles(), $site->giftCards(), $site->settings(), $site->warnings(), $site->leftBehind(), $site->addresses(),
        ] as $rows) {
            iterator_count((static fn () => yield from $rows)());
        }
    }

    /**
     * @throws ImportRefused
     */
    public static function run(OldSite $site, int $now): Report
    {
        if (self::isFilled()) {
            throw new ImportRefused('新站的库里已经有数据，又认不出是 V2board import 搬进来的，没有动它。请换一个空库，或者清空重建，再重新跑这一条');
        }

        $report = DB::connection()->transaction(static function () use ($site, $now): Report {
            $report = new Report();
            $users = iterator_to_array($site->users(), false);
            $plans = $site->plans();
            $nodes = $site->nodes();
            $access = Access::of(self::groups($users, $plans), $nodes);

            Nodes::add($nodes, $access);
            $shop = new Shop($plans, $access);
            $people = new People($users, $access, $now);
            $people->add();
            $people->addInviteCodes($site->inviteCodes());

            $coupons = $site->coupons();
            $orders = new Orders($shop, $shop->addCoupons($coupons), $now);
            $added = $orders->add($site, $users);
            $commissions = $orders->addCommissions($site->commissions());

            $names = [];

            foreach ($users as $user) {
                $names[$user->id] = $user->email;
            }

            $notices = $site->notices();
            $articles = $site->articles();
            $cards = $site->giftCards();
            Contents::addNotices($notices);
            Contents::addArticles($articles);
            Contents::addGiftCards($cards);
            $tickets = Contents::addTickets($site->tickets(), $names);

            Config::set('enable_v2board_api', '1');
            Config::set('v2board_subscribe_path', $site->subscribePath());
            EarlierImport::record($now);
            // Without it, whoever has a plan without end could never start another one.
            Config::set('activate_immediately', '1');

            $trial = $site->trial();
            $trial_plan = array_find($plans, static fn (OldPlan $plan): bool => $plan->id === $trial?->plan_id);
            $trial_settings = $trial === null || $trial_plan === null ? [] : self::startWith($trial_plan, $trial, $access);

            foreach ([...$site->settings(), ...$trial_settings] as $item => $value) {
                Config::set($item, $value);
            }

            self::continueNumbers();

            $report->counts = [
                '用户' => count($users),
                '其中有套餐的' => count(array_filter($users, static fn (OldUser $user): bool => $user->hasAccess($now))),
                '套餐' => count($plans),
                '节点' => count($nodes),
                '付过款的订单' => $added['orders'],
                '其中还没开通、由定时任务接着开通的' => $added['opening'],
                '没有订单、补了一张的套餐' => $added['given'],
                '返利记录' => $commissions,
                '优惠券' => count($coupons),
                '礼品卡' => count($cards),
                '工单' => $tickets,
                '公告' => count($notices),
                '知识库文章' => count($articles),
            ];
            $report->notes = self::notes($site, $users, $plans, $coupons);

            if ($trial_settings !== []) {
                $report->notes[] = '新注册的人照旧送试用：套餐「' . $trial_plan->name . '」的等级和流量，' . $trial_settings['reg_class_time'] . ' 天'
                    . (fmod($trial->hours, 24) === 0.0 ? '' : '（旧站是 ' . $trial->hours . ' 小时，新站只能按整天算）') . '。要改在后台「设置 → 注册」';
            }

            return $report;
        });
        $report->notes = [...(new Templates())->add($site->templates()), ...$report->notes];

        return $report;
    }

    /**
     * @return array<string, string>
     */
    private static function startWith(OldPlan $plan, OldTrial $trial, Access $access): array
    {
        ['class' => $class, 'group' => $group] = $access->ofGroup($plan->group_id);

        return [
            'reg_class' => (string) $class,
            'reg_class_time' => (string) max(1, (int) ceil($trial->hours / 24)),
            'reg_traffic' => (string) $plan->traffic_gb,
            'reg_speed_limit' => (string) $plan->speed_limit,
            'reg_ip_limit' => (string) $plan->device_limit,
            'random_group' => (string) $group,
        ];
    }

    /**
     * @param list<OldUser> $users
     * @param list<OldPlan> $plans
     *
     * @return list<int>
     */
    private static function groups(array $users, array $plans): array
    {
        return array_values(array_unique(array_filter(
            [...array_column($users, 'group_id'), ...array_column($plans, 'group_id')],
            static fn (?int $id): bool => $id !== null
        )));
    }

    /**
     * PostgreSQL does not notice numbers that a row brings along.
     */
    private static function continueNumbers(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        TableLocks::limit(DB::connection());

        foreach (self::NUMBERED_TABLES as $name) {
            $next = (int) DB::connection()->table($name)->max('id') + 1;
            DB::schema()->table($name, static function (Blueprint $table) use ($next): void {
                $table->bigIncrements('id')->startingValue($next)->change();
            });
        }
    }

    /**
     * @param list<OldUser> $users
     * @param list<OldPlan> $plans
     * @param list<OldCoupon> $coupons
     *
     * @return list<string>
     */
    private static function notes(OldSite $site, array $users, array $plans, array $coupons): array
    {
        $notes = [];
        $empty = array_filter($plans, static fn (OldPlan $plan): bool => $plan->is_sold && $plan->traffic_gb === 0);

        if ($empty !== []) {
            $notes[] = '这些在卖的套餐流量是 0，旧站里就是一点也不给、不是不限，照样带过来了，买了用不了节点。要给流量，请在后台的商品里改：'
                . implode('、', array_column($empty, 'name'));
        }

        $staff = array_filter($users, static fn (OldUser $user): bool => $user->is_staff && ! $user->is_admin);

        if ($staff !== []) {
            $notes[] = '新站没有「员工」，这些人现在是普通用户：' . implode('、', array_column($staff, 'email'));
        }

        foreach ($coupons as $coupon) {
            if ($coupon->unfit !== '') {
                $notes[] = '优惠券 ' . $coupon->code . ' ' . $coupon->unfit . '，新站限不了，已停用';
            }
        }

        foreach ($site->warnings() as $warning) {
            $notes[] = $warning;
        }

        $notes[] = '旧站不查节点后端从哪个地址连过来，所以「节点 IP 检查」（checkNodeIp）已经关掉';

        foreach ($site->leftBehind() as $what => $count) {
            $notes[] = '没有带过来：' . $what . '，' . $count . ' 个';
        }

        return $notes;
    }
}
