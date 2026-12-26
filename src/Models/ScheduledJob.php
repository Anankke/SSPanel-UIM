<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Query\Builder;

/**
 * @property string $name           任务名
 * @property string $slot           上次跑的是哪一格
 * @property int    $started_at_s   上次开始的时间，0 是还没跑过
 * @property int    $succeeded_at_s 上次跑成的时间，没跑过的是第一次见到它的时间
 * @property string $error          从那以后最近一次的报错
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
