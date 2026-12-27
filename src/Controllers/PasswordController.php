<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Config;
use App\Models\User;
use App\Services\Cache;
use App\Services\Captcha;
use App\Services\Mail\MailException;
use App\Services\Password;
use App\Services\RateLimit;
use App\Utils\ResponseHelper;
use Psr\Http\Message\ResponseInterface;
use RedisException;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Smarty\Exception;
use function error_log;
use function strlen;
use function strtolower;
use function trim;

final class PasswordController extends BaseController
{
    private const LINK_EXPIRED = '这个重置链接已经失效或用过，请重新发送邮件';

    /**
     * @throws Exception
     */
    public function reset(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $this->resetPage($response, '');
    }

    public function handleReset(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        if (Config::obtain('enable_reset_password_captcha')) {
            $ret = Captcha::verify($request->getParams());

            if (! $ret) {
                return ResponseHelper::error($response, '系统无法接受你的验证结果，请刷新页面后重试');
            }
        }

        $email = strtolower(trim($this->antiXss->xss_clean(self::input($request, 'email'))));

        if ($email === '') {
            return ResponseHelper::error($response, '未填写邮箱');
        }

        if (! (new RateLimit())->checkRateLimit('email_request_ip', $request->getServerParam('REMOTE_ADDR')) ||
            ! (new RateLimit())->checkRateLimit('email_request_address', $email)
        ) {
            return ResponseHelper::error($response, '你的请求过于频繁，请稍后再试');
        }

        $user = (new User())->where('email', $email)->first();

        if ($user !== null) {
            try {
                Password::sendResetEmail($user->email);
            } catch (MailException|RedisException $e) {
                error_log($e->getMessage());
            }
        }

        // Must not tell whether the address has an account.
        return ResponseHelper::success(
            $response,
            '如果你的账户存在于我们的数据库中，那么重置密码的链接将会发送到你账户所对应的邮箱，如果长时间没有收到，请联系网站管理员'
        );
    }

    /**
     * @throws Exception
     */
    public function token(ServerRequest $request, Response $response, array $args)
    {
        $token = $this->antiXss->xss_clean($args['token']);
        $redis = (new Cache())->initRedis();

        try {
            $email = $redis->get('password_reset:' . $token);
        } catch (RedisException) {
            return $response->withStatus(302)->withHeader('Location', '/password/reset');
        }

        if (! $email) {
            return $this->resetPage($response, self::LINK_EXPIRED);
        }

        return $response->write(
            $this->view()->fetch('password/token.tpl')
        );
    }

    public function handleToken(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $token = $this->antiXss->xss_clean(self::input($request, 'token'));
        $password = self::input($request, 'password');
        $confirm_password = self::input($request, 'confirm_password');

        if ($password !== $confirm_password) {
            return ResponseHelper::error($response, '两次输入不符合');
        }

        if (strlen($password) < 8) {
            return ResponseHelper::error($response, '密码过短');
        }

        $redis = (new Cache())->initRedis();

        try {
            [$email] = $redis->multi()->get('password_reset:' . $token)->del('password_reset:' . $token)->exec();
        } catch (RedisException) {
            return ResponseHelper::error($response, self::LINK_EXPIRED);
        }

        if (! $email) {
            return ResponseHelper::error($response, self::LINK_EXPIRED);
        }

        $user = (new User())->where('email', $email)->first();

        if ($user === null) {
            return ResponseHelper::error($response, self::LINK_EXPIRED);
        }

        Password::reset($user, $password);

        return ResponseHelper::success($response->withHeader('HX-Redirect', '/auth/login'), '重置成功');
    }

    /**
     * @throws Exception
     */
    private function resetPage(Response $response, string $notice): ResponseInterface
    {
        $captcha = [];

        if (Config::obtain('enable_reset_password_captcha')) {
            $captcha = Captcha::generate();
        }

        return $response->write(
            $this->view()
                ->assign('captcha', $captcha)
                ->assign('notice', $notice)
                ->fetch('password/reset.tpl')
        );
    }
}
