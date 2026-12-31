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
 * @property int $id
 * @property string $name
 * @property int $type
 * @property string $server
 * @property string $custom_config
 * @property int $sort
 * @property float $traffic_rate
 * @property int $is_dynamic_rate
 * @property int $dynamic_rate_type
 * @property string $dynamic_rate_config
 * @property int $node_class
 * @property int $node_speedlimit
 * @property int $node_bandwidth
 * @property int $node_bandwidth_limit
 * @property int $bandwidthlimit_resetday
 * @property int $node_heartbeat
 * @property int $online_user
 * @property string $ipv4
 * @property string $ipv6
 * @property int $node_group
 * @property int $online
 * @property int $gfw_block
 * @property string $password
 * @property int $legacy_mu_allowed
 * @property int|null $legacy_mu_last_used_at
 * @property int $parent_id 0 为不是入口
 * @property int $display_order
 *
 * @mixin Builder
 */
final class Node extends Model
{
    // 已经拿到配置的照样能用
    public const HIDDEN = 0;
    public const SHOWN = 1;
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

    /** @param array<int, array<string, mixed>> $records */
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
