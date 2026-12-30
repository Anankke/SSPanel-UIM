<?php

declare(strict_types=1);

namespace App\Services\Node;

use function addcslashes;
use function array_any;
use function array_filter;
use function base64_decode;
use function chunk_split;
use function ctype_digit;
use function explode;
use function hash;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function openssl_x509_fingerprint;
use function openssl_x509_parse;
use function preg_match_all;
use function preg_replace;
use function preg_split;
use function stripslashes;

final readonly class SsPlugin
{
    private const OTHERS_OF_CLASH = ['gost-plugin', 'shadow-tls', 'restls', 'kcptun', 'jls'];

    public function __construct(private string $name, private mixed $options)
    {
    }

    /**
     * @return array{string, array<string, mixed>|null}|null
     */
    public function clash(): ?array
    {
        $options = is_array($this->options) ? $this->options : null;

        return match (true) {
            $this->name === '' => ['', null],
            $this->isObfs() => self::withMode('obfs', $options ?? $this->obfs(), ['http', 'tls']),
            // Clash 不能只认一张给定的证书
            $this->name === 'v2ray-plugin' && $this->hasCertificate() => null,
            $this->name === 'v2ray-plugin' => self::withMode('v2ray-plugin', ($options ?? $this->v2ray()) + ['mode' => 'websocket'], ['websocket']),
            in_array($this->name, self::OTHERS_OF_CLASH, true) => $options === null ? null : [$this->name, $options],
            default => null,
        };
    }

    /**
     * @return array{string, string}|null
     */
    public function sip003(): ?array
    {
        $given = $this->options;

        return match (true) {
            $this->name === '' => ['', ''],
            $this->isObfs() => $this->obfsLocal(),
            ! is_array($given) => [$this->name, (string) $given],
            $this->name === 'v2ray-plugin' => [$this->name, self::v2raySip003($given)],
            default => null,
        };
    }

    /**
     * @return array{string, string}|null
     */
    public function singBox(): ?array
    {
        $plugin = $this->sip003();

        return match ($plugin[0] ?? null) {
            '' => $plugin,
            'obfs-local' => [$plugin[0], self::withoutEmpty($plugin[1])],
            'v2ray-plugin' => self::loadsInSingBox(self::split($plugin[1])) ? [$plugin[0], self::withoutEmpty($plugin[1])] : null,
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $modes
     *
     * @return array{string, array<string, mixed>}|null
     */
    private static function withMode(string $name, array $options, array $modes): ?array
    {
        return in_array($options['mode'] ?? '', $modes, true) ? [$name, $options] : null;
    }

    /**
     * @param array<string, bool|string> $options
     */
    private static function join(array $options): string
    {
        $parts = [];

        foreach ($options as $key => $value) {
            if ($value === '' || $value === false) {
                continue;
            }

            $parts[] = $value === true ? $key : $key . '=' . addcslashes((string) $value, '\\;=');
        }

        return implode(';', $parts);
    }

    /**
     * @param array<string, mixed> $given
     */
    private static function v2raySip003(array $given): string
    {
        $mode = $given['mode'] ?? '';

        return self::join([
            'mode' => $mode === 'websocket' ? '' : $mode,
            'tls' => (bool) ($given['tls'] ?? false),
            'host' => $given['host'] ?? '',
            'path' => $given['path'] ?? '',
            'cert' => $given['cert'] ?? '',
            'certRaw' => $given['certRaw'] ?? '',
            'mux' => $given['mux'] ?? true ? '' : '0',
        ]);
    }

    /**
     * @param array<string, string> $given
     */
    private static function loadsInSingBox(array $given): bool
    {
        $has_tls = isset($given['tls']);

        return in_array($given['mode'] ?? 'websocket', $has_tls ? ['websocket', 'quic'] : ['websocket'], true)
            && ctype_digit($given['mux'] ?? '1')
            // cert 是文件路径，sing-box 到用户的设备上去读
            && (! $has_tls || ($given['cert'] ?? '') === '' && (! isset($given['certRaw']) || self::isCertificate($given['certRaw'])));
    }

    private static function isCertificate(string $base64): bool
    {
        // sing-box 自己也包这一层，所以整份 PEM 它也收
        preg_match_all(
            '~^-----BEGIN CERTIFICATE-----\s*$([A-Za-z0-9+/=\s]*)^-----END CERTIFICATE-----\s*$~m',
            "-----BEGIN CERTIFICATE-----\n{$base64}\n-----END CERTIFICATE-----",
            $found
        );

        return array_any($found[1], static function (string $text): bool {
            $text = (string) preg_replace('/\s+/', '', $text);
            $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split($text, 64, "\n") . '-----END CERTIFICATE-----';

            // OpenSSL 不管证书后面多出来的，sing-box 不收
            return openssl_x509_parse($pem) !== false
                && openssl_x509_fingerprint($pem, 'sha256') === hash('sha256', (string) base64_decode($text, true));
        });
    }

    private static function withoutEmpty(string $options): string
    {
        return implode(';', array_filter(preg_split('/(?<!\\\\);/', $options) ?: [], static fn (string $part): bool => $part !== ''));
    }

    /**
     * @return array<string, string>
     */
    private static function split(string $options): array
    {
        $given = [];

        foreach (preg_split('/(?<!\\\\);/', $options) ?: [] as $part) {
            [$key, $value] = explode('=', $part, 2) + [1 => ''];
            $given[$key] = stripslashes($value);
        }

        return $given;
    }

    private function isObfs(): bool
    {
        return in_array($this->name, ['obfs', 'obfs-local', 'obfs-server', 'simple-obfs'], true);
    }

    /**
     * @return array{string, string}|null
     */
    private function obfsLocal(): ?array
    {
        $options = $this->clash()[1] ?? null;

        if ($options === null) {
            return null;
        }

        $written = self::join(['obfs' => $options['mode'], 'obfs-host' => $options['host'] ?? '']);

        return ['obfs-local', is_string($this->options) ? $this->options : $written];
    }

    /**
     * @return array<string, string>
     */
    private function obfs(): array
    {
        $given = $this->given();

        return array_filter(['mode' => $given['obfs'] ?? '', 'host' => $given['obfs-host'] ?? '']);
    }

    /**
     * @return array<string, bool|string>
     */
    private function v2ray(): array
    {
        $given = $this->given();

        return array_filter([
            'mode' => $given['mode'] ?? '',
            'tls' => isset($given['tls']),
            'host' => $given['host'] ?? '',
            'path' => $given['path'] ?? '',
        ]) + (($given['mux'] ?? '') === '0' ? ['mux' => false] : []);
    }

    private function hasCertificate(): bool
    {
        $given = is_array($this->options) ? array_filter($this->options) : $this->given();

        return isset($given['cert']) || isset($given['certRaw']);
    }

    /**
     * @return array<string, string>
     */
    private function given(): array
    {
        return self::split(is_string($this->options) ? $this->options : '');
    }
}
