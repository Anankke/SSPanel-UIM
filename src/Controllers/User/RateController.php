<?php

declare(strict_types=1);

namespace App\Controllers\User;

use App\Controllers\BaseController;
use App\Models\Node;
use App\Services\DynamicRate;
use App\Services\Subscribe;
use App\Utils\ResponseHelper;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_map;
use function count;
use function implode;
use function json_encode;

final class RateController extends BaseController
{
    /**
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $nodes = Subscribe::getUserNodes($this->user);
        $node_list = [];

        foreach ($nodes as $node) {
            $node_list[] = [
                'id' => $node->id,
                'name' => $node->name,
            ];
        }

        if (count($node_list) === 0) {
            $node_list[] = [
                'id' => 0,
                'name' => '暂无节点',
            ];
        }

        return $response->write(
            $this->view()
                ->assign('node_list', $node_list)
                ->fetch('user/rate.tpl')
        );
    }

    public function ajax(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $nodes = Subscribe::getUserNodes($this->user);
        $node = $nodes->find($request->getParam('node_id'));

        if ($node === null) {
            return ResponseHelper::error($response, '节点不存在');
        }

        $event = json_encode([
            'drawChart' => [
                'msg' => $node->name,
                'data' => DynamicRate::ofDay($node),
                'note' => self::ranges($node),
            ],
        ]);

        return $response->withHeader('HX-Trigger', $event)->withJson([
            'ret' => 1,
        ]);
    }

    /**
     * 图上只有每个整点的，时段不在整点变的要写出来
     */
    private static function ranges(Node $node): string
    {
        $ranges = $node->is_dynamic_rate && $node->dynamic_rate_type === DynamicRate::RANGES ? DynamicRate::ranges($node)->ranges : [];

        if ($ranges === []) {
            return '';
        }

        $parts = array_map(static fn (array $range): string => "{$range['start']} 到 {$range['end']} {$range['rate']} 倍", $ranges);

        return implode('，', [...$parts, '其余时间 ' . $node->traffic_rate . ' 倍']);
    }
}
