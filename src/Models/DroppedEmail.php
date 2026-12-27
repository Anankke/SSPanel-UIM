<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use function array_chunk;
use function array_values;
use function json_decode;
use function mb_strtolower;
use function mb_substr;
use function preg_quote;
use function preg_replace;
use function strrpos;
use function substr;
use function time;
use function trim;

/**
 * Mails that were not sent within a day, without the address and the text of any of them.
 *
 * @property int    $id     记录ID
 * @property int    $time   丢弃时间
 * @property string $domain 收件人邮箱的域名
 * @property string $reason 最后一次没发出去的原因，不带收件人邮箱
 * @property int    $count  封数
 *
 * @mixin Builder
 */
final class DroppedEmail extends Model
{
    public const KEPT_DAYS = 7;

    private const REASON_LENGTH = 255;

    protected $connection = 'default';
    protected $table = 'email_dropped';

    /**
     * @param Collection<int, EmailQueue> $emails
     */
    public static function record(Collection $emails): void
    {
        $rows = [];

        foreach ($emails as $email) {
            $domain = self::domainOf($email->to_email);
            $reason = (string) (json_decode($email->array)->_retry->error ?? '') ?: '一直没有轮到它，定时任务停过，或者队列太长';
            $rows[$domain . "\n" . $reason] ??= ['time' => time(), 'domain' => $domain, 'reason' => $reason, 'count' => 0];
            $rows[$domain . "\n" . $reason]['count']++;
        }

        foreach (array_chunk(array_values($rows), 500) as $chunk) {
            self::query()->insert($chunk);
        }
    }

    /**
     * @return string the reason, short enough to keep, without the address of the mail
     */
    public static function reasonWithout(string $address, string $reason): string
    {
        $local = preg_quote(substr($address, 0, (int) strrpos($address, '@')), '/');
        $domain = preg_quote(self::domainOf($address), '/');
        $part = '[^\s<>"\'()\[\]=:;,&]+';

        $reason = (string) preg_replace("/{$part}(?:@|%40){$domain}|{$local}(?:@|%40){$part}/iu", '***', $reason);

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $reason)), 0, self::REASON_LENGTH);
    }

    public static function forgetOld(): void
    {
        self::query()->where('time', '<', time() - self::KEPT_DAYS * 86400)->delete();
    }

    private static function domainOf(string $address): string
    {
        return mb_strtolower(substr($address, (int) strrpos($address, '@') + 1));
    }
}
