<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\DB;
use App\Services\InviteRefused;
use App\Services\Mail;
use App\Utils\Tools;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use function max;
use function mb_scrub;
use function mb_strlen;
use function preg_replace;
use function trim;

/**
 * @property int    $id         记录ID
 * @property string $code       邀请码
 * @property int    $user_id    用户ID
 * @property string $note
 *
 * @mixin Builder
 */
final class InviteCode extends Model
{
    public const LONGEST_NOTE = 32;

    protected $connection = 'default';
    protected $table = 'user_invite_code';

    /**
     * @return string why nobody can sign up with the code of this user now, '' if they can
     */
    public static function refusal(User $inviter): string
    {
        $needed = (int) Config::obtain('invite_min_class');
        $class = (int) $inviter->class;

        return $class >= $needed ? '' : "等级达到 {$needed} 级才能邀请，你现在是 {$class} 级";
    }

    public static function limit(): int
    {
        return max(1, (int) Config::obtain('invite_code_limit'));
    }

    public static function linkPrefix(): string
    {
        $own = $_ENV['inviteUrl'] ?? '';

        return $own === '' ? Mail::siteUrl() . '/auth/register?code=' : $own;
    }

    public static function of(int $user_id): ?string
    {
        return self::query()->where('user_id', $user_id)->orderBy('id')->value('code');
    }

    /**
     * @return Collection<int, self>
     */
    public static function allOf(int $user_id): Collection
    {
        $codes = self::query()->where('user_id', $user_id)->orderBy('id')->get();

        if ($codes->isNotEmpty()) {
            return $codes;
        }

        return DB::connection()->transaction(static function () use ($user_id): Collection {
            User::findLocked($user_id);

            if (self::of($user_id) === null) {
                (new self())->add($user_id);
            }

            return self::query()->where('user_id', $user_id)->orderBy('id')->get();
        }, 3);
    }

    public static function make(User $user, string $note = ''): void
    {
        $refusal = self::refusal($user);

        if ($refusal !== '') {
            throw new InviteRefused($refusal);
        }

        $note = self::tidy($note);

        DB::connection()->transaction(static function () use ($user, $note): void {
            User::findLocked($user->id);

            if (self::query()->where('user_id', $user->id)->count() >= self::limit()) {
                throw new InviteRefused('最多 ' . self::limit() . ' 条，删掉不用的才能再建');
            }

            (new self())->add($user->id, $note);
        }, 3);
    }

    public function rename(string $note): void
    {
        $this->note = self::tidy($note);
        $this->save();
    }

    public function add(int $user_id, string $note = ''): string
    {
        $this->code = Tools::genRandomChar(10);
        $this->user_id = $user_id;
        $this->note = $note;
        $this->save();

        return $this->code;
    }

    private static function tidy(string $note): string
    {
        $note = trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', mb_scrub($note)));

        return mb_strlen($note) <= self::LONGEST_NOTE ? $note : throw new InviteRefused('备注最多 ' . self::LONGEST_NOTE . ' 个字');
    }
}
