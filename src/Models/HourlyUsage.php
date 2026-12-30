<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\ById;
use App\Services\PerRow;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use function array_chunk;
use function array_fill;
use function array_keys;
use function date;
use function json_decode;
use function json_encode;
use function ksort;

/**
 * @property int $id           记录ID
 * @property int $user_id      用户ID
 * @property string $date      记录日期
 * @property string $usage     流量用量
 *
 * @mixin Builder
 */
final class HourlyUsage extends Model
{
    protected $connection = 'default';
    protected $table = 'hourly_usage';
    protected $attributes = [
        'usage' => '{}',
    ];

    /**
     * Adds to the current hour. The caller holds the locks of the users.
     *
     * @param array<int, int> $bytes by user id
     */
    public static function record(array $bytes): void
    {
        $hour = (int) date('H');
        $date = date('Y-m-d');
        $today = new Collection();

        foreach (array_chunk(array_keys($bytes), self::IDS_AT_ONCE) as $user_ids) {
            $today = $today->concat(self::query()->whereIn('user_id', $user_ids)->where('date', $date)->get());
        }

        $today = $today->keyBy('user_id');
        $new = [];
        $changed = [];

        foreach ($bytes as $user_id => $used) {
            $row = $today->get($user_id);
            $hours = $row === null ? array_fill(0, 24, 0) : json_decode($row->usage, true);
            $hours[$hour] += $used;

            if ($row === null) {
                $new[] = ['user_id' => $user_id, 'date' => $date, 'usage' => json_encode($hours)];
            } else {
                $changed[$row->id] = json_encode($hours);
            }
        }

        ksort($changed);

        foreach (array_chunk($changed, PerRow::atOnce(), true) as $usage) {
            self::query()->from(new ById('hourly_usage'))->whereIn('id', array_keys($usage))->update(['usage' => PerRow::set('usage', $usage)]);
        }

        foreach (array_chunk($new, 500) as $rows) {
            self::query()->insert($rows);
        }
    }
}
