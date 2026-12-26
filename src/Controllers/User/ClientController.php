<?php

declare(strict_types=1);

namespace App\Controllers\User;

use App\Controllers\BaseController;
use App\Models\Config;
use App\Services\Cloudflare;
use App\Services\Config\ClientConfig;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;

final class ClientController extends BaseController
{
    public function getClients(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $clientName = $this->antiXss->xss_clean($args['name']);

        if (! Config::obtain('enable_r2_client_download') || $clientName === '' || $clientName === null) {
            return $response->withStatus(404);
        }

        if (! ClientConfig::isDownloadable($clientName)) {
            return $response->withStatus(404);
        }

        $presignedUrl = Cloudflare::genR2PresignedUrl($clientName);

        return $response->withHeader('Location', $presignedUrl)->withStatus(302);
    }
}
