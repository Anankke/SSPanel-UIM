<?php

declare(strict_types=1);

namespace App\Services\Node;

use App\Services\Subscribe\Vless;
use stdClass;
use function base64_encode;
use function bin2hex;
use function intdiv;
use function is_string;
use function json_decode;
use function json_encode;
use function property_exists;
use function random_bytes;
use function rtrim;
use function strtr;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 保存节点时替站长补上 custom_config 里能自己定的，填了的不动
 */
final class NodeConfig
{
    public static function complete(int $sort, string $raw): string
    {
        $config = json_decode($raw);

        if (! $config instanceof stdClass) {
            return $raw;
        }

        $before = json_encode($config);

        if ($sort === 1) {
            self::serverKey($config);
        }

        if (($config->enable_reality ?? false) === true &&
            ($sort === 16 || ($sort === 11 && Vless::enabled((array) $config)))) {
            self::reality($config);
        }

        if ($sort === 15) {
            self::portHopping($config->portHopping ?? null);
            self::portHopping($config->hysteria2->portHopping ?? null);
            self::portHopping($config->hysteria2->finalmask->quicParams->udpHop ?? null);
        }

        return json_encode($config) === $before
            ? $raw
            : (string) json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * ppanel-node 只能用文本的 Base64
     */
    private static function serverKey(stdClass $config): void
    {
        $length = is_string($config->method ?? '') ? (new NodeSpec((array) $config, 1))->ssServerKeyLength() : 0;

        if ($length > 1 && ($config->server_key ?? '') === '') {
            $config->server_key = base64_encode(bin2hex(random_bytes(intdiv($length, 2))));
        }
    }

    private static function reality(stdClass $config): void
    {
        $options = $config->{'reality-opts'} ?? new stdClass();

        if (! $options instanceof stdClass) {
            return;
        }

        if (($options->private_key ?? '') === '') {
            $options->private_key = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        }

        if (($options->short_ids ?? []) === []) {
            $options->short_ids = [bin2hex(random_bytes(8))];
        }

        $config->{'reality-opts'} = $options;
    }

    /**
     * 旧写法是 enable；没写开不开时，填了 ports 就是要开
     */
    private static function portHopping(mixed $hop): void
    {
        if (! $hop instanceof stdClass) {
            return;
        }

        if (property_exists($hop, 'enable')) {
            $hop->enabled ??= $hop->enable;
            unset($hop->enable);
        }

        if (is_string($hop->ports ?? null) && $hop->ports !== '') {
            $hop->enabled ??= true;
        }
    }
}
