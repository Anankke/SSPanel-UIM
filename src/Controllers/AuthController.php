<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Config;
use App\Models\User;
use App\Services\Account\EmailCode;
use App\Services\Account\Login;
use App\Services\Account\SignUp;
use App\Services\Auth;
use App\Services\Captcha;
use App\Services\Extension;
use App\Services\MFA\PendingLogin;
use App\Services\MFA\TOTP;
use App\Services\MFA\WebAuthn;
use App\Services\RateLimit;
use App\Services\Refused;
use App\Utils\Cookie;
use App\Utils\ResponseHelper;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function hash;
use function hash_equals;
use function strtolower;
use function trim;

final class AuthController extends BaseController
{
    private const MFA_COOKIE = 'mfa_login';
    private const WEBAUTHN_COOKIE = 'webauthn_login';

    /**
     * @throws Exception
     */
    public function login(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $captcha = [];

        if (Config::obtain('enable_login_captcha')) {
            $captcha = Captcha::generate();
        }

        return $response->write($this->view()
            ->assign('base_url', $_ENV['baseUrl'])
            ->assign('captcha', $captcha)
            ->fetch('auth/login.tpl'));
    }

    public function loginHandle(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        if (Config::obtain('enable_login_captcha') && ! Captcha::verify($request->getParams())) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '系统无法接受你的验证结果，请刷新页面后重试。',
            ]);
        }

        $rememberMe = $request->getParam('remember_me') === 'true' ? 1 : 0;
        $email = strtolower(trim($this->antiXss->xss_clean(self::input($request, 'email'))));

        try {
            $user = Login::byPassword($email, self::input($request, 'password'));
        } catch (Refused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        if ($user->checkMfaStatus()['require']) {
            PendingLogin::create(Cookie::setToken(self::MFA_COOKIE, PendingLogin::TTL), [
                'userid' => $user->id,
                'password' => hash('sha256', $user->pass),
                'redir' => $this->pageAfterLogin(),
                'remember_me' => $rememberMe,
            ]);

            return $response
                ->withHeader('HX-Redirect', '/auth/mfa')
                ->withJson([
                    'ret' => 1,
                    'msg' => '请完成二步认证',
                ]);
        }

        $time = $rememberMe ? 86400 * Config::obtain('rememberMeDuration') : 3600;

        Auth::login($user->id, $time);
        Login::succeeded($user);

        return $response->withHeader('HX-Redirect', $this->pageAfterLogin());
    }

    public function mfaPage(ServerRequest $request, Response $response, $next): ResponseInterface
    {
        $method = self::pendingUser(PendingLogin::find(Cookie::getToken(self::MFA_COOKIE)))?->checkMfaStatus();
        if ($method === null || ! $method['require']) {
            Cookie::forget(self::MFA_COOKIE);
            return $response->withStatus(302)->withHeader('Location', '/auth/login');
        }
        return $response->write(
            $this->view()
                ->assign('base_url', $_ENV['baseUrl'])
                ->assign('method', $method)
                ->assign('none_here', WebAuthn::NONE_HERE)
                ->fetch('auth/mfa.tpl')
        );
    }

    /**
     * @throws Exception
     */
    public function register(ServerRequest $request, Response $response, $next): ResponseInterface
    {
        $captcha = [];
        $invite_code = $this->antiXss->xss_clean(self::input($request, 'code'));
        $is_dead_link = $invite_code !== '' && Config::obtain('reg_mode') === 'open'
            && SignUp::ownerOf(strtolower(trim($invite_code))) === null;

        if (Config::obtain('enable_reg_captcha') || Extension::get()->showRegistrationCaptcha($invite_code)) {
            $captcha = Captcha::generate();
        }

        return $response->write(
            $this->view()
                ->assign('invite_code', $is_dead_link ? '' : $invite_code)
                ->assign('is_dead_link', $is_dead_link)
                ->assign('base_url', $_ENV['baseUrl'])
                ->assign('captcha', $captcha)
                ->fetch('auth/register.tpl')
        );
    }

    public function sendVerify(ServerRequest $request, Response $response, $next): ResponseInterface
    {
        $email = strtolower(trim($this->antiXss->xss_clean(self::input($request, 'email'))));

        try {
            EmailCode::sendToNewAddress($email, $request->getServerParam('REMOTE_ADDR'));
        } catch (Refused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        return ResponseHelper::success($response, '验证码发送成功，请查收邮件。');
    }

    public function registerHandle(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        if (Config::obtain('enable_reg_captcha') && ! Captcha::verify($request->getParams())) {
            return ResponseHelper::error($response, '系统无法接受你的验证结果，请刷新页面后重试。');
        }

        if ($request->getParam('tos') !== 'true') {
            return ResponseHelper::error($response, '请同意服务条款');
        }

        $name = trim($this->antiXss->xss_clean(self::input($request, 'name')));

        if ($name === '') {
            return ResponseHelper::error($response, '请填写昵称');
        }

        $password = self::input($request, 'password');

        if ($password !== self::input($request, 'confirm_password')) {
            return ResponseHelper::error($response, '两次密码输入不符');
        }

        try {
            $user = SignUp::register(
                $request,
                $name,
                strtolower(trim($this->antiXss->xss_clean(self::input($request, 'email')))),
                $password,
                strtolower($this->antiXss->xss_clean(trim(self::input($request, 'invite_code')))),
                trim($this->antiXss->xss_clean(self::input($request, 'emailcode')))
            );
        } catch (Refused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        if (! $user->isBanned()) {
            Auth::login($user->id, 3600);
        }

        return $response->withHeader('HX-Redirect', $this->pageAfterLogin());
    }

    public function logout(ServerRequest $request, Response $response, $next): Response
    {
        Auth::logout();

        return $response->withStatus(302)->withHeader('Location', '/auth/login');
    }

    public function webauthnRequest(ServerRequest $request, Response $response, $next): ResponseInterface
    {
        if (Config::obtain('enable_rate_limit') && ! (new RateLimit())->checkRateLimit('webauthn_ip', RateLimit::source($_SERVER['REMOTE_ADDR']))) {
            return $response->withJson(['ret' => 0, 'msg' => '请求过于频繁，请稍后再试']);
        }

        $token = Cookie::setToken(self::WEBAUTHN_COOKIE, WebAuthn::CHALLENGE_TTL);

        return $response->withJson(WebAuthn::loginRequest($token));
    }

    public function webauthnHandle(ServerRequest $request, Response $response, $next): ResponseInterface
    {
        $data = $this->antiXss->xss_clean((array) $request->getParsedBody());
        $token = Cookie::getToken(self::WEBAUTHN_COOKIE);
        Cookie::forget(self::WEBAUTHN_COOKIE);
        $result = WebAuthn::loginHandle($token, $data);
        if ($result['ret'] !== 1) {
            return $response->withJson($result);
        }
        $rememberMe = $request->getParam('remember_me') === 'true';
        $time = $rememberMe ? 86400 * Config::obtain('rememberMeDuration') : 3600;
        Auth::login($result['user']->id, $time);
        Login::succeeded($result['user']);
        return $response->withJson([
            'ret' => 1,
            'msg' => '登录成功',
            'redir' => $this->pageAfterLogin(),
        ]);
    }

    public function totpHandle(ServerRequest $request, Response $response, $next): ResponseInterface
    {
        $code = $this->antiXss->xss_clean(self::input($request, 'code'));

        return $this->finishLogin($response, static fn (User $user): array => TOTP::assertHandle($user, $code));
    }

    public function fidoRequest(ServerRequest $request, Response $response, $next): ResponseInterface
    {
        $token = Cookie::getToken(self::MFA_COOKIE);
        $user = self::pendingUser(PendingLogin::find($token));
        if ($user === null) {
            return $this->loginExpired($response);
        }
        return $response->withJson(WebAuthn::assertRequest($user, PendingLogin::purpose($token)));
    }

    public function fidoHandle(ServerRequest $request, Response $response, $next): ResponseInterface
    {
        $data = $this->antiXss->xss_clean((array) $request->getParsedBody());

        return $this->finishLogin(
            $response,
            static fn (User $user, string $token): array => WebAuthn::assertHandle($user, PendingLogin::purpose($token), $data)
        );
    }

    // Null as well when the password has changed or no second step is needed any more.
    private static function pendingUser(?array $login): ?User
    {
        $user = $login === null ? null : (new User())->where('id', $login['userid'])->first();

        if ($user === null || ! $user->checkMfaStatus()['require']) {
            return null;
        }

        $password = hash('sha256', $user->pass);

        return hash_equals($login['password'] ?? $password, $password) ? $user : null;
    }

    private function finishLogin(Response $response, callable $assert): ResponseInterface
    {
        $token = Cookie::getToken(self::MFA_COOKIE);
        $login = PendingLogin::find($token);
        $user = self::pendingUser($login);

        try {
            if ($user !== null) {
                Login::takeAttempt($user->id);
            }
        } catch (Refused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        $attemptsLeft = $user === null ? null : PendingLogin::takeAttempt($token);
        if ($attemptsLeft === null) {
            return $this->loginExpired($response);
        }
        $result = $assert($user, $token);
        if ($result['ret'] !== 1) {
            if ($attemptsLeft > 0) {
                return $response->withJson($result);
            }
            PendingLogin::end($token);
            Cookie::forget(self::MFA_COOKIE);
            return $response->withJson(['ret' => 0, 'msg' => '验证失败次数过多，请重新登录']);
        }
        if (! PendingLogin::end($token)) {
            return $this->loginExpired($response);
        }
        Cookie::forget(self::MFA_COOKIE);
        $time = $login['remember_me'] ? 86400 * Config::obtain('rememberMeDuration') : 3600;
        Auth::login($user->id, $time);
        Login::succeeded($user);
        return $response
            ->withHeader('HX-Redirect', $login['redir'])
            ->withJson(['ret' => 1, 'msg' => '登录成功', 'redir' => $login['redir']]);
    }

    private function loginExpired(Response $response): ResponseInterface
    {
        Cookie::forget(self::MFA_COOKIE);

        return $response
            ->withHeader('HX-Redirect', '/auth/login')
            ->withJson(['ret' => 0, 'msg' => '登录会话已过期', 'redir' => '/auth/login']);
    }

    private function pageAfterLogin(): string
    {
        $page = Cookie::get('redir');

        if ($page === '') {
            return '/user';
        }

        Cookie::forget('redir');

        return $this->antiXss->xss_clean($page) ?: '/user';
    }
}
