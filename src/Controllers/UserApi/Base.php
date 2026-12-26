<?php

declare(strict_types=1);

namespace App\Controllers\UserApi;

use App\Models\User;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function is_scalar;
use function round;

abstract class Base
{
    public static function cents(mixed $amount): int
    {
        return (int) round((float) (is_scalar($amount) ? $amount : 0) * 100);
    }

    /**
     * @param array<string, mixed> $more goes beside data, not into it
     */
    protected static function answer(Response $response, mixed $data = true, array $more = []): ResponseInterface
    {
        return $response->withJson(['status' => 'success', 'message' => '操作成功', 'data' => $data] + $more);
    }

    /**
     * Clients send forms or JSON, and numbers as numbers or as text.
     */
    protected static function input(ServerRequest $request, string $name): string
    {
        $value = $request->getParam($name);

        return is_scalar($value) ? (string) $value : '';
    }

    protected static function user(ServerRequest $request): User
    {
        $user = $request->getAttribute('user');

        return $user instanceof User ? $user : throw new LogicException('The route has no UserApiToken.');
    }
}
