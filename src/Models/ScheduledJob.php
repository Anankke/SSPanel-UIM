<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Query\Builder;

/**
 * @property string $name
 * @property string $slot
 * @property int $started_at_s 0 是还没跑过
 * @property int $succeeded_at_s 没跑过的是第一次见到它的时间
 * @property string $error
 *
 * @mixin Builder
 */
final class ScheduledJob extends Model
{
    public $incrementing = false;
    protected $connection = 'default';
    protected $table = 'scheduled_job';
    protected $primaryKey = 'name';
    protected $keyType = 'string';
}
