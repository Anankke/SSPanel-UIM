<?php

declare(strict_types=1);

namespace App\Services\Import;

use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_values;
use function is_array;
use function preg_match;
use function restore_error_handler;
use function set_error_handler;
use function strtr;
use function var_export;
use function yaml_parse;

/**
 * A template of V2Board for Clash or Stash as statements for config/appprofile.php.
 */
final class ClashTemplate
{
    /**
     * @param string $client Clash or Stash, what the names of the variables begin with
     *
     * @return string|null null if it cannot be read
     */
    public static function toPhp(string $client, string $yaml): ?string
    {
        // Neither tells otherwise than by a warning that it does not understand something.
        set_error_handler(static fn (): bool => true);

        try {
            $template = yaml_parse($yaml);

            if (! is_array($template) || ! is_array($template['proxy-groups'] ?? null)) {
                return null;
            }

            $groups = [];

            foreach ($template['proxy-groups'] as $group) {
                $group['proxies'] = self::placeNodes($group['proxies'] ?? []);
                $groups[] = $group;
            }
        } finally {
            restore_error_handler();
        }

        $settings = array_filter(
            array_diff_key($template, array_flip(['proxy-groups', 'rules'])),
            static fn (mixed $value): bool => $value !== null
        );

        // The first rule is one that the old site adds to those of the template.
        return self::assign($client . '_Config', $settings)
            . self::assign($client . '_Group_Indexes', [])
            . self::assign($client . '_Group_Config', [
                'proxy-groups' => $groups,
                'rules' => ['DOMAIN,$subs_domain,DIRECT', ...array_values($template['rules'] ?? [])],
            ]);
    }

    /**
     * The old site adds all nodes to a group, or where it has regular expressions, those whose names match. They come last.
     *
     * @param array<mixed> $proxies
     *
     * @return list<string>
     */
    private static function placeNodes(array $proxies): array
    {
        $named = $placed = [];

        foreach ($proxies as $proxy) {
            if (preg_match((string) $proxy, '') === false) {
                $named[] = (string) $proxy;
            } else {
                $placed[] = '{nodes:' . $proxy . '}';
            }
        }

        return [...$named, ...$placed === [] ? ['{nodes}'] : $placed];
    }

    /**
     * @param array<mixed> $value
     */
    private static function assign(string $variable, array $value): string
    {
        return "\$_ENV['{$variable}'] = " . strtr(var_export($value, true), [
            '$app_name' => "' . App\Models\Config::obtain('appName') . '",
            '$subs_domain' => "' . parse_url(\$_ENV['subUrl'], PHP_URL_HOST) . '",
        ]) . ";\n\n";
    }
}
