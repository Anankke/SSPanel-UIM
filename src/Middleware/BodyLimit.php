<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Utils\ResponseHelper;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;
use function is_array;
use function serialize;
use function strlen;

final class BodyLimit implements MiddlewareInterface
{
    private const MAX_BYTES = 131072;

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $body = $request->getParsedBody();
        $head = $request->getRequestTarget() . $request->getHeaderLine('Cookie');

        if (strlen($head) > self::MAX_BYTES ||
            ($body !== null && (! is_array($body) || strlen(serialize($body)) > self::MAX_BYTES))
        ) {
            return ResponseHelper::error(AppFactory::determineResponseFactory()->createResponse(), '提交的内容太长', 413);
        }

        return $handler->handle($request);
    }
}
