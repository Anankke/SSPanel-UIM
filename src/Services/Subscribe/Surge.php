<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use function in_array;
use function strtr;

/**
 * Hysteria 2 came with Surge for iOS 5.8 and AnyTLS with 5.17, but a profile can tell versions apart from 5.11 on, and the
 * numbers of those before 5.21 are not published.
 */
final class Surge extends SurgeProfile
{
    private const IOS_6_0 = 6012000;
    private const IOS_5_21 = 6008000;
    private const IOS_5_11 = 22;

    protected function format(): string
    {
        return 'surge';
    }

    protected function policy(array $proxy): ?array
    {
        return match ($proxy['type']) {
            'hysteria2' => self::hysteria2($proxy),
            'tuic' => [
                'tuic-v5',
                ...self::address($proxy),
                'uuid' => $proxy['uuid'],
                'password' => $proxy['password'],
                ...self::tls($proxy),
            ],
            'vless' => $this->vless($proxy),
            default => parent::policy($proxy),
        };
    }

    protected function since(array $policy): int
    {
        return match (true) {
            in_array($policy[0], ['tuic-v5', 'vless'], true) || ($policy['ws-http-upgrade'] ?? false) => self::IOS_6_0,
            $policy[0] === 'anytls' => self::IOS_5_21,
            $policy[0] === 'hysteria2' => self::IOS_5_11,
            default => 0,
        };
    }

    protected function smartSince(): ?int
    {
        return Client::hasSmartGroupsLocked() ? null : self::IOS_5_11;
    }

    protected function transport(array $proxy): ?array
    {
        $network = $proxy['type'] === 'vless' ? $proxy['network'] : '';
        $xhttp = $proxy['xhttp-opts'] ?? [];

        return match ($network) {
            'grpc' => $proxy['tls'] ? [
                'grpc' => true,
                'grpc-service-name' => $proxy['grpc-opts']['grpc-service-name'],
            ] : null,
            'xhttp' => [
                'xhttp' => true,
                'xhttp-path' => $xhttp['path'],
                'xhttp-host' => $xhttp['host'],
                'xhttp-mode' => $xhttp['mode'],
            ],
            default => parent::transport($proxy),
        };
    }

    /**
     * @param array<string, mixed> $proxy
     *
     * @return array<int|string, bool|int|string>
     */
    private static function hysteria2(array $proxy): array
    {
        return [
            'hysteria2',
            ...self::address($proxy),
            'password' => $proxy['password'],
            ...self::tls($proxy),
            'salamander-password' => $proxy['obfs-password'] ?? '',
            'download-bandwidth' => (int) Hysteria2::bandwidthMbps($proxy['down'] ?? null) ?: '',
            'port-hopping' => strtr($proxy['ports'] ?? '', [',' => ';', ' ' => '']),
            'port-hopping-interval' => (int) ($proxy['hop-interval'] ?? 0) ?: '',
        ];
    }

    /**
     * @param array<string, mixed> $proxy
     *
     * @return array<int|string, bool|int|string>|null
     */
    private function vless(array $proxy): ?array
    {
        $reality = $proxy['reality-opts'] ?? [];

        return $this->overTransport($proxy, [
            'username' => $proxy['uuid'],
            'flow' => $proxy['flow'] ?? '',
            'encryption' => $proxy['encryption'] ?? '',
            'tls' => $proxy['tls'] && $reality === [],
            'reality-public-key' => $reality['public-key'] ?? '',
            'reality-short-id' => $reality['short-id'] ?? '',
            ...$proxy['tls'] ? self::tls($proxy) : [],
        ]);
    }
}
