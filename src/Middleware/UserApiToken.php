<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Models\User;
use App\Services\Auth;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use function hash_equals;
use function preg_replace;

final class UserApiToken implements MiddlewareInterface
{
    // Themes compare this text to go to their login page.
    private const LOGIN_REQUIRED = '未登录或登陆已过期';

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $token = (string) preg_replace('/^Bearer +/i', '', $request->getHeaderLine('Authorization'));
        $user = $token === '' ? null : User::query()->where('api_token', $token)->first();

        if ($user === null || ! hash_equals($user->api_token, $token) || $user->isBanned()) {
            return UserApi::refuse(self::LOGIN_REQUIRED, 403);
        }

        Auth::setUser($user);

        return $handler->handle($request->withAttribute('user', $user));
    }
}
