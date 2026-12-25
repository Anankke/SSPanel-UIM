<?php

declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;
use function in_array;

/**
 * Browsers that do not say where a request comes from are let through.
 */
final class SameOrigin implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true) &&
            ! in_array($request->getHeaderLine('Sec-Fetch-Site'), ['', 'same-origin', 'none'], true)
        ) {
            return AppFactory::determineResponseFactory()->createResponse(403);
        }

        return $handler->handle($request);
    }
}
