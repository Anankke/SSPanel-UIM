<?php

declare(strict_types=1);

namespace App\Services\MFA;

use App\Models\Config;
use App\Models\MFADevice;
use App\Models\User;
use App\Services\Cache;
use App\Services\DB;
use App\Services\RateLimit;
use OTPHP\TOTP as Otp;
use Symfony\Component\Clock\Clock;
use function date;
use function intdiv;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function preg_match;
use function preg_replace;
use function str_ireplace;
use function trim;

final class TOTP
{
    private const STEP = 30;
    private const SECRET_BYTES = 20;
    private const WRONG = '验证码错误';
    private const NOT_ON = '您还没有注册TOTP设备，请先注册';
    private const USED = '这个码刚用过，等 App 换下一个再输';
    private const TOO_MANY = '验证码错得太多，请 24 小时后再试，或者用通行密钥。不是你在试的话，请马上重置密码。';
    private const ALREADY_ON = ['ret' => 0, 'msg' => '您已经注册过TOTP设备，请勿重复注册'];

    /** @return array<string, mixed> */
    public static function registerRequest(User $user): array
    {
        if (self::deviceOf($user->id) !== null) {
            return self::ALREADY_ON;
        }

        $secret = Otp::generate(Clock::get(), self::SECRET_BYTES)->getSecret();
        (new Cache())->initRedis()->setex('totp_register_' . $user->id, 300, $secret);

        return [
            'ret' => 1,
            'msg' => '',
            'token' => $secret,
            'url' => self::url($user, $secret),
        ];
    }

    /** @param non-empty-string $secret */
    public static function url(User $user, string $secret): string
    {
        $site = Config::obtain('appName');
        $issuer = self::label(is_string($site) ? $site : '');
        $totp = self::of($secret)->withLabel(self::label($user->email) ?: (string) $user->id);

        return ($issuer === '' ? $totp : $totp->withIssuer($issuer))->getProvisioningUri();
    }

    /** @return array<string, mixed> */
    public static function registerHandle(User $user, string $code): array
    {
        $redis = (new Cache())->initRedis();
        $secret = $redis->get('totp_register_' . $user->id);

        if (! is_string($secret) || $secret === '') {
            return ['ret' => 0, 'msg' => '二维码已过期，请重新启用', 'expired' => true];
        }

        $step = self::stepOf($secret, self::withoutSpaces($code));

        if ($step === null) {
            return ['ret' => 0, 'msg' => self::WRONG];
        }

        $userid = $user->id;
        $added = DB::connection()->transaction(static function () use ($userid, $secret, $step): bool {
            return User::findLocked($userid) !== null && self::deviceOf($userid) === null && (new MFADevice())->forceFill([
                'userid' => $userid,
                'name' => 'TOTP',
                'rawid' => 'TOTP',
                'body' => json_encode(['token' => $secret, 'last_step' => $step]),
                'type' => 'totp',
                'created_at' => date('Y-m-d H:i:s'),
                'used_at' => date('Y-m-d H:i:s'),
            ])->save();
        }, 3);

        if (! $added) {
            return self::ALREADY_ON;
        }

        $redis->del('totp_register_' . $userid);

        return ['ret' => 1, 'msg' => '注册成功'];
    }

    /** @return array<string, mixed> */
    public static function assertHandle(User $user, string $code): array
    {
        $id = self::deviceOf($user->id)?->id;
        $code = self::withoutSpaces($code);

        if ($id === null) {
            return ['ret' => 0, 'msg' => self::NOT_ON];
        }

        if (preg_match('/\A\d{6}\z/', $code) !== 1) {
            return ['ret' => 0, 'msg' => self::WRONG];
        }

        $limit = new RateLimit();

        if (! $limit->takeWrongCode($user->id)) {
            return ['ret' => 0, 'msg' => self::TOO_MANY];
        }

        $refusal = null;

        try {
            $refusal = DB::connection()->transaction(static fn (): ?string => self::spend($id, $code), 3);
        } finally {
            if ($refusal !== self::WRONG) {
                $limit->returnWrongCode($user->id);
            }
        }

        return ['ret' => $refusal === null ? 1 : 0, 'msg' => $refusal ?? ''];
    }

    private static function spend(int $id, string $code): ?string
    {
        $device = MFADevice::findLocked($id);
        $body = $device === null ? [] : (array) json_decode($device->body, true);
        $secret = $body['token'] ?? null;

        if ($device === null || ! is_string($secret) || preg_match('/\A[A-Z2-7]+=*\z/i', $secret) !== 1) {
            return self::NOT_ON;
        }

        $step = self::stepOf($secret, $code);

        if ($step === null) {
            return self::WRONG;
        }

        if ($step <= ($body['last_step'] ?? 0)) {
            return self::USED;
        }

        $device->body = (string) json_encode([...$body, 'last_step' => $step]);
        $device->used_at = date('Y-m-d H:i:s');
        $device->save();

        return null;
    }

    /** @param non-empty-string $secret */
    private static function stepOf(string $secret, string $code): ?int
    {
        $totp = self::of($secret);
        $now = intdiv(Clock::get()->now()->getTimestamp(), self::STEP);

        foreach ([$now - 1, $now, $now + 1] as $step) {
            if ($code !== '' && $totp->verify($code, max(0, $step * self::STEP))) {
                return $step;
            }
        }

        return null;
    }

    private static function deviceOf(int $userid): ?MFADevice
    {
        $devices = MFADevice::query();
        $devices->where('userid', $userid)->where('type', 'totp')->orderBy('id');

        return $devices->first();
    }

    /** @param non-empty-string $secret */
    private static function of(string $secret): Otp
    {
        return Otp::createFromSecret($secret, Clock::get());
    }

    private static function withoutSpaces(string $code): string
    {
        return (string) preg_replace('/\s+/u', '', $code);
    }

    // The library refuses a colon in either part of the label.
    private static function label(string $text): string
    {
        return trim(str_ireplace([':', '%3A'], ' ', $text));
    }
}
