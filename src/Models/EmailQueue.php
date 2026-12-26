<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use function json_decode;
use function json_encode;
use function time;

/**
 * @property int    $id       记录ID
 * @property string $to_email 收件人邮箱
 * @property string $subject  邮件主题
 * @property string $template 邮件模板
 * @property string $array    模板内容
 * @property int    $time     添加时间
 *
 * @mixin Builder
 */
final class EmailQueue extends Model
{
    protected $connection = 'default';
    protected $table = 'email_queue';
    protected $attributes = [
        'array' => '{}',
    ];

    public function add($to, $subject, $template, $array): void
    {
        $this->to_email = $to;
        $this->subject = $subject;
        $this->template = $template;
        $this->time = time();
        $this->array = json_encode($array);
        $this->save();
    }

    /**
     * The same mail to many users, written at once
     *
     * @param Collection<int, User> $users
     * @param array<string, mixed> $array
     */
    public static function addForAll(Collection $users, string $subject, string $template, array $array): void
    {
        self::query()->insert($users->map(static fn (User $user): array => [
            'to_email' => $user->email,
            'subject' => $subject,
            'template' => $template,
            'time' => time(),
            'array' => json_encode(['user' => $user, ...$array]),
        ])->all());
    }

    public function due(): int
    {
        return json_decode($this->array)->_retry->due ?? 0;
    }

    /**
     * 占住这封信到 $until 为止，别的进程先占住时返回 false
     */
    public function hold(int $until): bool
    {
        $array = (object) json_decode($this->array);
        $array->_retry = ['tries' => $array->_retry->tries ?? 0, 'due' => $until];
        $held = json_encode($array);
        $updated = (new EmailQueue())->where('id', $this->id)
            ->where('array', $this->array)
            ->update(['array' => $held]);
        $this->array = $held;

        return $updated === 1;
    }
}
