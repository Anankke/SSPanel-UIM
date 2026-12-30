<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\Config;
use App\Models\User;
use App\Utils\Tools;
use function array_any;
use function array_diff;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_search;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function explode;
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
use function preg_quote;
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
    private const NODES = '~,[ \t]*\K\{nodes(?::(?:[ \t]*(?:<|≤)[^}\n]*|([^\w\s\\\\\x80-\xff])(?:\\\\.|(?!\1)[^\\\\\n])*+\1[a-zA-Z]*))?\}(?![^\s,])~';
    private const GROUP_SECTION = '~^[ \t]*\[Proxy Group\].*+(?:\n(?![ \t]*\[[^=\n]*$).*+)*+~mi';
    private const RULE_SECTION = '~^[ \t]*\[Rule\].*+(?:\n(?![ \t]*\[[^=\n]*$).*+)*+~mi';
    private const OWN_NODE = <<<'REGEX'
        ~^[ \t]*\[Proxy\].*(?:\n(?![ \t]*\[[^=\n]*$|(?&own)).*+)*+\n(?<own>(?![ \t]*(?:\#(?!!)|;|//))[^=\n]+=[ \t]*(?!direct|reject)[a-z])|^(?![ \t]*(?:\#(?!!)|;|//)).*,[ \t]*policy-path[ \t]*=~mi
        REGEX;
    private const PART = '~(?:[^",]++|"[^"]*+")++~';
    private const SYSTEMS = ['IOS' => 'iOS', 'MACOS' => 'macOS', 'TVOS' => 'tvOS'];
    private const OTHER_MEMBERS = '/^(?:policy-path|include-all-proxies|include-other-group)\s*=/';

    /**
     * @param User $user
     */
    final public function getContent($user): string
    {
        $lines = $names = $since = [];

        foreach ((new Clash($this->nodes($user)))->proxies($user) as $index => $proxy) {
            $policy = $this->policy($proxy);

            if ($policy === null) {
                continue;
            }

            $names[$index] = $proxy['name'];
            $version = $since[$index] = $this->since($policy);
            $lines[] = self::from($version) . self::name($proxy['name']) . ' = ' . self::render($policy);
        }

        $template = $this->template();
        preg_match_all(self::OWN_NODE, $template, $own);

        if ($this->askedByLink()->hasNone($lines, $own[0])) {
            return '';
        }

        $versions = array_unique([...$since, $this->smartSince() ?? 0, 0]);
        rsort($versions);
        [$template, $lists] = self::nodeLists($template);
        $template = self::withoutLeftOut($template, array_map(self::name(...), $this->askedByLink()->leftOut($user, $this->nodes($user))));
        $members = $variables = [];

        foreach ($versions as $version) {
            $known = array_intersect_key($names, array_filter($since, static fn (int $first): bool => $first <= $version));
            $members[$version] = ['$proxy_group' => $known === [] ? 'REJECT' : self::members($known)];

            foreach ($lists as $list => [$member, $earlier]) {
                $members[$version][$list] = self::members(array_diff(
                    $this->placeNodes($user, [$member], $known) ?? [],
                    $this->placeNodes($user, $earlier, $known) ?? []
                ));
            }

            foreach ($members[$version] as $list => $text) {
                $variables[self::ofVersion($list, $version)] = $text;
            }
        }

        $link = $this->askedByLink()->link($user, $this->format());

        return strtr($this->groupForEachVersion($template, $versions, $since, $members), [
            ...$variables,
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
     * @param array<string> $names
     */
    private static function members(array $names): string
    {
        return implode(', ', array_map(self::name(...), $names));
    }

    /**
     * @return array{string, array<string, array{string, list<string>}>}
     */
    private static function nodeLists(string $template): array
    {
        $lists = [];

        $line_lists = static function (array $line) use (&$lists): string {
            if (preg_match(self::NODES, $line[0]) !== 1) {
                return $line[0];
            }

            $earlier = [];
            $line = preg_replace('~,[ \t]*\K\$proxy_group(?![^\s,])~', '{nodes}', $line[0]);

            // A regular expression may have commas, equals signs and comment marks in it.
            return (string) preg_replace_callback(self::NODES, static function (array $member) use (&$lists, &$earlier): string {
                $list = '$proxy_group_' . count($lists) . '_';
                $lists[$list] = [$member[0], $earlier];
                $earlier[] = $member[0];

                return $list;
            }, (string) $line);
        };
        $template = (string) preg_replace_callback(
            self::GROUP_SECTION,
            static fn (array $section): string => (string) preg_replace_callback('~^(?![ \t]*(?:#(?!!)|;|//)).*\{nodes.*$~m', $line_lists, $section[0]),
            $template
        );

        return [$template, $lists];
    }

    /**
     * @param array<string> $names
     */
    private static function withoutLeftOut(string $template, array $names): string
    {
        preg_match_all('~^[ \t]*"?([^="\n]+?)"?[ \t]*=~m', $template, $own);
        $names = array_diff($names, $own[1]);

        if ($names === []) {
            return $template;
        }

        $member = '~,[ \t]*"?(?:' . implode('|', array_map(static fn (string $name): string => preg_quote($name, '~'), $names))
            . ')"?(?=[ \t]*(?:,|$)|[ \t]+(?:#|;|//))~m';
        $template = (string) preg_replace_callback(self::GROUP_SECTION, static fn (array $section): string => implode("\n", array_map(
            static fn (string $line): string => self::withoutEmpty((string) preg_replace($member, ', $left_out', $line), ['$left_out']),
            explode("\n", $section[0])
        )), $template);

        return (string) preg_replace_callback(
            self::RULE_SECTION,
            static fn (array $section): string => Only::rejected($section[0], $names),
            $template
        );
    }

    private static function ofVersion(string $text, int $version): string
    {
        return str_replace('$proxy_group', '$proxy_group' . $version, $text);
    }

    /**
     * @param list<string> $empty
     */
    private static function withoutEmpty(string $line, array $empty): string
    {
        $list = '(?:' . implode('|', array_map(static fn (string $name): string => preg_quote($name, '~'), $empty)) . ')';
        $left = $empty === [] ? $line : (string) preg_replace("~,[ \t]*{$list}~", '', $line);

        if ($left === $line) {
            return $line;
        }

        preg_match_all(self::PART, self::withoutComment($left), $parts);

        return array_any(array_slice($parts[0], 1), static fn (string $part): bool => trim($part) !== '' && ! str_contains($part, '='))
            ? $left
            : (string) preg_replace("~,[ \t]*{$list}~", '', (string) preg_replace("~{$list}~", 'REJECT', $line, 1));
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
     * @param array<int, int> $since
     * @param array<int, array<string, string>> $members
     */
    private function groupForEachVersion(string $template, array $versions, array $since, array $members): string
    {
        preg_match_all(self::GROUP_OR_ALIAS, $template, $others);

        return (string) preg_replace_callback(
            '~^.*(?:\$proxy_group|=[ \t]*smart[ \t]*,).*$~m',
            fn (array $line): string => $this->lineForEachVersion($line[0], $versions, $since, $members, $others[1]),
            $template
        );
    }

    /**
     * @param list<int> $versions
     * @param array<int, int> $since
     * @param array<int, array<string, string>> $members
     * @param list<string> $others
     */
    private function lineForEachVersion(string $line, array $versions, array $since, array $members, array $others): string
    {
        preg_match(self::LINE, $line, $match);
        [, $front, $group, $back] = $match + ['', '', '', ''];
        $own = array_filter([self::condition($front), self::condition($back)]);
        $smart_since = $this->smartSince() ?? PHP_INT_MAX;
        $groups = [];

        foreach ($versions as $version) {
            $has_nodes = $since !== [] && min($since) <= $version;
            $is_smart_known = $version >= $smart_since || $own !== [] && $this->smartSince() !== null;
            $filled = self::withoutEmpty($group, array_keys($members[$version], '', true));
            $groups[$version] = self::smartGroup($filled, $is_smart_known, $has_nodes ? $others : ['$proxy_group', ...$others]);
        }

        $lines = [];
        $before = null;

        foreach ($groups as $version => $group) {
            $next = $versions[array_search($version, $versions, true) + 1] ?? null;

            if ($next !== null && strtr($groups[$next], $members[$next]) === strtr($group, $members[$version])) {
                continue;
            }

            $group = self::ofVersion($group, $version);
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
        return (string) preg_replace('~^([ \t]*[^\s#;/](?:[^" \t]++|"[^"]*+"|[ \t]++(?!#|;|//))*+)[ \t]+(?:#|;|//).*$~', '$1', $line);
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
        preg_match_all(self::PART, $rest, $parts);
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
