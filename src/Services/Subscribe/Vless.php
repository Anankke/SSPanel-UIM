<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Services\Node\NodeSpec;
use InvalidArgumentException;
use RuntimeException;

/** Shared interpretation of sort=11 VLESS settings for every client format. */
final class Vless
{
    public static function enabled(mixed $config): bool
    {
        if (! is_array($config)) {
            return false;
        }

        return in_array($config['enable_vless'] ?? null, [1, '1', true], true);
    }

    public static function client(array $config, string $server): array
    {
        foreach (['network', 'security', 'flow', 'host', 'fingerprint', 'path', 'servicename', 'vless_encryption', 'vless_decryption'] as $field) {
            if (isset($config[$field]) && ! is_string($config[$field])) {
                throw new InvalidArgumentException($field . ' must be a string.');
            }
        }
        if (isset($config['enable_reality']) && ! is_bool($config['enable_reality'])) {
            throw new InvalidArgumentException('enable_reality must be a JSON boolean.');
        }
        if (isset($config['reality_x25519mlkem768']) && ! is_bool($config['reality_x25519mlkem768'])) {
            throw new InvalidArgumentException('reality_x25519mlkem768 must be a JSON boolean.');
        }
        $network = (new NodeSpec($config))->network();
        if (! in_array($network, ['tcp', 'ws', 'grpc', 'httpupgrade', 'xhttp'], true)) {
            throw new InvalidArgumentException('Unsupported VLESS subscription network.');
        }

        $reality = ($config['enable_reality'] ?? false) === true;
        if ($reality && ! in_array((string) ($config['security'] ?? ''), ['', 'reality'], true)) {
            throw new InvalidArgumentException('enable_reality=true contradicts the configured VLESS security.');
        }
        $security = $reality ? 'reality' : (string) ($config['security'] ?? 'none');
        if ($security === 'xtls') {
            $security = 'tls';
        }
        if (! in_array($security, ['none', 'tls', 'reality'], true)) {
            throw new InvalidArgumentException('Unsupported VLESS security.');
        }
        if (! in_array($config['flow'] ?? '', ['', 'xtls-rprx-vision'], true)) {
            throw new InvalidArgumentException('Unsupported VLESS flow.');
        }
        $port = filter_var(
            (new NodeSpec($config))->clientPort(),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 65535]]
        );
        if ($port === false) {
            throw new InvalidArgumentException('VLESS client port must be between 1 and 65535.');
        }
        if ($security === 'reality' && ! $reality) {
            throw new InvalidArgumentException('REALITY requires enable_reality=true in custom_config.');
        }
        $encryption = self::encryption($config);
        if (($config['flow'] ?? '') === 'xtls-rprx-vision' && $encryption === 'none' &&
            ($network !== 'tcp' || ! in_array($security, ['tls', 'reality'], true))) {
            throw new InvalidArgumentException('Vision requires TCP with TLS or REALITY, or VLESS encryption.');
        }
        $result = [
            'port' => $port,
            'network' => $network,
            'security' => $security,
            'flow' => (string) ($config['flow'] ?? ''),
            'encryption' => $encryption,
            'server_name' => (string) ($config['host'] ?? $server),
            'fingerprint' => (string) ($config['fingerprint'] ?? 'chrome'),
            'allow_insecure' => filter_var($config['allow_insecure'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'public_key' => '',
            'short_id' => '',
            'x25519mlkem768' => ($config['reality_x25519mlkem768'] ?? false) === true,
        ];

        if ($reality) {
            $options = $config['reality-opts'] ?? [];
            if (! is_array($options) || ! is_string($options['private_key'] ?? null)) {
                throw new InvalidArgumentException('REALITY requires an X25519 private key.');
            }
            $names = $options['server_names'] ?? [];
            $ids = $options['short_ids'] ?? [];
            if (! is_array($names) || ! isset($names[0]) || ! is_string($names[0]) || $names[0] === '' ||
                ! is_array($ids) || ! array_key_exists(0, $ids) || ! is_string($ids[0])) {
                throw new InvalidArgumentException('REALITY requires server_names and short_ids in custom_config.');
            }

            $listener = (new NodeSpec($config))->reality();
            $result['server_name'] = $listener['server_name'];
            $result['short_id'] = $listener['short_id'];
            if (preg_match('/^(?:[0-9a-fA-F]{2}){0,8}$/', $result['short_id']) !== 1) {
                throw new InvalidArgumentException('REALITY short ID must be even-length hexadecimal, at most 16 characters.');
            }
            $result['public_key'] = self::publicKey((string) ($options['private_key'] ?? ''));
        }

        return $result;
    }

    public static function uri(object $node, object $user, array $config, ?array $client = null): string
    {
        $client ??= self::client($config, (string) $node->server);
        $query = [
            'encryption' => $client['encryption'],
            'security' => $client['security'],
            'type' => $client['network'],
        ];
        if ($client['flow'] !== '') {
            $query['flow'] = $client['flow'];
        }
        if ($client['security'] === 'reality') {
            $query['sni'] = $client['server_name'];
            $query['fp'] = $client['fingerprint'];
            $query['pbk'] = $client['public_key'];
            $query['sid'] = $client['short_id'];
        } elseif ($client['security'] === 'tls') {
            $query['sni'] = $client['server_name'];
            if (isset($config['fingerprint'])) {
                $query['fp'] = $client['fingerprint'];
            }
            if ($client['allow_insecure']) {
                $query['allowInsecure'] = '1';
            }
        }
        $spec = new NodeSpec($config);

        if (in_array($client['network'], ['ws', 'httpupgrade', 'xhttp'], true)) {
            $query['host'] = $spec->transportHost((string) ($config['host'] ?? ''));
            $query['path'] = $spec->path();
            if ($client['network'] === 'xhttp') {
                $query['mode'] = $spec->xhttpMode();
            }
        } elseif ($client['network'] === 'grpc') {
            $query['serviceName'] = $spec->serviceName();
        }

        $host = (string) $node->server;
        if (str_contains($host, ':') && ! str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }

        return 'vless://' . rawurlencode((string) $user->uuid) . '@' . $host . ':' . $client['port']
            . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) . '#' . rawurlencode((string) $node->name);
    }

    private static function encryption(array $config): string
    {
        $encryption = $config['vless_encryption'] ?? '';
        if (in_array($encryption, ['', 'none'], true) && in_array($config['vless_decryption'] ?? '', ['', 'none'], true)) {
            return 'none';
        }
        if (preg_match('/^mlkem768x25519plus\.(native|xorpub|random)\.[01]rtt(\.[\d-]{1,19})*(\.[\w-]{20,})+$/D', $encryption) !== 1 ||
            (new NodeSpec($config))->vlessDecryption() === null) {
            throw new InvalidArgumentException('vless_decryption and vless_encryption must be the pair printed by xray vlessenc.');
        }

        return $encryption;
    }

    private static function publicKey(string $privateKey): string
    {
        if (! function_exists('sodium_crypto_scalarmult_base')) {
            throw new RuntimeException('REALITY subscriptions require the PHP sodium extension.');
        }

        $key = base64_decode(strtr($privateKey, '-_', '+/'), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SCALARMULT_SCALARBYTES) {
            throw new InvalidArgumentException('REALITY private key must be an X25519 base64url key.');
        }

        return rtrim(strtr(base64_encode(sodium_crypto_scalarmult_base($key)), '+/', '-_'), '=');
    }
}
