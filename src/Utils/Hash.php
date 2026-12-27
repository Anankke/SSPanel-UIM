<?php

declare(strict_types=1);

namespace App\Utils;

use function hash;
use function password_hash;
use function password_verify;
use function substr;
use const PASSWORD_ARGON2I;
use const PASSWORD_ARGON2ID;
use const PASSWORD_BCRYPT;

final class Hash
{
    public static function cookieHash($pass, $uid, $expire_in): string
    {
        return substr(hash('sha3-256', $pass . $_ENV['key'] . $uid . '|' . $expire_in), 5, 45);
    }

    public static function ipHash($ip, $uid, $expire_in): string
    {
        return substr(hash('sha3-256', $ip . $_ENV['key'] . $uid . $expire_in), 5, 45);
    }

    public static function deviceHash($ua, $uid, $expire_in): string
    {
        return substr(hash('sha3-256', $ua . $_ENV['key'] . $uid . $expire_in), 5, 45);
    }

    public static function checkPassword($hashedPassword, $password): bool
    {
        return LegacyPassword::is($hashedPassword)
            ? LegacyPassword::verify($password, $hashedPassword)
            : password_verify($password, $hashedPassword);
    }

    public static function passwordHash($pass): string
    {
        $method = $_ENV['pwdMethod'];

        return match ($method) {
            'argon2i' => password_hash($pass, PASSWORD_ARGON2I),
            'argon2id' => password_hash($pass, PASSWORD_ARGON2ID),
            default => password_hash($pass, PASSWORD_BCRYPT),
        };
    }
}
