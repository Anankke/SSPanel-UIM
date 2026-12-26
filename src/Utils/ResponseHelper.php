<?php

declare(strict_types=1);

namespace App\Utils;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use function hash;
use function json_encode;
use function preg_replace;

final class ResponseHelper
{
    public static function success(Response $response, string $msg = ''): ResponseInterface
    {
        return $response->withJson([
            'ret' => 1,
            'msg' => $msg,
        ]);
    }

    public static function successWithData(Response $response, string $msg = '', array $data = []): ResponseInterface
    {
        return $response->withJson([
            'ret' => 1,
            'msg' => $msg,
            'data' => $data,
        ]);
    }

    /**
     * Build a JSON response with ETag header.
     *
     * **Note**: `RequestInterface` or `ResponseInterface` shouldn't be modified before/after calling this function.
     *
     * @param mixed $data
     */
    public static function successWithDataEtag(
        RequestInterface $request,
        ResponseInterface $response,
        array $data
    ): ResponseInterface {
        $etag = 'W/"' . hash('xxh64', (string) json_encode($data)) . '"';

        if ($etag === $request->getHeaderLine('If-None-Match')) {
            return $response->withStatus(304);
        }

        return $response->withHeader('ETag', $etag)->withJson([
            'ret' => 1,
            'data' => $data,
        ]);
    }

    /**
     * 整个响应体就是 $data。反向代理压缩时会把 ETag 改成弱的，所以比较时不看 W/
     */
    public static function jsonWithEtag(RequestInterface $request, Response $response, array $data): ResponseInterface
    {
        $etag = '"' . hash('xxh64', (string) json_encode($data)) . '"';

        if ($etag === preg_replace('/^W\//', '', $request->getHeaderLine('If-None-Match'))) {
            return $response->withStatus(304);
        }

        return $response->withHeader('ETag', $etag)->withJson($data);
    }

    public static function error(Response $response, string $msg = '', int $status = 200): ResponseInterface
    {
        if ($status < 400 && $status !== 200) {
            $status = 200;
        }

        return $response->withStatus($status)->withJson([
            'ret' => 0,
            'msg' => $msg,
        ]);
    }

    public static function errorWithData(Response $response, string $msg = '', array $data = [], int $status = 200): ResponseInterface
    {
        if ($status < 400 && $status !== 200) {
            $status = 200;
        }

        return $response->withStatus($status)->withJson([
            'ret' => 0,
            'msg' => $msg,
            'data' => $data,
        ]);
    }
}
