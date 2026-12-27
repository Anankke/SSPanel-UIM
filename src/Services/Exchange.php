<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\TransferException;
use RedisException;
use Throwable;
use function array_change_key_case;
use function array_column;
use function array_filter;
use function array_map;
use function is_array;
use function is_numeric;
use function json_decode;
use function json_encode;
use function round;
use function strtolower;
use function strtoupper;
use function trim;
use const CASE_UPPER;

final class Exchange
{
    private const int FRESH_FOR = 3600;
    private const int RETRY_AFTER = 300;
    // 两个来源都取不到时，旧表最多用三天：2021 年底以来人民币对美元、欧元、日元、英镑、港元三天内的变动最大 3.6%，七天到 6.4%
    private const int KEPT_FOR = 86400 * 3;

    public function __construct(private readonly ClientInterface $client = new Client())
    {
    }

    /**
     * 站长可能写成小写，或者多打了空格
     */
    public static function currency(string $code): string
    {
        return strtoupper(trim($code));
    }

    /**
     * 取不到汇率表时说不准，当作有
     */
    public function knows(string $currency): bool
    {
        try {
            $this->getExchangeRate('CNY', $currency);
        } catch (DomainException) {
            return false;
        } catch (Throwable) {
            return true;
        }

        return true;
    }

    /**
     * @throws DomainException
     * @throws GuzzleException
     * @throws RedisException
     */
    public function exchange(float $amount, string $from, string $to): float
    {
        return round($amount * $this->getExchangeRate($from, $to), 2);
    }

    /**
     * @throws DomainException 汇率表里没有目标货币
     * @throws GuzzleException
     * @throws RedisException
     */
    public function getExchangeRate(string $from, string $to): float
    {
        return $this->rates($from)[$to] ?? throw new DomainException(
            '汇率表里没有货币「' . $to . '」，请站长在后台「财务设置」里把网关货币改成大写的三位货币代码，例如 USD'
        );
    }

    /**
     * @return array<string, float> 1 个 $from 换多少，按货币代码
     *
     * @throws GuzzleException
     * @throws RedisException
     */
    private function rates(string $from): array
    {
        $redis = (new Cache())->initRedis();
        $kept = json_decode((string) $redis->get('exchange_rates:' . $from), true);

        if (is_array($kept) && $redis->exists('exchange_rates_fresh:' . $from)) {
            return $kept;
        }

        try {
            $rates = $this->fetch($from);
        } catch (GuzzleException $e) {
            if (! is_array($kept)) {
                throw $e;
            }

            $redis->setex('exchange_rates_fresh:' . $from, self::RETRY_AFTER, '1');

            return $kept;
        }

        $redis->setex('exchange_rates:' . $from, self::KEPT_FOR, json_encode($rates));
        $redis->setex('exchange_rates_fresh:' . $from, self::FRESH_FOR, '1');

        return $rates;
    }

    /**
     * @return array<string, float>
     *
     * @throws GuzzleException
     */
    private function fetch(string $from): array
    {
        try {
            $rows = $this->read('https://api.frankfurter.dev/v2/rates?base=' . $from);

            return self::checked(array_column($rows, 'rate', 'quote'));
        } catch (GuzzleException) {
            $base = strtolower($from);
            $table = $this->read('https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/' . $base . '.min.json');

            return self::checked(array_change_key_case((array) ($table[$base] ?? []), CASE_UPPER));
        }
    }

    /**
     * @return array<mixed>
     *
     * @throws GuzzleException
     */
    private function read(string $url): array
    {
        $response = $this->client->request('GET', $url, ['connect_timeout' => 3, 'timeout' => 5]);

        return (array) json_decode($response->getBody()->getContents(), true);
    }

    /**
     * @param array<mixed> $rates
     *
     * @return array<string, float>
     *
     * @throws TransferException 不是一张汇率表
     */
    private static function checked(array $rates): array
    {
        $rates = array_map(floatval(...), array_filter($rates, static fn (mixed $rate): bool => is_numeric($rate) && $rate > 0));

        return isset($rates['USD'], $rates['EUR']) ? $rates : throw new TransferException('No exchange rates in the answer');
    }
}
