<?php

declare(strict_types=1);

namespace App\Services\Import;

use Illuminate\Support\Collection;
use stdClass;
use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function in_array;
use function is_array;
use function is_scalar;
use function json_decode;
use function rtrim;
use function str_starts_with;
use function strtolower;
use function strtoupper;
use function trim;

/**
 * The payment methods of the old site as the gateways here. It may have the same one several times, here there is one of each.
 */
final class V2boardPayments
{
    private const CHANNELS = [
        'alipay' => 'epay_alipay',
        'wxpay' => 'epay_wechat',
        'qqpay' => 'epay_qq',
        'usdt' => 'epay_usdt',
        'epusdt' => 'epay_usdt',
    ];
    private const F2F = '支付宝当面付';
    private const EPAY = '易支付';
    private const STRIPE = 'Stripe';

    /**
     * @var array<string, array<string, string>> by the name of the gateway
     */
    private array $gateways = [];

    private int $left = 0;

    /**
     * @param Collection<int, stdClass> $rows of v2_payment
     */
    public function __construct(Collection $rows)
    {
        foreach ($rows->sortBy([['enable', 'desc'], ['sort', 'asc'], ['id', 'asc']]) as $row) {
            $config = json_decode((string) $row->config, true);
            $config = array_map(
                static fn (mixed $value): string => trim((string) $value),
                array_filter(is_array($config) ? $config : [], is_scalar(...))
            );
            $gateway = self::gateway(strtolower((string) $row->payment));
            $account = self::account($gateway, $config);
            $known = $this->gateways[$gateway] ?? $account;

            if ($gateway === null || in_array('', $account, true) || array_intersect_key($known, $account) !== $account) {
                $this->left++;
                continue;
            }

            $channel = $gateway === self::EPAY ? self::CHANNELS[strtolower($config['type'] ?? '')] ?? null : null;
            $this->gateways[$gateway] = $channel === null ? $known : [$channel => '1'] + $known + array_fill_keys(self::CHANNELS, '0');
        }
    }

    /**
     * @return array<string, string>
     */
    public function settings(): array
    {
        return array_merge([], ...array_values($this->gateways));
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->gateways);
    }

    public function left(): int
    {
        return $this->left;
    }

    private static function gateway(string $type): ?string
    {
        return match (true) {
            $type === 'alipayf2f' => self::F2F,
            $type === 'epay', $type === 'epayqrcode' => self::EPAY,
            str_starts_with($type, 'stripe') => self::STRIPE,
            default => null,
        };
    }

    /**
     * @param array<string, string> $config
     *
     * @return array<string, string>
     */
    private static function account(?string $gateway, array $config): array
    {
        return match ($gateway) {
            self::F2F => [
                'f2f_pay_app_id' => $config['app_id'] ?? '',
                'f2f_pay_private_key' => $config['private_key'] ?? '',
                'f2f_pay_public_key' => $config['public_key'] ?? '',
            ],
            self::EPAY => [
                'epay_url' => rtrim($config['url'] ?? '', '/'),
                'epay_pid' => $config['pid'] ?? '',
                'epay_key' => $config['key'] ?? '',
                'epay_sign_type' => 'md5',
            ],
            self::STRIPE => [
                'stripe_api_key' => $config['stripe_sk_live'] ?? '',
                'stripe_currency' => strtoupper($config['currency'] ?? ''),
            ],
            default => [],
        };
    }
}
