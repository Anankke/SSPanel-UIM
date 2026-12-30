<?php

declare(strict_types=1);

namespace App\Controllers\WebAPI;

use App\Controllers\BaseController;
use App\Models\Config;
use App\Services\Node\NodeSpec;
use App\Utils\ResponseHelper;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use const VERSION;

final class NodeController extends BaseController
{
    /**
     * GET /mod_mu/nodes/{id}/info
     */
    public function getInfo(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $node = $request->getAttribute('nodeAuth')->node;

        if ($node === null) {
            return ResponseHelper::error($response, 'Node not found.');
        }

        $data = [
            'node_speedlimit' => $node->node_speedlimit,
            'sort' => $node->sort,
            'server' => $node->server,
            'custom_config' => NodeSpec::of($node)->modMuConfig(),
            'type' => Config::obtain('appName'),
            'version' => $this->convertVersionFormat(VERSION),
        ];

        return ResponseHelper::successWithDataEtag($request, $response, $data);
    }

    // XrayR compares versions and expects four digits of the year.
    private function convertVersionFormat(string $version): string
    {
        if (preg_match('/^(\d{2})\.(\d+)\.(\d+)$/', $version, $matches)) {
            $year = (int) $matches[1];
            $month = $matches[2];
            $patch = $matches[3];

            $fullYear = 2000 + $year;

            return "{$fullYear}.{$month}.{$patch}";
        }

        return $version;
    }
}
