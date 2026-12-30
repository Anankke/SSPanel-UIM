<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Query\Builder;

/**
 * @property int    $id       工单ID
 * @property string $title    工单标题
 * @property string $content  工单内容
 * @property int    $userid   用户ID
 * @property int    $datetime 创建时间
 * @property string $status   工单状态
 * @property string $type     工单类型
 *
 * @mixin Builder
 */
final class Ticket extends Model
{
    public const array TYPES = [
        'howto' => '使用',
        'billing' => '财务',
        'account' => '账户',
        'other' => '其他',
    ];

    public const array STATUSES = [
        'closed' => '已结单',
        'open_wait_user' => '等待用户回复',
        'open_wait_admin' => '进行中',
    ];

    public bool $isUserTold = true;

    protected $connection = 'default';
    protected $table = 'ticket';
    protected $attributes = [
        'content' => '{}',
    ];

    /**
     * 工单类型
     */
    public function type(): string
    {
        return self::TYPES[$this->type] ?? '其他';
    }

    /**
     * 工单状态
     */
    public function status(): string
    {
        return self::STATUSES[$this->status] ?? '未知';
    }
}
