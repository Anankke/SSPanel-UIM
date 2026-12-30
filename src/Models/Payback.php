<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Query\Builder;
use function time;

/**
 * @property int $id
 * @property float $total
 * @property int $userid
 * @property int $ref_by
 * @property numeric-string $ref_get
 * @property int $invoice_id
 * @property int $datetime
 * @property numeric-string $taken_back
 * @property numeric-string $not_taken_back
 *
 * @mixin Builder
 */
final class Payback extends Model
{
    protected $connection = 'default';
    protected $table = 'payback';
    protected $casts = [
        'total' => 'decimal:2',
        'ref_get' => 'decimal:2',
        'taken_back' => 'decimal:2',
        'not_taken_back' => 'decimal:2',
    ];

    public function user(): \Illuminate\Database\Eloquent\Model|User|null
    {
        return (new User())->where('id', $this->userid)->first();
    }

    public function getUserNameAttribute(?string $value): string
    {
        return $value ?? $this->user()?->user_name ?? '已注销';
    }

    public function refUser(): \Illuminate\Database\Eloquent\Model|User|null
    {
        return (new User())->where('id', $this->ref_by)->first();
    }

    public function getRefUserNameAttribute(?string $value): string
    {
        return $value ?? $this->refUser()?->user_name ?? '已注销';
    }

    public function add(float $total, int $user_id, int $ref_by, float $ref_get, int $invoice_id): void
    {
        $this->total = $total;
        $this->userid = $user_id;
        $this->ref_by = $ref_by;
        $this->ref_get = $ref_get;
        $this->invoice_id = $invoice_id;
        $this->datetime = time();
        $this->save();
    }
}
