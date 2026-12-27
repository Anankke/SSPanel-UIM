<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\Auth as AuthService;
use App\Utils\ResponseHelper;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;

final class Admin implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $user = AuthService::getUser();

        if (! $user->isLogin) {
            return AppFactory::determineResponseFactory()->createResponse(302)->withHeader('Location', '/auth/login');
        }

        if (! $user->is_admin) {
            return AppFactory::determineResponseFactory()->createResponse(302)->withHeader('Location', '/user');
        }

        AuthService::renew($user);

        try {
            return $handler->handle($request);
        } catch (ModelNotFoundException) {
            return ResponseHelper::error(
                AppFactory::determineResponseFactory()->createResponse(),
                '记录不存在，可能已经被删除，请刷新页面'
            );
        }
    }
}
