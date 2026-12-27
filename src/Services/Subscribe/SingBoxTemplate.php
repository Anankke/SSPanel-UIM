<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function in_array;
use function is_array;
use function preg_match;
use function version_compare;

final class SingBoxTemplate
{
    /**
     * @return string|null of the sing-box in the client, like 1.12, null if it does not tell
     */
    public static function clientVersion(): ?string
    {
        $client = Client::name();

        if (preg_match('/sing-box[ \/]v?(\d+\.\d+)/i', $client, $match) === 1) {
            return $match[1];
        }

        // Hiddify tells its own version only. Up to 2.5.7 it has sing-box 1.8, from 4.0 on 1.13.
        return preg_match('/hiddifynext\/[0-3]\./i', $client) === 1 ? '1.8' : null;
    }

    public static function isBefore(string $version): bool
    {
        $client = self::clientVersion();

        return $client !== null && version_compare($client, $version, '<');
    }

    /**
     * What the client reads instead of a template for sing-box 1.14. One that does not tell its version gets what 1.12,
     * 1.13 and 1.14 all start with.
     *
     * @param array<string, mixed> $template
     *
     * @return array<string, mixed>
     */
    public static function forClient(array $template): array
    {
        $is_unknown = self::clientVersion() === null;

        if (! $is_unknown && ! self::isBefore('1.14')) {
            return $template;
        }

        $rules = [];

        foreach ($template['dns']['rules'] ?? [] as $rule) {
            if (($rule['action'] ?? '') === 'evaluate') {
                continue;
            }

            if (isset($rule['match_response'])) {
                if ($rule['invert'] ?? false) {
                    $rule = ['query_type' => ['A', 'AAAA']] + array_diff_key($rule, ['rule_set' => 0, 'invert' => 0]);
                } elseif ($is_unknown) {
                    // Before 1.14 a rule set of addresses checks the answer without match_response. 1.14 does not start with that.
                    continue;
                }

                unset($rule['match_response']);
            }

            $rules[] = $rule;
        }

        if (isset($template['dns']['rules'])) {
            $template['dns']['rules'] = $rules;
        }

        foreach ($template['route']['rule_set'] ?? [] as $index => $set) {
            $detour = $set['http_client']['detour'] ?? null;
            $template['route']['rule_set'][$index] = array_diff_key($set, ['http_client' => 0])
                + ($detour === null ? [] : ['download_detour' => $detour]);
        }

        return self::isBefore('1.12') ? self::withOldDns($template) : $template;
    }

    /**
     * For 1.11, which older ones do not read either.
     *
     * @param array<string, mixed> $template
     *
     * @return array<string, mixed>
     */
    private static function withOldDns(array $template): array
    {
        foreach ($template['dns']['servers'] ?? [] as $index => $server) {
            $type = $server['type'] ?? '';
            $is_local = in_array($type, ['local', 'fakeip'], true);

            if (! $is_local && ($type === '' || ! isset($server['server']))) {
                continue;
            }

            if ($type === 'fakeip') {
                $template['dns']['fakeip'] = ['enabled' => true]
                    + array_intersect_key($server, array_flip(['inet4_range', 'inet6_range']));
            }

            // Without a detour 1.11 would ask through the proxy, where later ones ask directly.
            $template['dns']['servers'][$index] = array_filter([
                'tag' => $server['tag'] ?? '',
                'address' => $is_local ? $type : $type . '://' . Hysteria2::formatHost($server['server'])
                    . (isset($server['server_port']) ? ':' . $server['server_port'] : '') . ($server['path'] ?? ''),
                'address_resolver' => self::resolver($server['domain_resolver'] ?? ''),
                'detour' => $type === 'fakeip' ? '' : $server['detour'] ?? 'direct',
            ]);
        }

        foreach ($template['dns']['rules'] ?? [] as $index => $rule) {
            if (($rule['action'] ?? '') === 'predefined') {
                $template['dns']['rules'][$index] = ['action' => 'reject'] + array_diff_key($rule, ['rcode' => 0]);
            }
        }

        $resolver = self::resolver($template['route']['default_domain_resolver'] ?? '');

        if ($resolver !== '') {
            $template['dns']['rules'] = [['outbound' => ['any'], 'server' => $resolver], ...$template['dns']['rules'] ?? []];
        }

        unset($template['route']['default_domain_resolver']);

        return $template;
    }

    /**
     * A resolver is the tag of a server, or an object with it.
     */
    private static function resolver(mixed $resolver): string
    {
        return is_array($resolver) ? $resolver['server'] ?? '' : $resolver;
    }
}
