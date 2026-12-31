<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Models\User;
use App\Services\MFA\TOTP;
use App\Services\MFA\WebAuthn;
use function is_string;
use function json_decode;

final class Identity
{
    public const ASK = '请先验证本人。这个页面上没有地方验证的话，请刷新后再试，还是没有就联系网站管理员。';
    public const NONE_HERE = '你的通行密钥是在本站另一个网址加的，这里用不了。请回到那个网址再改，打不开就联系管理员。';

    /** @return array<string, mixed> */
    public static function challenge(User $user): array
    {
        return WebAuthn::assertRequest($user, self::purpose($user));
    }

    /**
     * @param array<mixed> $proof
     *
     * @throws AccountRefused
     */
    public static function check(User $user, array $proof): void
    {
        $status = $user->checkMfaStatus();
        $given = static fn (string $name): string => is_string($proof['identity_' . $name] ?? null) ? $proof['identity_' . $name] : '';

        if ($status['elsewhere'] && $status['require']) {
            throw new AccountRefused(self::NONE_HERE);
        }

        if (! $status['require']) {
            $given('password') === '' ? throw new AccountRefused(self::ASK) : Login::checkPassword($user, $given('password'), '登录密码错误');

            return;
        }

        $result = match (true) {
            $given('key') !== '' => WebAuthn::assertHandle($user, self::purpose($user), (array) json_decode($given('key'), true)),
            $given('code') !== '' => TOTP::assertHandle($user, $given('code')),
            default => ['ret' => 0, 'msg' => self::ASK],
        };

        if ($result['ret'] !== 1) {
            throw new AccountRefused($result['msg']);
        }
    }

    private static function purpose(User $user): string
    {
        return 'identity:' . $user->id;
    }
}
