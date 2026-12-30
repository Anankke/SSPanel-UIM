<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\Config;
use App\Models\User;
use App\Services\Subscribe;
use App\Utils\Tools;
use function array_filter;
use function array_intersect_key;
use function array_map;
use function array_search;
use function array_unique;
use function array_values;
use function file_get_contents;
use function implode;
use function in_array;
use function is_file;
use function is_int;
use function is_string;
use function min;
use function parse_url;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
use function rsort;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strtr;
use function trim;
use const BASE_PATH;
use const PHP_INT_MAX;
use const PHP_URL_HOST;

/**
 * A whole profile in the syntax of Surge: the template of the site, or else the default one, with the nodes put in.
 *
 * A policy is what stands after the name of a proxy there: first the type, the server and the port, then parameters by name.
 *
 * @phpstan-type Policy array<int|string, bool|int|string>
 */
abstract class SurgeProfile extends Base
{
    private const SS2022_METHODS = ['2022-blake3-aes-128-gcm', '2022-blake3-aes-256-gcm'];
    private const BUILT_IN = '/^(?:DIRECT|REJECT(?:-[A-Z-]+)?|CELLULAR(?:-ONLY)?|(?:NO-)?HYBRID)$/';
    private const GROUP_OR_ALIAS = <<<'REGEX'
        ~^(?:\#!(?:REQUIREMENT[ \t]+(?:"[^"\n]*"|\S+)|[A-Z]+-ONLY))?[ \t]*"?([^\s#;/="][^="\n]*?)"?[ \t]*=[ \t]*
        (?:select|url-test|fallback|load-balance|smart|subnet|ssid|direct|reject[a-z-]*)[ \t]*(?:,|$|(?<=[ \t])(?:\#|;|//))~mx
        REGEX;
    private const LINE = <<<'REGEX'
        ~^([ \t]*\#!(?:REQUIREMENT[ \t]+(?:"[^"]*"|\S+)|[A-Z]+-ONLY)[ \t]+)?
        (.*?)
        ([ \t]+(?:\#|//)!(?:REQUIREMENT[ \t]+.+|[A-Z]+-ONLY[ \t]*))?$~x
        REGEX;
    private const SYSTEMS = ['IOS' => 'iOS', 'MACOS' => 'macOS', 'TVOS' => 'tvOS'];
    private const OTHER_MEMBERS = '/^(?:policy-path|include-all-proxies|include-other-group)\s*=/';

    /**
     * @param User $user
     */
    final public function getContent($user): string
    {
        $lines = $names = $since = [];

        foreach ((new Clash($this->nodes($user)))->proxies($user) as $proxy) {
            $policy = $this->policy($proxy);

            if ($policy === null) {
                continue;
            }

            $name = $names[] = self::name($proxy['name']);
            $version = $since[] = $this->since($policy);
            $lines[] = self::from($version) . $name . ' = ' . self::render($policy);
        }

        $versions = array_unique([...$since, $this->smartSince() ?? 0, 0]);
        rsort($versions);
        $members = [];

        foreach ($versions as $version) {
            $members['$proxy_group' . $version] = self::members(
                array_values(array_intersect_key($names, array_filter($since, static fn (int $first): bool => $first <= $version)))
            );
        }

        $link = Subscribe::getUniversalSubLink($user) . '/' . $this->format();

        return strtr($this->groupForEachVersion($this->template(), $versions, $since), [
            ...$members,
            '$subs_link' => $link,
            '$subs_interval' => (string) ((int) Config::obtain('subscribe_update_interval') * 3600),
            '$subs_domain' => (string) parse_url($link, PHP_URL_HOST),
            '$proxies' => implode("\n", $lines),
            '$subscribe_info' => self::usage($user),
        ]);
    }

    /**
     * A name ends at a comma or an equals sign, and after a space each of the other three starts a comment.
     */
    final public static function name(string $name): string
    {
        return (string) preg_replace(
            ['/(^|\s)#/', '/(^|\s);/', '~(^|\s)//~'],
            ['$1＃', '$1；', '$1／／'],
            strtr($name, [',' => '，', '=' => '＝'])
        );
    }

    /**
     * The name of the format, which its template has too.
     */
    abstract protected function format(): string;

    /**
     * @param array<string, mixed> $proxy as Clash has it
     *
     * @return Policy|null null if the client cannot connect to it
     */
    protected function policy(array $proxy): ?array
    {
        return match ($proxy['type']) {
            'ss' => self::ss($proxy),
            'vmess' => $this->overTransport($proxy, [
                'username' => $proxy['uuid'],
                'vmess-aead' => true,
                'tls' => $proxy['tls'],
                ...$proxy['tls'] ? self::tls($proxy) : [],
            ]),
            'trojan' => $this->overTransport($proxy, ['password' => $proxy['password'], ...self::tls($proxy)]),
            'anytls' => isset($proxy['reality-opts'])
                ? null
                : ['anytls', ...self::address($proxy), 'password' => $proxy['password'], ...self::tls($proxy)],
            default => null,
        };
    }

    /**
     * The CORE_VERSION from which a client gets it, 0 for all. One that does not know it would refuse the whole profile.
     *
     * @param Policy $policy
     */
    protected function since(array $policy): int
    {
        return 0;
    }

    protected function smartSince(): ?int
    {
        return null;
    }

    /**
     * @param array<string, mixed> $proxy
     *
     * @return Policy|null null if the client does not have it
     */
    protected function transport(array $proxy): ?array
    {
        $options = $proxy['ws-opts'] ?? [];
        $headers = [];

        foreach ($options['headers'] ?? [] as $name => $value) {
            $headers[] = $name . ':' . $value;
        }

        return match ($proxy['network'] ?? '') {
            '', 'tcp' => [],
            'ws' => [
                'ws' => true,
                'ws-http-upgrade' => (bool) ($options['v2ray-http-upgrade'] ?? false),
                'ws-path' => $options['path'] ?? '/',
                'ws-headers' => implode('|', $headers),
            ],
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $proxy
     * @param Policy $parameters
     *
     * @return Policy|null
     */
    final protected function overTransport(array $proxy, array $parameters): ?array
    {
        $transport = $this->transport($proxy);

        return $transport === null
            ? null
            : [$proxy['type'], ...self::address($proxy), ...$parameters, ...$transport, 'udp-relay' => $proxy['udp']];
    }

    /**
     * @param array<string, mixed> $proxy
     *
     * @return Policy
     */
    final protected static function address(array $proxy): array
    {
        return [$proxy['server'], $proxy['port']];
    }

    /**
     * @param array<string, mixed> $proxy
     *
     * @return Policy
     */
    final protected static function tls(array $proxy): array
    {
        return [
            'sni' => $proxy['servername'] ?? $proxy['sni'] ?? '',
            'skip-cert-verify' => $proxy['skip-cert-verify'] ?? false,
        ];
    }

    /**
     * @param array<string, mixed> $proxy
     *
     * @return Policy|null
     */
    private static function ss(array $proxy): ?array
    {
        $has_plugin = ($proxy['plugin'] ?? '') !== '';
        $obfs = $has_plugin && $proxy['plugin'] === 'obfs' ? $proxy['plugin-opts'] : [];

        if ($has_plugin && ! isset($obfs['mode'])
            || str_starts_with($proxy['cipher'], '2022-') && ! in_array($proxy['cipher'], self::SS2022_METHODS, true)
        ) {
            return null;
        }

        return [
            'ss',
            ...self::address($proxy),
            'encrypt-method' => $proxy['cipher'],
            'password' => $proxy['password'],
            'obfs' => $obfs['mode'] ?? '',
            'obfs-host' => $obfs['host'] ?? '',
            'udp-relay' => $proxy['udp'],
        ];
    }

    /**
     * @param Policy $policy
     */
    private static function render(array $policy): string
    {
        $parts = [];

        foreach ($policy as $name => $value) {
            if ($value === '' || $value === false) {
                continue;
            }

            $value = $value === true ? 'true' : (string) $value;
            $value = preg_match('/[,;"\s]/', $value) === 1 ? '"' . $value . '"' : $value;
            $parts[] = is_int($name) ? $value : $name . '=' . $value;
        }

        return implode(', ', $parts);
    }

    /**
     * @param list<string> $names
     */
    private static function members(array $names): string
    {
        return $names === [] ? 'REJECT' : implode(', ', $names);
    }

    /**
     * What a line starts with that is for this CORE_VERSION and later. Clients that cannot tell it take the line for a comment.
     */
    private static function from(int $version): string
    {
        return $version === 0 ? '' : '#!REQUIREMENT CORE_VERSION>=' . $version . ' ';
    }

    /**
     * @param list<int> $versions
     * @param list<int> $since
     */
    private function groupForEachVersion(string $template, array $versions, array $since): string
    {
        preg_match_all(self::GROUP_OR_ALIAS, $template, $others);

        return (string) preg_replace_callback(
            '~^.*(?:\$proxy_group|=[ \t]*smart[ \t]*,).*$~m',
            fn (array $line): string => $this->lineForEachVersion($line[0], $versions, $since, $others[1]),
            $template
        );
    }

    /**
     * @param list<int> $versions
     * @param list<int> $since
     * @param list<string> $others
     */
    private function lineForEachVersion(string $line, array $versions, array $since, array $others): string
    {
        preg_match(self::LINE, $line, $match);
        [, $front, $group, $back] = $match + ['', '', '', ''];
        $own = array_filter([self::condition($front), self::condition($back)]);
        $smart_since = $this->smartSince() ?? PHP_INT_MAX;
        $groups = [];

        foreach ($versions as $version) {
            $has_nodes = $since !== [] && min($since) <= $version;
            $is_smart_known = $version >= $smart_since || $own !== [] && $this->smartSince() !== null;
            $groups[$version] = self::smartGroup($group, $is_smart_known, $has_nodes ? $others : ['$proxy_group', ...$others]);
        }

        $lines = [];
        $before = null;

        foreach ($groups as $version => $group) {
            $next = $versions[array_search($version, $versions, true) + 1] ?? null;

            if ($next !== null && $groups[$next] === $group && ! (in_array($version, $since, true) && str_contains($group, '$proxy_group'))) {
                continue;
            }

            $group = str_replace('$proxy_group', '$proxy_group' . $version, $group);
            $conditions = [
                ...array_map(static fn (string $condition): string => "({$condition})", array_values($own)),
                ...$version === 0 ? [] : ['CORE_VERSION>=' . $version],
                ...$before === null ? [] : ['CORE_VERSION<' . $before],
            ];
            $lines[] = $version === 0 && $before === null
                ? $front . $group . $back
                : self::requirement($group, implode(' AND ', $conditions), $front === '' && $version === 0);
            $before = $version;
        }

        return implode("\n", $lines);
    }

    private static function requirement(string $line, string $condition, bool $is_last): string
    {
        $condition = str_contains($condition, ' ') ? '"' . $condition . '"' : $condition;
        $line = self::withoutComment($line);

        return $is_last ? "{$line} //!REQUIREMENT {$condition}" : "#!REQUIREMENT {$condition} {$line}";
    }

    private static function condition(string $directive): ?string
    {
        return preg_match('~!(?:REQUIREMENT[ \t]+"?(.+?)"?|(IOS|MACOS|TVOS)-ONLY)[ \t]*$~', $directive, $match) !== 1
            ? null
            : (isset($match[2]) ? "SYSTEM=='" . self::SYSTEMS[$match[2]] . "'" : $match[1]);
    }

    private static function withoutComment(string $line): string
    {
        return (string) preg_replace('~^([ \t]*[^\s#;/](?:[^"]|"[^"]*")*?)[ \t]+(?:#|;|//).*$~', '$1', $line);
    }

    /**
     * @param list<string> $not_nodes
     */
    private static function smartGroup(string $line, bool $is_known, array $not_nodes): string
    {
        if (preg_match('~^([ \t]*[^\s#;/=][^=]*=[ \t]*)smart[ \t]*,(.*)$~', self::withoutComment($line), $match) !== 1) {
            return $line;
        }

        [, $name, $rest] = $match;
        preg_match_all('~(?:[^",]|"[^"]*")+~', $rest, $parts);
        $kept = [];
        $has_node = false;

        foreach ($parts[0] as $part) {
            $member = trim($part, " \t\"");
            $is_parameter = str_contains($part, '=');

            if (! $is_parameter && (in_array($member, $not_nodes, true) || preg_match(self::BUILT_IN, $member) === 1)) {
                continue;
            }

            $kept[] = $part;
            $has_node = $has_node || ($is_parameter ? preg_match(self::OTHER_MEMBERS, $member) === 1 : $member !== '');
        }

        return $is_known && $has_node ? $name . 'smart,' . implode(',', $kept) : $name . 'url-test,' . $rest;
    }

    private static function usage(User $user): string
    {
        $site = Config::obtain('appName');

        return sprintf(
            'title="%s订阅信息", content="上传流量：%s\n下载流量：%s\n剩余流量：%s\n套餐流量：%s\n到期时间：%s"',
            str_replace('"', '', is_string($site) ? $site : ''),
            Tools::autoBytes($user->u),
            Tools::autoBytes($user->d),
            $user->unusedTraffic(),
            $user->enableTraffic(),
            $user->class > 0 ? $user->class_expire : '无'
        );
    }

    private function template(): string
    {
        $file = BASE_PATH . '/resources/subscribe/' . $this->format() . '.conf';

        foreach (['/local/', '/config/'] as $directory) {
            if (is_file(BASE_PATH . $directory . $this->format() . '.conf')) {
                $file = BASE_PATH . $directory . $this->format() . '.conf';
                break;
            }
        }

        return str_replace("\r\n", "\n", (string) file_get_contents($file));
    }
}
