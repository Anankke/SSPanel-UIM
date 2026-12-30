<?php

declare(strict_types=1);

namespace App\Services\Node;

use App\Models\Config;
use App\Models\DetectLog;
use App\Models\DetectRule;
use App\Models\HourlyUsage;
use App\Models\Node;
use App\Models\OnlineLog;
use App\Models\User;
use App\Services\AccountStanding;
use App\Services\DB;
use App\Services\DynamicRate;
use App\Services\Extension;
use App\Services\PerRow;
use App\Utils\DetectRegex;
use App\Utils\Tools;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use stdClass;
use Throwable;
use function array_chunk;
use function array_column;
use function array_count_values;
use function array_filter;
use function array_flip;
use function array_keys;
use function array_map;
use function array_unique;
use function count;
use function date;
use function error_log;
use function in_array;
use function inet_ntop;
use function inet_pton;
use function intval;
use function ksort;
use function min;
use function round;
use function time;

final class NodeService
{
    public const ALIVE_WINDOW = 90;

    private const TRAFFIC_REPORT_KEEP = 86400 * 3;
    // SQL Server takes 2100 values in a query
    private const ROWS_AT_ONCE = 400;

    public static function usersOf(Node $node): Builder
    {
        return User::query()->where(
            'account_standing',
            'active'
        )->where(
            static function ($query): void {
                $query->where('class_expire', '>', date('Y-m-d H:i:s'));

                if (Config::obtain('free_node_access')) {
                    $query->orWhere('class', 0);
                }
            }
        )->where(
            static function ($query) use ($node): void {
                $query->where('class', '>=', $node->node_class)
                    ->where(static function ($query) use ($node): void {
                        if ($node->node_group !== 0) {
                            $query->where('node_group', $node->node_group);
                        }
                    });
            }
        )->orWhere(
            'is_admin',
            1
        );
    }

    /**
     * 没停用的节点，不显示的也在。落地节点停用了，它的中转入口也算停用
     */
    public static function nodesInService(): Builder
    {
        return Node::query()->where('type', '<>', Node::OFF)
            ->whereNotIn('parent_id', Node::query()->where('type', Node::OFF)->select('id'));
    }

    /**
     * 给用户看的节点
     */
    public static function shownNodes(): Builder
    {
        return self::nodesInService()->where('type', Node::SHOWN);
    }

    public static function nodesOf(User $user, bool $all_classes = false): Builder
    {
        $query = self::shownNodes();

        if (! $all_classes) {
            $query->where('node_class', '<=', $user->class);
        }

        if (! $user->is_admin) {
            $query->whereIn('node_group', $user->node_group !== 0 ? [0, $user->node_group] : [0]);
        }

        return $query->where(static function ($query): void {
            $query->where('node_bandwidth_limit', 0)
                ->orWhereColumn('node_bandwidth', '<', 'node_bandwidth_limit');
        });
    }

    /**
     * 中转入口没有自己的后端，在线时间跟着落地节点
     */
    public static function beat(Node $node): void
    {
        $now = time();
        $node->update(['node_heartbeat' => $now]);
        Node::query()->where('parent_id', $node->id)->update(['node_heartbeat' => $now]);
    }

    /**
     * 记一次心跳，返回节点现在要服务的用户
     *
     * @return list<stdClass>
     */
    public static function servedUsers(Node $node): array
    {
        self::beat($node);

        return self::currentUsers($node);
    }

    /**
     * 这个值一样的节点，currentUsers() 给的也一样；它多看节点的一样东西，这里也要加上
     */
    public static function audience(Node $node): string
    {
        return self::servesNobody($node) ? 'nobody' : $node->node_class . ':' . $node->node_group;
    }

    /**
     * 节点现在要服务的用户；停用或流量用尽时没有，节点收到空表才会断开用户，收到错误会沿用旧表。
     * 给的是数据行，不是 User：每个节点每分钟都来要，几万个用户都建模型太慢
     *
     * @return list<stdClass>
     */
    public static function currentUsers(Node $node): array
    {
        if (self::servesNobody($node)) {
            return [];
        }

        // Some databases return an updated row last: the list has to stay the same for a node to skip it.
        $users = self::usersOf($node)->toBase()->orderBy('id')->get([
            'id',
            'u',
            'd',
            'transfer_enable',
            'node_speedlimit',
            'node_iplimit',
            'method',
            'port',
            'passwd',
            'uuid',
        ]);
        $alive_counts = null;
        $served = [];

        foreach ($users as $user) {
            if ($user->transfer_enable <= $user->u + $user->d) {
                if (! Config::obtain('keep_connect')) {
                    continue;
                }

                // 流量耗尽用户限速至 1Mbps
                $user->node_speedlimit = 1;
            }

            if ($user->node_iplimit !== 0) {
                $alive_counts ??= self::aliveCounts();

                if ($user->node_iplimit < ($alive_counts[$user->id] ?? 0)) {
                    continue;
                }
            }

            $served[] = $user;
        }

        return $served;
    }

    /**
     * 用户在这个节点上的限速，Mbps，0 为不限
     */
    public static function speedLimit(Node $node, stdClass $user): int
    {
        $limits = array_filter([$node->node_speedlimit, $user->node_speedlimit]);

        return $limits === [] ? 0 : min($limits);
    }

    /**
     * @return array<int, int> 用户 ID => 在线 IP 数
     */
    public static function aliveCounts(): array
    {
        return array_count_values(
            OnlineLog::query()->where('last_time', '>', time() - self::ALIVE_WINDOW)->pluck('user_id')->all()
        );
    }

    /**
     * @return array<int, string>
     */
    public static function aliveIps(int $user_id): array
    {
        return OnlineLog::query()->where('user_id', $user_id)
            ->where('last_time', '>', time() - self::ALIVE_WINDOW)->pluck('ip')->all();
    }

    /**
     * 整批要么全记要么全不记，不存在的用户忽略；同一节点带同一个 $report_id 再来的不再记。
     * $draining 是已被换下、只等旧连接结束的进程报的，它的人数不是整个节点的，不写 online_user
     *
     * @param array<int, TrafficDelta> $deltas
     */
    public static function recordTraffic(
        Node $node,
        array $deltas,
        ?string $report_id = null,
        bool $draining = false
    ): void {
        $rate = DynamicRate::now($node);
        $is_traffic_log = Config::obtain('traffic_log');

        $ran_out = DB::connection()->transaction(static function () use ($node, $deltas, $report_id, $draining, $rate, $is_traffic_log): bool {
            $deltas = self::lockUsers($deltas);

            if ($report_id !== null && ! self::claimReport($node, $report_id)) {
                return false;
            }

            $now = time();
            $sum = 0;
            $billed = [];
            $used = [];
            $usage = [];
            $left = self::trafficLeft(self::userIds($deltas));
            $ran_out = false;

            foreach ($deltas as $delta) {
                $delta = Extension::get()->billedTraffic($node, $delta);
                $traffic = round($delta->up + $delta->down);
                $sum += $traffic;

                if ($delta->user_id !== 0) {
                    [$u, $d] = [round($delta->up * $rate), round($delta->down * $rate)];
                    $more = ['u' => $u, 'd' => $d, 'transfer_total' => $traffic, 'transfer_today' => $u + $d];

                    foreach ($more as $column => $bytes) {
                        $used[$delta->user_id][$column] = ($used[$delta->user_id][$column] ?? 0) + $bytes;
                    }

                    $billed[] = $delta;
                    $ran_out = $ran_out || $left[$delta->user_id] > 0 && $left[$delta->user_id] <= $u + $d;
                    $left[$delta->user_id] -= $u + $d;
                }

                $usage[$delta->user_id] = ($usage[$delta->user_id] ?? 0) + $traffic;
            }

            self::addUsed($used, $now);

            if ($is_traffic_log) {
                HourlyUsage::record(array_map(intval(...), $usage));
            }

            (new Node())->where('id', $node->id)->incrementEach(
                ['node_bandwidth' => $sum],
                $draining ? [] : ['online_user' => count(array_unique(self::userIds($deltas)))]
            );
            Extension::get()->trafficRecorded($node, $billed, $rate, $now);
            $node_left = $node->node_bandwidth_limit - $node->node_bandwidth;

            return $ran_out || $node_left > 0 && $node_left <= $sum;
        }, 3);

        if ($ran_out) {
            PushNotice::due();
        }
    }

    public static function forgetOldTrafficReports(): void
    {
        DB::table('node_traffic_report')->where('applied_at_s', '<', time() - self::TRAFFIC_REPORT_KEEP)->delete();
    }

    /**
     * @param list<AliveIp> $ips 不是 IP 的跳过
     * @param list<string> $known 站点自己已经收到过的，写成「用户 ID 空格 IP」，不再给它
     */
    public static function recordAliveIps(Node $node, array $ips, array $known = []): void
    {
        $now = time();
        $rows = [];
        $recorded = [];

        foreach ($ips as $alive) {
            $ip = self::normalizeIp($alive->ip);

            if ($ip === null) {
                continue;
            }

            $key = $alive->user_id . ' ' . $ip;
            $rows[$key] = [
                'user_id' => $alive->user_id,
                'ip' => $ip,
                'node_id' => $node->id,
                'first_time' => $now,
                'last_time' => $now,
            ];

            if (! in_array($key, $known, true)) {
                $recorded[] = new AliveIp($alive->user_id, (new OnlineLog(['ip' => $ip]))->ip());
            }
        }

        // The same order for every node, or two that report the same users lock each other out
        ksort($rows);

        foreach (array_chunk($rows, self::ROWS_AT_ONCE) as $chunk) {
            DB::connection()->transaction(static function () use ($chunk): void {
                (new OnlineLog())->upsert($chunk, ['user_id', 'ip'], ['node_id', 'last_time']);
            }, 3);
        }

        Extension::get()->aliveIpsRecorded($node, $recorded, $now);
    }

    /**
     * 用户能不能从这个 IP 连上来；能就当场记为在线，否则下次上报之前别的 IP 还会被放进来。
     * 锁住用户行，几个节点同时来要最后一个名额时只有一个拿得到
     */
    public static function claimDevice(Node $node, int $user_id, string $ip): bool
    {
        $ip = self::normalizeIp($ip);

        return $ip !== null && $node->type !== Node::OFF && DB::connection()->transaction(static function () use ($node, $user_id, $ip): bool {
            $limit = User::query()->where('id', $user_id)->lockForUpdate()->value('node_iplimit');

            if ($limit === null) {
                return false;
            }

            if ($limit !== 0) {
                $online = self::aliveIps($user_id);

                if (count($online) >= $limit && ! in_array($ip, $online, true)) {
                    return false;
                }
            }

            self::recordAliveIps($node, [new AliveIp($user_id, $ip)]);

            return true;
        }, 3);
    }

    /**
     * online_log.ip 存的写法：IPv4 映射成 IPv6，IPv6 用压缩小写；不是 IP 时为 null
     */
    public static function normalizeIp(string $ip): ?string
    {
        if (Tools::isIPv4($ip)) {
            return '::ffff:' . $ip;
        }

        return Tools::isIPv6($ip) ? inet_ntop(inet_pton($ip)) : null;
    }

    /**
     * @return Collection<int, DetectRule>
     */
    public static function auditRules(): Collection
    {
        return DetectRule::query()->orderBy('id')->get();
    }

    /**
     * 明文规则。v2node 和 V2bX 碰到一条编译不了的就整个退出，所以写法不对的不给
     *
     * @return Collection<int, DetectRule>
     */
    public static function textAuditRules(): Collection
    {
        return self::auditRules()->filter(
            static fn (DetectRule $rule): bool => $rule->type === 1 && DetectRegex::problem($rule->regex) === null
        );
    }

    /**
     * @param list<AuditHit> $hits
     */
    public static function recordAuditHits(Node $node, array $hits): void
    {
        $now = time();

        foreach (array_chunk($hits, self::ROWS_AT_ONCE) as $chunk) {
            (new DetectLog())->insert(array_map(static fn (AuditHit $hit): array => [
                'user_id' => $hit->user_id,
                'list_id' => $hit->rule_id,
                'node_id' => $node->id,
                'datetime' => $now,
            ], $chunk));
        }

        if (! Config::obtain('enable_detect_ban')) {
            return;
        }

        foreach (array_unique(array_column($hits, 'user_id')) as $user_id) {
            try {
                AccountStanding::countDetections($user_id);
            } catch (Throwable $e) {
                // The hits are stored: an error would have the node send them again, the next cron run counts them
                error_log($e->getMessage());
            }
        }
    }

    /**
     * @param array<int, TrafficDelta> $deltas
     *
     * @return array<int, int>
     */
    private static function userIds(array $deltas): array
    {
        return array_filter(array_column($deltas, 'user_id'));
    }

    private static function servesNobody(Node $node): bool
    {
        return $node->type === Node::OFF || $node->node_bandwidth_limit !== 0 && $node->node_bandwidth_limit <= $node->node_bandwidth;
    }

    // 必须是事务里的第一条语句，列一次取齐：之前有普通读，HourlyUsage 会读到旧数；之后再读 user，SQL Server 会互锁
    /**
     * 必须是事务里的第一条语句：按 id 升序加锁，两个节点同时上报同一批用户时不会互锁；
     * HourlyUsage 的读改写靠这把锁排队，锁之前不能有普通读。
     * 只取 id：多取一列，MariaDB 11 锁的行就可能比 addUsed() 扫到的少，几份上报会互锁
     *
     * @param array<int, TrafficDelta> $deltas
     *
     * @return array<int, TrafficDelta> 去掉不存在的用户
     */
    private static function lockUsers(array $deltas): array
    {
        $ids = self::userIds($deltas);
        $locked = $ids === [] ? [] : array_flip(
            User::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id')->all()
        );

        return array_filter(
            $deltas,
            static fn (TrafficDelta $delta): bool => $delta->user_id === 0 || isset($locked[$delta->user_id])
        );
    }

    /**
     * @param array<int, int> $user_ids
     *
     * @return array<int, int|float> 用户 ID => 还剩多少流量
     */
    private static function trafficLeft(array $user_ids): array
    {
        return $user_ids === [] ? [] : User::query()->toBase()->whereIn('id', $user_ids)->get(['id', 'transfer_enable', 'u', 'd'])
            ->mapWithKeys(static fn (stdClass $user): array => [$user->id => $user->transfer_enable - $user->u - $user->d])->all();
    }

    /**
     * @param array<int, array<string, int|float>> $used 用户 ID => 各列加多少
     */
    private static function addUsed(array $used, int $now): void
    {
        ksort($used);

        foreach (array_chunk($used, PerRow::atOnce(), true) as $chunk) {
            $values = ['last_use_time' => $now];

            foreach (['u', 'd', 'transfer_total', 'transfer_today'] as $column) {
                $values[$column] = PerRow::add($column, array_map(static fn (array $more): int|float => $more[$column], $chunk));
            }

            // 没有 limit，MariaDB 会扫全表，去等别的上报锁着的行，互锁
            User::query()->whereIn('id', array_keys($chunk))->limit(count($chunk))->update($values);
        }
    }

    /**
     * 先锁节点行再查：同一节点的上报因此排队，前一次提交了的这里一定查得到
     */
    private static function claimReport(Node $node, string $report_id): bool
    {
        (new Node())->where('id', $node->id)->lockForUpdate()->value('id');

        $report = ['node_id' => $node->id, 'report_id' => $report_id];

        if (DB::table('node_traffic_report')->where($report)->exists()) {
            return false;
        }

        return DB::table('node_traffic_report')->insert([...$report, 'applied_at_s' => time()]);
    }
}
