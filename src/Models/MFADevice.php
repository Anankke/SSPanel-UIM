<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Query\Builder;

/**
 * @property string $id
 * @property int $userid
 * @property string $name
 * @property string $rawid
 * @property string $body
 * @property string $created_at
 * @property string $used_at
 * @property string $type
 *
 * @mixin Builder
 */
final class MFADevice extends Model
{
    protected $connection = 'default';
    protected $table = 'mfa_devices';
}
