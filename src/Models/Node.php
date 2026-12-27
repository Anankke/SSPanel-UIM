<?php

declare(strict_types=1);

namespace App\Models;

use App\Utils\Tools;
use Illuminate\Database\Query\Builder;
use function array_column;
use function dns_get_record;
use function in_array;
use function time;
use const DNS_A;
use const DNS_AAAA;

/**
 * @property int    $id                      节点ID
 * @property string $name                    节点名称
 * @property int    $type                    显示、不显示还是停用，见 SHOWN 等
 * @property string $server                  节点地址
 * @property string $custom_config           自定义配置
 * @property int    $sort                    节点类型
 * @property float  $traffic_rate            流量倍率
 * @property int    $is_dynamic_rate         是否启用动态流量倍率
 * @property int    $dynamic_rate_type       动态流量倍率计算方式
 * @property string $dynamic_rate_config     动态流量倍率配置
 * @property int    $node_class              节点等级
 * @property int    $node_speedlimit         节点限速
 * @property int    $node_bandwidth          节点流量
 * @property int    $node_bandwidth_limit    节点流量限制
 * @property int    $bandwidthlimit_resetday 流量重置日
 * @property int    $node_heartbeat          节点心跳
 * @property int    $online_user             节点在线用户
 * @property string $ipv4                    IPv4地址
 * @property string $ipv6                    IPv6地址
 * @property int    $node_group              节点群组
 * @property int    $online                  在线状态
 * @property int    $gfw_block               是否被GFW封锁
 * @property string $password                后端连接密码
 * @property int    $legacy_mu_allowed       是否接受全站 muKey
 * @property int|null $legacy_mu_last_used_at muKey 最近使用时间
 * @property int    $parent_id               中转入口的落地节点，0 为不是入口
 * @property int    $display_order           显示次序，小的在前
 *
 * @mixin Builder
 */
final class Node extends Model
{
    /** 用户看不到，已经拿到配置的照样能用 */
    public const HIDDEN = 0;
    public const SHOWN = 1;
    /** 不给任何人用 */
    public const OFF = 2;

    private const NOT_SEEN_BY_NODES = [
        'node_heartbeat',
        'online_user',
        'online',
        'gfw_block',
        'legacy_mu_last_used_at',
        'display_order',
    ];

    protected $connection = 'default';
    protected $table = 'node';
    protected $attributes = [
        'custom_config' => '{}',
        'dynamic_rate_config' => '{}',
    ];

    protected $casts = [
        'traffic_rate' => 'float',
        'node_heartbeat' => 'int',
        'legacy_mu_allowed' => 'int',
        'legacy_mu_last_used_at' => 'int',
        'parent_id' => 'int',
    ];

    /**
     * 节点状态颜色
     */
    public function getColorAttribute(): string
    {
        return match ($this->getNodeOnlineStatus()) {
            0 => 'orange',
            1 => 'green',
            default => 'red',
        };
    }

    public function getConnectionTypeAttribute(): int
    {
        // 0 = IPv4, 1 = IPv6, 2 = DualStack
        return $this->ipv6 === '::1' ? 0 : ($this->ipv4 === '127.0.0.1' ? 1 : 2);
    }

    public function type(): string
    {
        return match ($this->type) {
            self::HIDDEN => '不显示',
            self::SHOWN => '显示',
            self::OFF => '停用',
            default => '未知',
        };
    }

    /**
     * 节点类型
     */
    public function sort(): string
    {
        return match ($this->sort) {
            0 => 'Shadowsocks',
            1 => 'Shadowsocks（单端口）',
            2 => 'TUIC',
            3 => 'WireGuard',
            11 => 'Vmess',
            14 => 'Trojan',
            15 => 'Hysteria 2',
            16 => 'AnyTLS',
            17 => 'Mieru',
            default => '未知',
        };
    }

    public function isDynamicRate(): string
    {
        return $this->is_dynamic_rate ? '是' : '否';
    }

    public function dynamicRateType(): string
    {
        return match ($this->dynamic_rate_type) {
            0 => 'Logistic',
            1 => 'Linear',
            2 => '按时段',
            default => '未知',
        };
    }

    /**
     * 获取节点在线状态
     *
     * @return int 0 = new node, -1 = offline, 1 = online
     */
    public function getNodeOnlineStatus(): int
    {
        return $this->node_heartbeat === 0 ? 0 : ($this->node_heartbeat + 600 > time() ? 1 : -1);
    }

    /**
     * 更新节点 IP
     */
    public function updateNodeIp(): void
    {
        if (Tools::isIPv4($this->server)) {
            $this->ipv4 = $this->server;
            $this->ipv6 = '::1';
        } elseif (Tools::isIPv6($this->server)) {
            $this->ipv4 = '127.0.0.1';
            $this->ipv6 = $this->server;
        } else {
            $records = dns_get_record($this->server, DNS_A + DNS_AAAA);
            $this->takeAddresses($records === false ? [] : $records);
        }
    }

    /**
     * 解析不出地址时保留原来的
     *
     * @param array<int, array<string, mixed>> $records
     */
    public function takeAddresses(array $records): void
    {
        $ipv4 = array_column($records, 'ip');
        $ipv6 = array_column($records, 'ipv6');

        if ($ipv4 !== [] || $ipv6 !== []) {
            $this->ipv4 = $ipv4[0] ?? '127.0.0.1';
            $this->ipv6 = $ipv6[0] ?? '::1';
        }
    }

    protected static function isSeenByNodes(string $column): bool
    {
        return ! in_array($column, self::NOT_SEEN_BY_NODES, true);
    }
}
