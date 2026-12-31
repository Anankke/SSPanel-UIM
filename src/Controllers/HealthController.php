<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\Health;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;

final class HealthController
{
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $failures = Health::failures();

        return $response
            ->withHeader('Cache-Control', 'no-store')
            ->withJson(
                $failures === [] ? ['status' => 'ok'] : ['status' => 'error', 'failed' => $failures],
                $failures === [] ? 200 : 503
            );
    }
}
