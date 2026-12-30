<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

/**
 * Recent versions know more types, but others would refuse the whole profile for them, and nothing in it can tell them apart.
 */
final class Surfboard extends SurgeProfile
{
    protected function format(): string
    {
        return 'surfboard';
    }

    protected function policy(array $proxy): ?array
    {
        return $proxy['type'] === 'anytls' && ! isset($proxy['reality-opts'])
            ? ['anytls', ...self::address($proxy), $proxy['password'], ...self::tls($proxy)]
            : parent::policy($proxy);
    }

    protected function transport(array $proxy): ?array
    {
        return $proxy['ws-opts']['v2ray-http-upgrade'] ?? false ? null : parent::transport($proxy);
    }
}
