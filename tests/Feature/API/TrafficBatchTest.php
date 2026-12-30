<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\HourlyUsage;
use App\Models\Invoice;
use App\Models\Node;
use App\Models\Order;
use App\Models\Paylist;
use App\Models\User;
use App\Models\UserMoneyLog;
use App\Services\DynamicRate;
use App\Services\Node\NodeService;
use App\Services\Node\TrafficDelta;

beforeEach(function () {
    $this->nodes = [];
    $this->traffic_log = Config::query()->where('item', 'traffic_log')->value('value');
    $this->users = static fn (int $count): array => array_map(static fn (): User => nodeApiUser([
        'email' => 'payment-' . bin2hex(random_bytes(6)) . '@example.com',
        'u' => 5_000_000_000,
        'd' => 7_000_000_000,
        'transfer_today' => 6_000_000_000,
        'transfer_total' => 9_000_000_000_000,
    ]), range(1, $count));
});

afterEach(function () {
    foreach ([Invoice::class, Order::class, Paylist::class, UserMoneyLog::class, HourlyUsage::class] as $model) {
        $model::query()->delete();
    }

    array_map(static fn (Node $node) => $node->delete(), $this->nodes);
    User::query()->where('email', 'like', 'payment-%')->delete();
    $setting = Config::query()->where('item', 'traffic_log');
    $this->traffic_log === null ? $setting->delete() : $setting->update(['value' => $this->traffic_log]);
    Config::reload();
});

/**
 * What NodeService::recordTraffic() has to come to, one row after the other.
 *
 * @param list<TrafficDelta> $deltas
 */
function trafficOneByOne(Node $node, array $deltas): void
{
    $rate = DynamicRate::now($node);

    foreach ($deltas as $delta) {
        $traffic = round($delta->up + $delta->down);

        if ($delta->user_id !== 0 && ! User::query()->where('id', $delta->user_id)->exists()) {
            continue;
        }

        Node::query()->where('id', $node->id)->increment('node_bandwidth', $traffic);
        [$u, $d] = [round($delta->up * $rate), round($delta->down * $rate)];
        User::query()->where('id', $delta->user_id)->incrementEach(['u' => $u, 'd' => $d, 'transfer_total' => $traffic, 'transfer_today' => $u + $d]);
        $day = HourlyUsage::query()->firstOrNew(['user_id' => $delta->user_id, 'date' => date('Y-m-d')], ['usage' => '[0]']);
        $day->usage = json_encode([json_decode($day->usage)[0] + $traffic]);
        $day->save();
    }
}

it('adds up to the same as one row after the other', function (int $seed) {
    siteSetting('traffic_log', true);
    mt_srand($seed);
    $users = ($this->users)(130);
    $gone = array_pop($users);
    $gone->delete();
    $ids = array_column($users, 'id');
    $start = User::query()->whereIn('id', $ids)->get()->map(static fn (User $user): array => $user->only(['u', 'd', 'transfer_today', 'transfer_total']))->all();

    foreach ([0, 0.5, 1.15, 3] as $rate) {
        $this->nodes[] = nodeApiNode(14, [], ['traffic_rate' => $rate]);
    }

    $this->nodes[] = nodeApiNode(14, [], [
        'is_dynamic_rate' => 1,
        'dynamic_rate_type' => DynamicRate::RANGES,
        'dynamic_rate_config' => '{"ranges":[{"start":"00:00","end":"23:59","rate":1.7}]}',
    ]);
    $reports = array_map(function () use ($ids, $gone): array {
        shuffle($ids);
        // The last user is in no report, some are in one twice
        $reported = array_diff(array_slice($ids, 0, mt_rand(1, 128)), [max($ids)]);

        return [$this->nodes[mt_rand(0, 4)], array_map(static fn (int $id): TrafficDelta => new TrafficDelta(
            $id,
            mt_rand(0, 2 ** mt_rand(1, 42)),
            mt_rand(0, 2 ** mt_rand(1, 42)) / mt_rand(1, 2)
        ), [...$reported, ...array_slice($reported, 0, 3), $gone->id, 0])];
    }, range(1, 20));
    $result = fn (): array => [
        User::query()->whereIn('id', $ids)->orderBy('id')->get()->map(static fn (User $user): array => $user->only(['u', 'd', 'transfer_total', 'transfer_today']))->all(),
        array_map(static fn (Node $node): int => $node->refresh()->node_bandwidth, $this->nodes),
        HourlyUsage::query()->orderBy('user_id')->get()->map(static fn (HourlyUsage $day): array => [$day->user_id, array_sum(json_decode($day->usage, true))])->all(),
    ];

    foreach ($reports as [$node, $deltas]) {
        NodeService::recordTraffic($node, $deltas);
    }

    $batched = $result();
    User::query()->whereIn('id', $ids)->update($start[0]);
    Node::query()->whereIn('id', array_column($this->nodes, 'id'))->update(['node_bandwidth' => 0]);
    HourlyUsage::query()->delete();

    foreach ($reports as [$node, $deltas]) {
        trafficOneByOne($node, $deltas);
    }

    expect($batched)->toEqual($result())
        ->and($batched[0][array_search(max($ids), $ids, true)])->toEqual($start[0]);
})->with([1, 2, 3]);

it('takes a report of 3000 users', function () {
    siteSetting('traffic_log', true);
    $first = ($this->users)(1)[0];
    $columns = array_diff_key($first->getAttributes(), ['id' => 0]);

    foreach (array_chunk(range(1, 2999), 20) as $numbers) {
        User::query()->insert(array_map(static fn (int $number): array => [
            'email' => "payment-{$number}@example.com",
            'uuid' => \Ramsey\Uuid\Uuid::uuid4()->toString(),
            'api_token' => "batch-{$number}",
            'passwd' => "batch-{$number}",
        ] + $columns, $numbers));
    }

    $ids = User::query()->where('email', 'like', 'payment-%')->orderBy('id')->pluck('id')->all();
    $node = $this->nodes[] = nodeApiNode(14);
    $reported = [...$ids, $ids[2500], max($ids) + 1, 0];
    shuffle($reported);

    foreach ([1, 2] as $times) {
        NodeService::recordTraffic($node, array_map(static fn (int $id): TrafficDelta => new TrafficDelta($id, 10, 20), $reported));
        $users = User::query()->where('email', 'like', 'payment-%')->orderBy('id')->pluck('transfer_total', 'id')
            ->map(static fn (int|string $total): int => $total - 9_000_000_000_000);
        $usage = HourlyUsage::query()->pluck('usage', 'user_id')->map(static fn (string $usage): int => array_sum(json_decode($usage)));

        expect($users)->toHaveCount(3000)
            ->and($users->except($ids[2500])->unique()->values()->all())->toBe([30 * $times])
            ->and($users[$ids[2500]])->toBe(60 * $times)
            ->and($usage)->toHaveCount(3001)
            ->and($usage->except($ids[2500])->unique()->values()->all())->toBe([30 * $times])
            ->and($usage[$ids[2500]])->toBe(60 * $times)
            ->and($node->refresh()->node_bandwidth)->toBe(3002 * 30 * $times);
    }
});

it('loses nothing while nodes report at once and a user pays', function (int $all, int $in_a_report) {
    $users = ($this->users)($all);
    $ids = array_column($users, 'id');
    $this->nodes = array_map(static fn (): Node => nodeApiNode(14), range(1, 12));
    $payer = $users[0];
    $invoice = paymentInvoice($payer, '10');
    Order::query()->where('id', $invoice->order_id)->update(['product_content' => '{"time":"30","class":"1","class_time":"30","bandwidth":"10"}']);
    $paylist = Paylist::query()->create(['userid' => $payer->id, 'total' => '10', 'invoice_id' => $invoice->id, 'tradeno' => bin2hex(random_bytes(8)), 'gateway' => 'EPay Alipay']);
    $reported = array_fill_keys($ids, 0);

    $moves = array_map(static function (Node $node) use ($ids, $in_a_report, &$reported): array {
        shuffle($ids);
        $some = [$node->id % 2 === 0 ? max($ids) : min($ids), ...array_slice($ids, 0, $in_a_report)];

        foreach ($some as $id) {
            $reported[$id] += 10 * 30;
        }

        return ['traffic', $some[0], $node->id, implode(',', $some)];
    }, $this->nodes);
    race([...$moves, ['notify', $payer->id, $paylist->tradeno]]);

    foreach ($users as $user) {
        $user->refresh();
        expect($user->transfer_total)->toBe(9_000_000_000_000 + $reported[$user->id]);

        if ($user->id === $payer->id) {
            expect([$user->class, $user->transfer_enable])->toBe([1, 10 * 1024 ** 3])
                ->and($user->u + $user->d)->toBe($user->transfer_today)->toBeLessThanOrEqual($reported[$user->id]);
        } else {
            expect([$user->u, $user->d])->toBe([5_000_000_000 + intdiv($reported[$user->id], 3), 7_000_000_000 + intdiv($reported[$user->id], 3) * 2]);
        }
    }

    expect(array_sum(array_map(static fn (Node $node): int => $node->refresh()->node_bandwidth, $this->nodes)))->toBe(array_sum($reported));
})->with([[20, 7], [50, 11]]);
