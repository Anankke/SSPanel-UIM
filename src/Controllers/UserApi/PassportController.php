<?php

declare(strict_types=1);

namespace App\Controllers\UserApi;

use App\Models\Config;
use App\Models\User;
use App\Services\Account\AccountRefused;
use App\Services\Account\EmailCode;
use App\Services\Account\Login;
use App\Services\Account\SignUp;
use App\Services\Password;
use App\Services\RateLimit;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use voku\helper\AntiXSS;
use function explode;
use function hash;
use function strlen;
use function strtolower;
use function trim;

final class PassportController extends Base
{
    public function login(ServerRequest $request, Response $response): ResponseInterface
    {
        $email = self::email($request);
        self::limitLogins(RateLimit::source($_SERVER['REMOTE_ADDR']), hash('sha256', $email));
        $user = Login::byPassword($email, self::input($request, 'password'));

        if ($user->checkMfaStatus()['require']) {
            throw new AccountRefused('此账号开启了二步认证，请到网页登录：' . $_ENV['baseUrl']);
        }

        self::refuseBanned($user);
        Login::succeeded($user);

        return self::signedIn($response, $user);
    }

    public function register(ServerRequest $request, Response $response): ResponseInterface
    {
        $email = self::newEmail($request);
        $user = SignUp::register(
            $request,
            explode('@', $email)[0],
            $email,
            self::input($request, 'password'),
            strtolower(trim(self::input($request, 'invite_code'))),
            trim(self::input($request, 'email_code'))
        );
        self::refuseBanned($user);

        return self::signedIn($response, $user);
    }

    public function sendCode(ServerRequest $request, Response $response): ResponseInterface
    {
        $email = self::email($request);
        $ip = $_SERVER['REMOTE_ADDR'];

        match (self::input($request, 'isforget')) {
            '0' => EmailCode::sendToNewAddress(self::newEmail($request), $ip),
            '1' => EmailCode::sendForPasswordReset($email, $ip),
            default => EmailCode::send($email, $ip),
        };

        return self::answer($response);
    }

    public function forget(ServerRequest $request, Response $response): ResponseInterface
    {
        $password = self::input($request, 'password');

        if (strlen($password) < 8) {
            throw new AccountRefused('密码过短');
        }

        Password::reset(
            EmailCode::takeForPasswordReset(self::email($request), trim(self::input($request, 'email_code'))),
            $password
        );

        return self::answer($response);
    }

    private static function email(ServerRequest $request): string
    {
        return strtolower(trim(self::input($request, 'email')));
    }

    private static function newEmail(ServerRequest $request): string
    {
        return strtolower(trim((string) (new AntiXSS())->xss_clean(self::input($request, 'email'))));
    }

    /** @throws AccountRefused */
    private static function limitLogins(string ...$keys): void
    {
        foreach ($keys as $key) {
            if (Config::obtain('enable_rate_limit') && ! (new RateLimit())->checkRateLimit('user_api_login', $key)) {
                throw new AccountRefused('登录过于频繁，请十分钟后再试');
            }
        }
    }

    /** @throws AccountRefused */
    private static function refuseBanned(User $user): void
    {
        if ($user->isBanned()) {
            $reason = $user->account_standing === 'banned_detect' ? '触发审计规则' : $user->banned_reason;

            throw new AccountRefused('账号已被封禁' . ($reason ? '：' . $reason : ''));
        }
    }

    private static function signedIn(Response $response, User $user): ResponseInterface
    {
        return self::answer($response, [
            'token' => $user->api_token,
            'auth_data' => $user->api_token,
            'is_admin' => (int) $user->is_admin,
        ]);
    }
}
