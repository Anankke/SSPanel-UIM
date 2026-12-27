<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\Config;
use App\Models\Node;
use App\Models\User;
use App\Services\DynamicRate;
use App\Services\I18n;
use App\Services\Node\NodeConfig;
use App\Services\Node\NodeSpec;
use App\Services\Node\RateRanges;
use App\Services\Notification;
use App\Services\Subscribe\AnyTls;
use App\Utils\Tools;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Smarty\Exception as SmartyException;
use Telegram\Bot\Exceptions\TelegramSDKException;
use function in_array;
use function json_decode;
use function json_encode;
use function round;
use function str_replace;
use function trim;

final class NodeController extends BaseController
{
    private const array NUMBERS = [
        'traffic_rate' => ['流量倍率', 0, 999.99],
        'display_order' => ['次序', -2147483648, 2147483647],
        'node_class' => ['等级', -32768, 32767],
        'node_group' => ['组别', 0, 65535],
        'node_bandwidth_limit' => ['可用流量', -8589934591, 8589934591.0],
        'bandwidthlimit_resetday' => ['流量重置日', 0, 255],
        'node_speedlimit' => ['速率限制', 0, 4294967295],
    ];

    private const array DYNAMIC_RATE_NUMBERS = [
        'max_rate' => ['最大倍率', 0, 999.0],
        'max_rate_time' => ['最大倍率时间', 0, 24],
        'min_rate' => ['最小倍率', 0, 999.0],
        'min_rate_time' => ['最小倍率时间', 0, 24],
    ];

    private static array $details = [
        'field' => [
            'op' => '操作',
            'id' => '节点ID',
            'name' => '名称',
            'server' => '地址',
            'type' => '状态',
            'sort' => '类型',
            'traffic_rate' => '倍率',
            'is_dynamic_rate' => '动态倍率',
            'dynamic_rate_type' => '动态倍率计算方式',
            'node_class' => '等级',
            'node_group' => '组别',
            'node_bandwidth_limit' => '流量限制/GB',
            'node_bandwidth' => '已用流量/GB',
            'bandwidthlimit_resetday' => '重置日',
        ],
    ];

    private static array $update_field = [
        'name',
        'type',
        'server',
        'traffic_rate',
        'is_dynamic_rate',
        'dynamic_rate_type',
        'max_rate',
        'max_rate_time',
        'min_rate',
        'min_rate_time',
        'rate_ranges',
        'node_group',
        'node_speedlimit',
        'sort',
        'node_class',
        'node_bandwidth_limit',
        'bandwidthlimit_resetday',
        'ipv4',
        'ipv6',
        'parent_id',
        'display_order',
    ];

    private static string $name_taken_msg = '已有同名的显示节点，Clash 会拒收整份订阅';

    /**
     * 后台节点页面
     *
     * @throws SmartyException
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('details', self::$details)
                ->fetch('admin/node/index.tpl')
        );
    }

    /**
     * 后台创建节点页面
     *
     * @throws SmartyException
     */
    public function create(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('update_field', self::$update_field)
                ->assign('resolve_node_ip', Config::obtain('resolve_node_ip'))
                ->assign('landings', self::landings()->get())
                ->fetch('admin/node/create.tpl')
        );
    }

    /**
     * 后台添加节点
     */
    public function add(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        if (self::typeOf($request) === Node::SHOWN && self::isNameTaken($request->getParam('name'))) {
            return $response->withJson(['ret' => 0, 'msg' => self::$name_taken_msg]);
        }

        $node = new Node();

        $node->name = $request->getParam('name');
        $node->node_group = $request->getParam('node_group');
        $node->server = trim($request->getParam('server'));
        $node->traffic_rate = $request->getParam('traffic_rate') ?? 1;

        $custom_config = NodeConfig::complete((int) $request->getParam('sort'), $request->getParam('custom_config') ?? '{}');
        $error = self::numberProblem($request)
            ?? $this->validateCustomConfig((int) $request->getParam('sort'), $custom_config)
            ?? $this->setAddresses($node, $request)
            ?? $this->setParent($node, $request)
            ?? self::setDynamicRate($node, $request);
        if ($error) {
            return $response->withJson(['ret' => 0, 'msg' => $error]);
        }

        if ($custom_config !== '') {
            $node->custom_config = $custom_config;
        } else {
            $node->custom_config = '{}';
        }

        $node->node_speedlimit = $request->getParam('node_speedlimit');
        $node->type = self::typeOf($request);
        $node->sort = $request->getParam('sort');
        $node->node_class = $request->getParam('node_class');
        $node->node_bandwidth_limit = Tools::gbToB($request->getParam('node_bandwidth_limit'));
        $node->bandwidthlimit_resetday = $request->getParam('bandwidthlimit_resetday');
        $node->display_order = (int) $request->getParam('display_order');
        $node->password = Tools::genRandomChar(32);

        if (! $node->save()) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '添加失败',
            ]);
        }

        if (Config::obtain('im_bot_group_notify_add_node')) {
            try {
                Notification::notifyUserGroup(
                    str_replace(
                        '%node_name%',
                        $request->getParam('name'),
                        I18n::trans('bot.node_added', Config::obtain('locale'))
                    )
                );
            } catch (TelegramSDKException | GuzzleException) {
                return $response->withJson([
                    'ret' => 1,
                    'msg' => '添加成功，但 IM Bot 通知失败',
                    'node_id' => $node->id,
                ]);
            }
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '添加成功',
            'node_id' => $node->id,
        ]);
    }

    /**
     * 后台编辑指定节点页面
     *
     * @throws SmartyException
     */
    public function edit(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $node = (new Node())->find($args['id']);

        if ($node === null) {
            return $response->withRedirect('/admin/node');
        }

        $node->custom_config = json_decode($node->custom_config, true);

        $dynamic_rate_config = json_decode($node->dynamic_rate_config);
        $node->max_rate = $dynamic_rate_config?->max_rate ?? 1;
        $node->max_rate_time = $dynamic_rate_config?->max_rate_time ?? 22;
        $node->min_rate = $dynamic_rate_config?->min_rate ?? 1;
        $node->min_rate_time = $dynamic_rate_config?->min_rate_time ?? 3;
        $node->rate_ranges = DynamicRate::ranges($node)->text();

        $node->node_bandwidth = Tools::autoBytes($node->node_bandwidth);
        $node->node_bandwidth_limit = Tools::bToGB($node->node_bandwidth_limit);

        return $response->write(
            $this->view()
                ->assign('node', $node)
                ->assign('update_field', self::$update_field)
                ->assign('resolve_node_ip', Config::obtain('resolve_node_ip'))
                ->assign('landings', self::landings($node->id)->get())
                ->fetch('admin/node/edit.tpl')
        );
    }

    /**
     * 后台更新指定节点内容
     */
    public function update(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $node = (new Node())->findOrFail($args['id']);

        if (self::typeOf($request) === Node::SHOWN && self::isNameTaken($request->getParam('name'), $node->id)) {
            return $response->withJson(['ret' => 0, 'msg' => self::$name_taken_msg]);
        }

        $node->name = $request->getParam('name');
        $node->node_group = $request->getParam('node_group') ?? 0;
        $node->server = trim($request->getParam('server'));
        $node->traffic_rate = $request->getParam('traffic_rate') ?? 1;

        $custom_config = NodeConfig::complete((int) $request->getParam('sort'), $request->getParam('custom_config') ?? '{}');
        $error = self::numberProblem($request)
            ?? $this->validateCustomConfig((int) $request->getParam('sort'), $custom_config)
            ?? $this->setAddresses($node, $request)
            ?? $this->setParent($node, $request)
            ?? self::setDynamicRate($node, $request);
        if ($error) {
            return $response->withJson(['ret' => 0, 'msg' => $error]);
        }

        if ($custom_config !== '') {
            $node->custom_config = $custom_config;
        } else {
            $node->custom_config = '{}';
        }

        $node->node_speedlimit = $request->getParam('node_speedlimit');
        $node->type = self::typeOf($request);
        $node->sort = $request->getParam('sort');
        $node->node_class = $request->getParam('node_class');
        $node->node_bandwidth_limit = Tools::gbToB($request->getParam('node_bandwidth_limit'));
        $node->bandwidthlimit_resetday = $request->getParam('bandwidthlimit_resetday');
        $node->display_order = (int) $request->getParam('display_order');

        if (! $node->save()) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '修改失败',
            ]);
        }

        if (Config::obtain('im_bot_group_notify_update_node')) {
            try {
                Notification::notifyUserGroup(
                    str_replace(
                        '%node_name%',
                        $request->getParam('name'),
                        I18n::trans('bot.node_updated', Config::obtain('locale'))
                    )
                );
            } catch (TelegramSDKException | GuzzleException) {
                return $response->withJson([
                    'ret' => 1,
                    'msg' => '修改成功，但 IM Bot 通知失败',
                ]);
            }
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '修改成功',
        ]);
    }

    public function resetPassword(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $node = (new Node())->findOrFail($args['id']);
        $node->password = Tools::genRandomChar(32);
        $node->save();

        return $response->withJson([
            'ret' => 1,
            'msg' => '重置节点通讯密钥成功',
            'password' => $node->password,
        ]);
    }

    public function resetBandwidth(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $node = (new Node())->findOrFail($args['id']);
        $node->node_bandwidth = 0;
        $node->save();

        return $response->withJson([
            'ret' => 1,
            'msg' => '重置节点流量成功',
        ]);
    }

    /**
     * 后台删除指定节点
     */
    public function delete(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $node = (new Node())->findOrFail($args['id']);

        if (! $node->delete()) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '删除失败',
            ]);
        }

        if (Config::obtain('im_bot_group_notify_delete_node')) {
            try {
                Notification::notifyUserGroup(
                    str_replace(
                        '%node_name%',
                        $node->name,
                        I18n::trans('bot.node_deleted', Config::obtain('locale'))
                    )
                );
            } catch (TelegramSDKException | GuzzleException) {
                return $response->withJson([
                    'ret' => 1,
                    'msg' => '删除成功，但 IM Bot 通知失败',
                ]);
            }
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '删除成功',
        ]);
    }

    public function copy($request, $response, $args)
    {
        $old_node = (new Node())->findOrFail($args['id']);
        $new_node = $old_node->replicate([
            'node_bandwidth',
            'node_heartbeat',
            'online',
            'online_user',
            'gfw_block',
            'legacy_mu_last_used_at',
        ]);

        do {
            $new_node->name .= ' (副本)';
        } while (self::isNameTaken($new_node->name));

        $new_node->node_bandwidth = 0;
        $new_node->password = Tools::genRandomChar(32);

        if (! $new_node->save()) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '复制失败',
            ]);
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '复制成功',
        ]);
    }

    /**
     * 后台节点页面 AJAX
     */
    public function ajax(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $nodes = (new Node())->orderBy('id', 'desc')->get();

        foreach ($nodes as $node) {
            $node->op = '<button class="btn btn-red" id="delete-node-' . $node->id . '" 
            onclick="deleteNode(' . $node->id . ')">删除</button>
            <button class="btn btn-orange" id="copy-node-' . $node->id . '" 
            onclick="copyNode(' . $node->id . ')">复制</button>
            <a class="btn btn-primary" href="/admin/node/' . $node->id . '/edit">编辑</a>';
            $node->type = $node->type();
            $node->sort = $node->sort();
            $node->is_dynamic_rate = $node->isDynamicRate();
            $node->dynamic_rate_type = $node->dynamicRateType();
            $node->node_bandwidth = round(Tools::bToGB($node->node_bandwidth), 2);
            $node->node_bandwidth_limit = Tools::bToGB($node->node_bandwidth_limit);
        }

        return $response->withJson([
            'nodes' => $nodes,
        ]);
    }

    private function setAddresses(Node $node, ServerRequest $request): ?string
    {
        if (Config::obtain('resolve_node_ip')) {
            return null;
        }

        $ipv4 = trim($request->getParam('ipv4') ?? '') ?: '127.0.0.1';
        $ipv6 = trim($request->getParam('ipv6') ?? '') ?: '::1';

        if (! Tools::isIPv4($ipv4) || ! Tools::isIPv6($ipv6)) {
            return '节点的 IP 地址格式不正确';
        }

        $node->ipv4 = $ipv4;
        $node->ipv6 = $ipv6;

        return null;
    }

    private function setParent(Node $node, ServerRequest $request): ?string
    {
        $parent_id = $request->getParam('parent_id');

        if ($parent_id === null) {
            return null;
        }

        if ((int) $parent_id !== 0) {
            if (! self::landings((int) $node->id)->where('id', (int) $parent_id)->exists()) {
                return '落地节点不存在，或者它自己也是中转入口';
            }

            if ($node->exists && (new Node())->where('parent_id', $node->id)->exists()) {
                return '有中转入口指向这个节点，它自己不能再当入口';
            }
        }

        $node->parent_id = (int) $parent_id;

        return null;
    }

    private static function setDynamicRate(Node $node, ServerRequest $request): ?string
    {
        $text = $request->getParam('rate_ranges');

        try {
            $ranges = $text === null ? DynamicRate::ranges($node) : RateRanges::parse($text);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }

        $node->is_dynamic_rate = $request->getParam('is_dynamic_rate') === 'true' ? 1 : 0;
        $node->dynamic_rate_type = (int) $request->getParam('dynamic_rate_type');

        if ($node->is_dynamic_rate === 1 && $node->dynamic_rate_type === DynamicRate::RANGES && $ranges->ranges === []) {
            return '动态倍率选了按时段，至少要写一个时段';
        }

        $node->dynamic_rate_config = json_encode([
            'max_rate' => $request->getParam('max_rate') ?? 1,
            'max_rate_time' => $request->getParam('max_rate_time') ?? 22,
            'min_rate' => $request->getParam('min_rate') ?? 1,
            'min_rate_time' => $request->getParam('min_rate_time') ?? 3,
            'ranges' => $ranges->ranges,
        ]);

        return null;
    }

    /**
     * 26.4 的页面只有一个开关，发的是 true 或 false
     */
    private static function typeOf(ServerRequest $request): int
    {
        return match ($request->getParam('type')) {
            (string) Node::SHOWN, 'true' => Node::SHOWN,
            (string) Node::OFF => Node::OFF,
            default => Node::HIDDEN,
        };
    }

    private static function numberProblem(ServerRequest $request): ?string
    {
        $is_dynamic = $request->getParam('is_dynamic_rate') === 'true'
            && (int) $request->getParam('dynamic_rate_type') !== DynamicRate::RANGES;
        $problem = Tools::numberProblem([
            'display_order' => $request->getParam('display_order') ?: 0,
            'node_bandwidth_limit' => $request->getParam('node_bandwidth_limit') ?: 0,
        ] + $request->getParams(), self::NUMBERS + ($is_dynamic ? self::DYNAMIC_RATE_NUMBERS : []));

        if ($problem !== null || ! $is_dynamic) {
            return $problem;
        }

        return (int) $request->getParam('max_rate_time') < (int) $request->getParam('min_rate_time')
            ? '最大倍率时间不能早于最小倍率时间'
            : null;
    }

    private static function landings(int $except = 0): Builder
    {
        return Node::query()->where('parent_id', 0)->where('id', '!=', $except)->orderBy('id');
    }

    /**
     * 在 PHP 里比：数据库的排序规则不分大小写，还把不同的 emoji 当成同一个，Clash 只拒收一字不差的重名
     */
    private static function isNameTaken(string $name, int $except = 0): bool
    {
        $names = (new Node())->where('type', Node::SHOWN)->where('id', '!=', $except)->pluck('name')->all();

        return in_array($name, $names, true);
    }

    private function validateCustomConfig(int $sort, mixed $raw): ?string
    {
        if ($sort === 11) {
            $vless = is_string($raw) ? json_decode($raw, true) : null;
            if (! \App\Services\Subscribe\Vless::enabled($vless)) {
                return null;
            }

            try {
                \App\Services\Subscribe\Vless::client($vless, '');
            } catch (\InvalidArgumentException | \RuntimeException $error) {
                return 'VLESS custom_config 无效：' . $error->getMessage();
            }
            if (filter_var(
                $vless['offset_port_node'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 65535]]
            ) === false) {
                return 'VLESS 的 offset_port_node 必须是 1-65535 的端口';
            }

            return null;
        }

        if ($sort === 1) {
            return $this->validateShadowsocks($raw);
        }

        if ($sort === 16) {
            return $this->validateAnyTls($raw);
        }

        if ($sort === 17) {
            return $this->validateMieru($raw);
        }

        if ($sort !== 15) {
            return null;
        }

        $config = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($config) || ! is_object(json_decode($raw))) {
            return 'custom_config 必须是有效的 JSON 对象';
        }
        $port = filter_var($config['offset_port_node'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        if ($port === false) {
            return 'Hysteria2 的 offset_port_node 必须是 1-65535 的端口';
        }
        $objects = json_decode($raw);
        $hysteria = $config['hysteria2'] ?? null;
        if (! is_object($objects->hysteria2 ?? null) || ($hysteria['version'] ?? 2) !== 2) {
            return 'Hysteria2 custom_config 必须包含 hysteria2.version=2';
        }
        if (isset($hysteria['version']) && ! is_int($hysteria['version'])) {
            return 'Hysteria2 version 必须是整数 2';
        }
        $idle = $hysteria['udpIdleTimeout'] ?? 0;
        if (! is_int($idle) || ($idle !== 0 && ($idle < 2 || $idle > 600))) {
            return 'udpIdleTimeout 必须为 0 或 2-600 的整数';
        }
        if (isset($config['offset_port_user']) && filter_var($config['offset_port_user'], FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]) === false) {
            return 'offset_port_user 必须是 1-65535 的端口';
        }
        if (isset($hysteria['finalmask']) && ! is_object($objects->hysteria2->finalmask)) {
            return 'finalmask 必须是对象';
        }
        $masks = $hysteria['finalmask']['udp'] ?? [];
        if (! is_array($masks) || ! array_is_list($masks)) {
            return 'finalmask.udp 必须是数组';
        }
        foreach ($masks as $mask) {
            if (! is_array($mask) || ! is_string($mask['type'] ?? null)) {
                return 'finalmask.udp 的每项必须包含 type';
            }
            if (($mask['type'] ?? '') === 'salamander' &&
                (! is_string($mask['settings']['password'] ?? null) || strlen($mask['settings']['password']) < 4)) {
                return 'Salamander 密码必须至少包含 4 字节';
            }
            if (($mask['type'] ?? '') === 'udphop') {
                $remotePorts = $mask['settings']['remotePorts'] ?? null;
                if (! is_string($remotePorts) || $remotePorts === '') {
                    return 'finalmask.udp 的 udphop 必须包含非空字符串 settings.remotePorts';
                }
                $error = $this->validateHopPorts($remotePorts);
                if ($error !== null) {
                    return $error;
                }
            }
        }
        $hops = [
            'portHopping' => [$config['portHopping'] ?? null, $objects->portHopping ?? null],
            'hysteria2.portHopping' => [$hysteria['portHopping'] ?? null, $objects->hysteria2->portHopping ?? null],
            'hysteria2.finalmask.quicParams.udpHop' => [
                $hysteria['finalmask']['quicParams']['udpHop'] ?? null,
                $objects->hysteria2->finalmask->quicParams->udpHop ?? null,
            ],
        ];
        foreach ($hops as $label => [$hop, $hopObject]) {
            if ($hop === null) {
                continue;
            }
            if (! is_object($hopObject)) {
                return $label . ' 必须是对象';
            }
            if (array_key_exists('enable', $hop)) {
                return $label . ' 不支持 enable，请使用 enabled';
            }
            $enabled = $hop['enabled'] ?? (($hop['ports'] ?? '') === '' ? false : null);
            if (! is_bool($enabled)) {
                return $label . '.enabled 必须是 JSON 布尔值 true 或 false';
            }
            if (isset($hop['autoConfigureFirewall']) && ! is_bool($hop['autoConfigureFirewall'])) {
                return $label . '.autoConfigureFirewall 必须是 JSON 布尔值';
            }
            if ($enabled) {
                if (! is_string($hop['ports'] ?? null)) {
                    return $label . '.ports 必须是字符串';
                }
                $error = $this->validateHopPorts($hop['ports']);
                if ($error !== null) {
                    return $error;
                }
            }
        }

        return null;
    }

    private function validateShadowsocks(mixed $raw): ?string
    {
        $config = is_string($raw) ? json_decode($raw, true) : null;
        $method = $config['method'] ?? '';
        $spec = new NodeSpec($config, 1);

        if (! is_string($method) || $spec->ssUserKey((object) ['uuid' => '', 'passwd' => '']) === null) {
            return '单端口 Shadowsocks 不支持这种 method';
        }

        $length = $spec->ssServerKeyLength();
        $server_key = $config['server_key'] ?? '';

        if ($length === 0 || $server_key === '') {
            return null;
        }

        $decoded = is_string($server_key) ? (string) base64_decode($server_key, true) : '';

        if (base64_encode($decoded) !== $server_key) {
            return 'server_key 不是 Base64。留空的话，保存时会自动生成';
        }

        return strlen($decoded) === $length
            ? null
            : 'server_key 解码后是 ' . strlen($decoded) . ' 字节，' . $spec->ssMethod() . ' 要 ' . $length . ' 字节。留空的话，保存时会自动生成';
    }

    private function validateAnyTls(mixed $raw): ?string
    {
        $config = $this->decodeConfig('AnyTLS', $raw);
        if (is_string($config)) {
            return $config;
        }
        if (! is_string($config['host'] ?? '')) {
            return 'AnyTLS 的 host 必须是字符串';
        }
        $hosts = $config['hosts'] ?? [];
        if (! is_array($hosts) || $hosts !== array_filter($hosts, is_string(...))) {
            return 'AnyTLS 的 hosts 必须是字符串数组';
        }
        $padding = $config['padding_scheme'] ?? [];
        if ($padding !== [] && (! is_array($padding) || ! array_is_list($padding) ||
            $padding !== array_filter($padding, is_string(...)) || preg_grep('/^stop=\d+$/D', $padding) === [])) {
            return 'AnyTLS 的 padding_scheme 必须是字符串数组，其中一项为 stop=数字';
        }

        $node = new Node();
        $node->sort = 16;
        $node->server = '';
        $node->custom_config = $raw;

        try {
            AnyTls::client($node, new User());
        } catch (InvalidArgumentException | RuntimeException $error) {
            return 'AnyTLS custom_config 无效：' . $error->getMessage();
        }

        return null;
    }

    private function validateMieru(mixed $raw): ?string
    {
        $config = $this->decodeConfig('Mieru', $raw);
        if (is_string($config)) {
            return $config;
        }
        if (! in_array($config['transport'] ?? 'TCP', ['TCP', 'UDP'], true)) {
            return 'Mieru 的 transport 必须是 TCP 或 UDP';
        }
        $multiplexing = ['', 'MULTIPLEXING_OFF', 'MULTIPLEXING_LOW', 'MULTIPLEXING_MIDDLE', 'MULTIPLEXING_HIGH'];
        if (! in_array($config['multiplexing'] ?? '', $multiplexing, true)) {
            return 'Mieru 的 multiplexing 必须是 ' . implode('、', array_slice($multiplexing, 1)) . ' 之一，或留空';
        }
        $pattern = $config['traffic_pattern'] ?? '';
        if (! is_string($pattern) || base64_decode($pattern, true) === false) {
            return 'Mieru 的 traffic_pattern 必须是 Base64 字符串，或留空';
        }

        return null;
    }

    /**
     * @return array|string 端口已查过的配置，或者错在哪
     */
    private function decodeConfig(string $protocol, mixed $raw): array|string
    {
        $config = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($config) || ! is_object(json_decode($raw))) {
            return 'custom_config 必须是有效的 JSON 对象';
        }
        $port = ['options' => ['min_range' => 1, 'max_range' => 65535]];
        if (filter_var($config['offset_port_node'] ?? null, FILTER_VALIDATE_INT, $port) === false) {
            return $protocol . ' 的 offset_port_node 必须是 1-65535 的端口';
        }
        if (isset($config['offset_port_user']) && filter_var($config['offset_port_user'], FILTER_VALIDATE_INT, $port) === false) {
            return 'offset_port_user 必须是 1-65535 的端口';
        }

        return $config;
    }

    private function validateHopPorts(string $ports): ?string
    {
        if ($ports === '' || preg_match('/^\d{1,5}(?:-\d{1,5})?(?:,\s*\d{1,5}(?:-\d{1,5})?)*$/D', $ports) !== 1) {
            return 'Hysteria2 端口跳跃 ports 格式无效';
        }
        foreach (preg_split('/,\s*/', $ports) as $range) {
            $bounds = array_map('intval', explode('-', $range));
            $last = $bounds[1] ?? $bounds[0];
            if ($bounds[0] < 1 || $last > 65535 || $last < $bounds[0]) {
                return 'Hysteria2 端口跳跃 ports 必须位于 1-65535 且范围递增';
            }
        }

        return null;
    }
}
