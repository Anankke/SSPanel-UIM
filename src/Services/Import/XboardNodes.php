<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Services\Node\RateRanges;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use stdClass;
use function array_diff_key;
use function array_filter;
use function array_map;
use function date_default_timezone_get;
use function hash;
use function implode;
use function is_array;
use function json_decode;
use function json_encode;

/**
 * The one node table of Xboard as the tables that V2Board has.
 */
final class XboardNodes
{
    private const PROTOCOLS = ['hysteria' => 'hysteria2'];
    private const REALITY = 2;
    // What config/app.php of Xboard says: its nodes have times without a zone, and keys are made from them.
    private const TIME_ZONE = 'Asia/Shanghai';
    private const HALF_A_YEAR = 182 * 86400;

    public static function of(Connection $db, int $now): V2boardNodes
    {
        $tables = [];
        $codes = [];
        $has_same_clock = self::hasSameClock($now);
        $machine_tokens = $db->table('v2_server_machine')->where('is_active', true)->pluck('token', 'id');

        foreach ($db->table('v2_server')->orderBy('id')->get() as $server) {
            $protocol = self::PROTOCOLS[$server->type] ?? $server->type;
            $code = (string) $server->code;
            $row = self::row($server);
            $row->rate_ranges = $has_same_clock && (bool) $server->rate_time_enable ? RateRanges::of(self::decode($server->rate_time_ranges))->ranges : [];
            // Xboard keeps such a node from its machine only; a back end that connects by itself goes on with it.
            $row->is_off = ! (bool) $server->enabled && $server->machine_id !== null;
            $token = (bool) $server->enabled ? $machine_tokens->get((int) $server->machine_id) : null;

            if ($token !== null) {
                $row->own_key = ['deployment' => 'xboard/machine-' . $server->machine_id, 'verifier' => hash('sha256', $token)];
            }

            // Asked for a number, Xboard looks for a node with that code first, and back ends need not say the protocol.
            if ($code !== '') {
                $row->also_asked_as = [$protocol . ':' . $code, ...isset($codes[$code]) ? [] : [':' . $code]];
                $codes[$code] = true;
            }

            $tables[$protocol] ??= new Collection();
            $tables[$protocol]->put((int) $server->id, $row);
        }

        return new V2boardNodes($tables);
    }

    /**
     * Its times are those of Shanghai, and ours are those of this site.
     */
    public static function hasSameClock(int $now): bool
    {
        [$here, $there] = [new DateTimeZone(date_default_timezone_get()), new DateTimeZone(self::TIME_ZONE)];

        foreach ([$now, $now + self::HALF_A_YEAR] as $time) {
            $time = (new DateTimeImmutable())->setTimestamp($time);

            if ($here->getOffset($time) !== $there->getOffset($time)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, string> name of a node => its ranges that begin after their end, which Xboard never applies
     */
    public static function deadRanges(Connection $db): array
    {
        $dead = [];

        foreach ($db->table('v2_server')->where('rate_time_enable', true)->get() as $server) {
            $ranges = array_filter(
                self::decode($server->rate_time_ranges),
                static fn (array $range): bool => ($range['start'] ?? '') > ($range['end'] ?? '')
            );

            if ($ranges !== []) {
                $dead[$server->name] = implode('、', array_map(static fn (array $range): string => $range['start'] . '-' . $range['end'], $ranges));
            }
        }

        return $dead;
    }

    private static function row(stdClass $server): stdClass
    {
        $settings = self::decode($server->protocol_settings);
        // An array where the protocol always has TLS.
        $security = is_array($settings['tls'] ?? null) ? 1 : (int) ($settings['tls'] ?? $server->type === 'trojan');
        $tls = match (true) {
            is_array($settings['tls'] ?? null) => $settings['tls'],
            $security === self::REALITY => $settings['reality_settings'] ?? [],
            default => $settings['tls_settings'] ?? [],
        };
        $created_at = new DateTimeImmutable((string) $server->created_at, new DateTimeZone(self::TIME_ZONE));
        $obfs = is_array($settings['obfs'] ?? null) ? $settings['obfs'] : [];
        $has_obfs = (bool) ($obfs['open'] ?? false);
        $has_utls = (bool) ($settings['utls']['enabled'] ?? false);
        $has_encryption = (bool) ($settings['encryption']['enabled'] ?? false);
        $has_multiplex = (bool) ($settings['multiplex']['enabled'] ?? false);
        $has_ech = (bool) ($tls['ech']['enabled'] ?? false);

        return (object) [
            'id' => (int) $server->id,
            'parent_id' => $server->parent_id,
            'group_id' => $server->group_ids,
            'name' => $server->name,
            'host' => $server->host,
            'port' => $server->port,
            'server_port' => $server->server_port,
            'rate' => $server->rate,
            'show' => $server->show,
            'sort' => $server->sort,
            'created_at' => $created_at->getTimestamp(),
            'cipher' => $settings['cipher'] ?? '',
            'version' => $settings['version'] ?? ($server->type === 'tuic' ? 5 : 2),
            'congestion_control' => $settings['congestion_control'] ?? '',
            'udp_relay_mode' => $settings['udp_relay_mode'] ?? '',
            'network' => $settings['network'] ?? '',
            // Its subscriptions leave the cipher of VMess to the client.
            'network_settings' => json_encode(array_diff_key((array) ($settings['network_settings'] ?? []), ['security' => 0])),
            'tls' => $security,
            'tls_settings' => json_encode(['ech' => $has_ech ? 'on' : ''] + $tls),
            'server_name' => $tls['server_name'] ?? '',
            'allow_insecure' => (int) ($tls['allow_insecure'] ?? 0),
            'flow' => $settings['flow'] ?? '',
            'obfs' => match (true) {
                $server->type === 'shadowsocks' => $settings['plugin'] ?? '',
                $has_obfs => $obfs['type'] ?? 'salamander',
                default => '',
            },
            'obfs_password' => $has_obfs ? $obfs['password'] ?? '' : '',
            'up_mbps' => $settings['bandwidth']['up'] ?? 0,
            'down_mbps' => $settings['bandwidth']['down'] ?? 0,
            'hop_interval' => (int) ($settings['hop_interval'] ?? 0),
            'padding_scheme' => json_encode($settings['padding_scheme'] ?? []),
            'transport' => $settings['transport'] ?? 'TCP',
            'traffic_pattern' => $settings['traffic_pattern'] ?? '',
            'utls' => $has_utls ? $settings['utls']['fingerprint'] ?? 'chrome' : '',
            'x25519mlkem768' => false,
            'more_config' => [
                'vless_encryption' => $has_encryption ? $settings['encryption']['encryption'] ?? '' : '',
                'vless_decryption' => $has_encryption ? $settings['encryption']['decryption'] ?? '' : '',
                'multiplex' => $has_multiplex ? $settings['multiplex'] : [],
                'custom_outbounds' => self::decode($server->custom_outbounds),
                'custom_routes' => self::decode($server->custom_routes),
                'cert_config' => self::certificate(self::decode($server->cert_config)),
            ],
            'traffic_limit' => (int) $server->transfer_enable,
            'traffic_used' => (int) $server->u + (int) $server->d,
        ];
    }

    /**
     * As Xboard gives it to the back end.
     *
     * @param array<mixed> $config
     *
     * @return array<mixed>
     */
    private static function certificate(array $config): array
    {
        $mode = $config['cert_mode'] ?? $config['mode'] ?? null;

        return $mode === null || $mode === 'none' ? [] : ['cert_mode' => $mode] + array_diff_key($config, ['mode' => 0]);
    }

    /**
     * @return array<mixed>
     */
    private static function decode(?string $json): array
    {
        $value = json_decode((string) $json, true);

        return is_array($value) ? $value : [];
    }
}
