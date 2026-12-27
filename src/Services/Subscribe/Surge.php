<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use function in_array;
use function strtr;

final class Surge extends SurgeProfile
{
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

    protected function isNew(array $policy): bool
    {
        return in_array($policy[0], ['tuic-v5', 'vless'], true) || ($policy['ws-http-upgrade'] ?? false);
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
