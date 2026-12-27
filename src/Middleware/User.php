<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\Auth as AuthService;
use App\Utils\Cookie;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;
use function in_array;
use function time;

final class User implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $user = AuthService::getUser();
        $path = $request->getUri()->getPath();

        if (! $user->isLogin) {
            if ($request->getMethod() === 'GET' && $path !== '/user/logout') {
                Cookie::set(['redir' => $request->getRequestTarget()], time() + 3600);
            }

            return AppFactory::determineResponseFactory()->createResponse(302)->withHeader('Location', '/auth/login');
        }

        $bannedUserEnabledPages = ['/user/banned', '/user/logout'];

        if ($user->isBanned() && ! in_array($path, $bannedUserEnabledPages)) {
            return AppFactory::determineResponseFactory()->createResponse(302)->withHeader('Location', '/user/banned');
        }

        // What a page asks for by itself does not mean that somebody is there.
        if (! $request->hasHeader('X-Unattended')) {
            AuthService::renew($user);
        }

        $request = $request->withAttribute('user', $user);

        return $handler->handle($request);
    }
}
