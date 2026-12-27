<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Models\Config;
use App\Models\InviteCode;
use App\Models\LoginIp;
use App\Models\User;
use App\Services\Entitlement;
use App\Services\Extension;
use App\Services\Filter;
use App\Services\IM\ImType;
use App\Services\Refused;
use App\Services\Reward;
use App\Utils\Hash;
use App\Utils\Tools;
use Psr\Http\Message\ServerRequestInterface;
use Ramsey\Uuid\Uuid;
use SensitiveParameter;
use function date;
use function strlen;
use function time;

final class SignUp
{
    /**
     * A site may ban the new user, see Registration.
     *
     * @throws Refused
     */
    public static function register(
        ServerRequestInterface $request,
        string $name,
        string $email,
        #[SensitiveParameter]
        string $password,
        string $invite_code,
        string $email_code
    ): User {
        if (Config::obtain('reg_mode') === 'close') {
            throw new AccountRefused('未开放注册。');
        }

        if (strlen($password) < 8) {
            throw new AccountRefused('密码请大于8位');
        }

        $ref_by = self::inviter($invite_code);

        if (! Filter::checkEmailFilter($email)) {
            throw new AccountRefused('无效的邮箱');
        }

        if (User::query()->where('email', $email)->exists()) {
            throw new AccountRefused('这个邮箱已经注册过，请登录或找回密码');
        }

        if (Config::obtain('reg_email_verify')) {
            EmailCode::takeForNewAddress($email, $email_code);
        }

        $registration = Extension::get()->registration($request);
        $user = self::make($name, $email, $password, $ref_by);
        $registration?->apply($user);
        $user->save();
        $registration?->saved($user);

        if ($user->ref_by !== 0) {
            Reward::issueRegReward($user->id, $user->ref_by);
        }

        (new LoginIp())->collectLoginIP($_SERVER['REMOTE_ADDR'], 0, $user->id);

        return $user;
    }

    /**
     * A user as the settings for new ones say, not saved yet.
     */
    public static function make(string $name, string $email, #[SensitiveParameter] string $password, int $ref_by): User
    {
        $settings = Config::getClass('reg');
        $user = new User();
        $user->user_name = $name;
        $user->email = $email;
        $user->remark = '';
        $user->pass = Hash::passwordHash($password);
        $user->passwd = (string) Tools::genRandomChar(16);
        $user->uuid = Uuid::uuid4()->toString();
        $user->api_token = (string) Tools::genRandomChar(32);
        $user->port = Tools::getSsPort();
        $user->im_type = ImType::None->value;
        $user->im_value = '';
        $user->money = 0;
        $user->ref_by = $ref_by;
        $user->reg_date = date('Y-m-d H:i:s');
        $user->reg_ip = $_SERVER['REMOTE_ADDR'];
        $user->last_login_time = time();
        $user->fill([
            'method' => $settings['reg_method'],
            'daily_mail_enable' => $settings['reg_daily_report'],
            'theme' => '',
            'locale' => Config::obtain('locale'),
        ]);
        Entitlement::register($user);

        return $user;
    }

    public static function ownerOf(string $code): ?User
    {
        return User::query()->where('id', InviteCode::query()->where('code', $code)->value('user_id') ?? 0)->first();
    }

    /**
     * @throws AccountRefused
     */
    private static function inviter(string $code): int
    {
        if ($code === '') {
            return Config::obtain('reg_mode') === 'invite' ? throw new AccountRefused('邀请码不能为空') : 0;
        }

        $inviter = self::ownerOf($code);

        if ($inviter === null) {
            throw new AccountRefused('邀请码无效');
        }

        if (InviteCode::refusal($inviter) !== '') {
            return Config::obtain('reg_mode') === 'invite'
                ? throw new AccountRefused('邀请人的等级不够，这个邀请码现在不能用')
                : 0;
        }

        return $inviter->id;
    }
}
