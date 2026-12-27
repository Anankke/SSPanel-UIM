<?php

declare(strict_types=1);

namespace App\Controllers\WebAPI;

use App\Controllers\BaseController;
use App\Services\Node\AliveIp;
use App\Services\Node\AuditHit;
use App\Services\Node\NodeCredential;
use App\Services\Node\NodeService;
use App\Services\Node\NodeSpec;
use App\Services\Node\TrafficDelta;
use App\Utils\ResponseHelper;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_flip;
use function array_intersect_key;
use function filter_var;
use function is_array;
use function is_numeric;
use function is_string;
use function json_decode;
use function preg_match;
use const FILTER_VALIDATE_INT;

final class UserController extends BaseController
{
    /**
     * GET /mod_mu/users
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $auth = $request->getAttribute('nodeAuth');
        $node = $auth->node;

        if ($auth->purpose === NodeCredential::PURPOSE_TEST_HEARTBEAT) {
            NodeService::beat($node);

            return ResponseHelper::successWithDataEtag($request, $response, []);
        }

        if ($node === null) {
            return ResponseHelper::error($response, 'Node not found.');
        }

        $fields = match ($node->sort) {
            0, 3 => ['id', 'node_speedlimit', 'method', 'port', 'passwd'],
            1 => ['id', 'node_speedlimit', 'passwd'],
            2 => ['id', 'node_speedlimit', 'passwd', 'uuid'],
            default => ['id', 'node_speedlimit', 'uuid'],
        };
        $fields = array_flip($fields);
        $spec = NodeSpec::of($node);
        $users = [];

        foreach (NodeService::servedUsers($node) as $user) {
            if ($node->sort === 1) {
                $user_key = $spec->ssUserKey($user);

                if ($user_key === null) {
                    continue;
                }

                $user->passwd = $user_key;
            } elseif ($node->sort === 2) {
                $user->passwd = $spec->tuicPassword($user);
            }

            $users[] = array_intersect_key((array) $user, $fields);
        }

        return ResponseHelper::successWithDataEtag($request, $response, $users);
    }

    /**
     * POST /mod_mu/users/traffic
     */
    public function addTraffic(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $data = json_decode($request->getBody()->__toString());

        if (! $data || ! is_array($data->data)) {
            return ResponseHelper::error($response, 'Invalid data.');
        }

        $report_id = $request->getQueryParam('report_id') ?? $data->report_id ?? null;

        if ($report_id !== null && (! is_string($report_id) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $report_id) !== 1)) {
            return ResponseHelper::error($response, 'Invalid report_id.');
        }

        $data = $data->data;

        foreach ($data as $log) {
            $u = $log?->u ?? 0;
            $d = $log?->d ?? 0;

            if (! is_numeric($u) || ! is_numeric($d) || $u < 0 || $d < 0) {
                return ResponseHelper::error($response, 'Invalid data.');
            }
        }

        $node = $request->getAttribute('nodeAuth')->node;

        if ($node === null) {
            return ResponseHelper::error($response, 'Node not found.');
        }

        $deltas = [];

        foreach ($data as $log) {
            $user_id = filter_var($log?->user_id ?: 0, FILTER_VALIDATE_INT);

            if ($user_id === false) {
                throw new RuntimeException('Invalid user_id.');
            }

            $deltas[] = new TrafficDelta($user_id, ($log?->u ?? 0) + 0, ($log?->d ?? 0) + 0);
        }

        NodeService::recordTraffic($node, $deltas, $report_id, $request->getQueryParam('draining') === '1');

        return ResponseHelper::success($response, 'ok');
    }

    /**
     * POST /mod_mu/users/aliveip
     */
    public function addAliveIp(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $data = json_decode($request->getBody()->__toString());

        if (! $data || ! is_array($data->data)) {
            return ResponseHelper::error($response, 'Invalid data.');
        }

        $data = $data->data;
        $node = $request->getAttribute('nodeAuth')->node;

        if ($node === null) {
            return ResponseHelper::error($response, 'Node not found.');
        }

        $ips = [];

        foreach ($data as $log) {
            $ips[] = new AliveIp((int) $log?->user_id, (string) $log?->ip);
        }

        NodeService::recordAliveIps($node, $ips);

        return ResponseHelper::success($response, 'ok');
    }

    /**
     * POST /mod_mu/users/detectlog
     */
    public function addDetectLog(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $data = json_decode($request->getBody()->__toString());

        if (! $data || ! is_array($data->data)) {
            return ResponseHelper::error($response, 'Invalid data.');
        }

        $data = $data->data;
        $node = $request->getAttribute('nodeAuth')->node;

        if ($node === null) {
            return ResponseHelper::error($response, 'Node not found.');
        }

        $hits = [];

        foreach ($data as $log) {
            $hits[] = new AuditHit((int) $log?->user_id, (int) $log?->list_id);
        }

        NodeService::recordAuditHits($node, $hits);

        return ResponseHelper::success($response, 'ok');
    }
}
