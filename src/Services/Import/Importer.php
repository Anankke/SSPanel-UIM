<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Models\Config;
use App\Models\Node;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\DB;
use Illuminate\Database\Schema\Blueprint;
use function array_column;
use function array_filter;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function iterator_to_array;

/**
 * Fills an empty site from another one, all of it or nothing.
 */
final class Importer
{
    private const EMPTY_TABLES = [User::class, Product::class, Order::class, Node::class];
    private const NUMBERED_TABLES = ['user', 'product', 'order', 'invoice', 'node'];

    /**
     * @throws ImportRefused
     */
    public static function run(OldSite $site, int $now): Report
    {
        self::check($site);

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
            // Without it, whoever has a plan without end could never start another one.
            Config::set('activate_immediately', '1');

            foreach ($site->settings() as $item => $value) {
                Config::set($item, $value);
            }

            self::continueNumbers();

            $report->counts = [
                '用户' => count($users),
                '其中有套餐的' => count(array_filter($users, static fn (OldUser $user): bool => $user->hasAccess($now))),
                '套餐' => count($plans),
                '节点' => count($nodes),
                '付过款的订单' => $added['orders'],
                '没有订单、补了一张的套餐' => $added['given'],
                '返利记录' => $commissions,
                '优惠券' => count($coupons),
                '礼品卡' => count($cards),
                '工单' => $tickets,
                '公告' => count($notices),
                '知识库文章' => count($articles),
            ];
            $report->notes = self::notes($site, $users, $coupons);

            return $report;
        });
        $report->notes = [...(new Templates())->add($site->templates()), ...$report->notes];

        return $report;
    }

    /**
     * @throws ImportRefused
     */
    private static function check(OldSite $site): void
    {
        if (DB::connection()->getDriverName() === 'sqlsrv') {
            throw new ImportRefused('新站用 SQL Server 时不能导入：它不让指定编号');
        }

        foreach (self::EMPTY_TABLES as $model) {
            if ($model::query()->exists()) {
                throw new ImportRefused('新站的库里已经有数据，只能往空库里导：请清空重建，再跑 Migration new 和 Tool importSetting');
            }
        }

        if (Config::obtain('theme') === '') {
            throw new ImportRefused('请先跑 php xcat Tool importSetting');
        }

        $obstacles = $site->obstacles();

        if ($obstacles !== []) {
            throw new ImportRefused(implode("\n", $obstacles));
        }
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

        foreach (self::NUMBERED_TABLES as $name) {
            $next = (int) DB::connection()->table($name)->max('id') + 1;
            DB::schema()->table($name, static function (Blueprint $table) use ($next): void {
                $table->bigIncrements('id')->startingValue($next)->change();
            });
        }
    }

    /**
     * @param list<OldUser> $users
     * @param list<OldCoupon> $coupons
     *
     * @return list<string>
     */
    private static function notes(OldSite $site, array $users, array $coupons): array
    {
        $notes = [];
        $without_password = count(array_filter($users, static fn (OldUser $user): bool => $user->password_hash === null));
        $staff = array_filter($users, static fn (OldUser $user): bool => $user->is_staff && ! $user->is_admin);

        if ($without_password > 0) {
            $notes[] = $without_password . ' 个用户的密码是更早的面板留下的写法，新站不认，他们要走「忘记密码」';
        }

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
