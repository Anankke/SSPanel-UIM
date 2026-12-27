<?php

declare(strict_types=1);

namespace App\Models;

use App\Utils\Tools;
use Illuminate\Database\Query\Builder;

/**
 * @property int    $id         记录ID
 * @property string $code       邀请码
 * @property int    $user_id    用户ID
 *
 * @mixin Builder
 */
final class InviteCode extends Model
{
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

    /**
     * The code to show to a user. One who came from another panel may have more, which all work.
     */
    public static function of(int $user_id): ?string
    {
        return self::query()->where('user_id', $user_id)->orderBy('id')->value('code');
    }

    public function add(int $user_id): string
    {
        $this->code = Tools::genRandomChar(10);
        $this->user_id = $user_id;
        $this->save();

        return $this->code;
    }
}
