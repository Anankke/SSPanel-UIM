<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use RedisException;
use function json_decode;
use function round;

final class Exchange
{
    public function __construct(private readonly ClientInterface $client = new Client())
    {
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
        $redis = (new Cache())->initRedis();
        $rate = $redis->get('exchange_rate:' . $from . '_' . $to);

        if (! $rate) {
            $response = $this->client->request('GET', 'https://cdn.moneyconvert.net/api/latest.json');
            $data = json_decode($response->getBody()->getContents(), true);

            if (isset($data['rates'][$from]) && ! isset($data['rates'][$to])) {
                throw new DomainException(
                    '汇率表里没有货币「' . $to . '」，请站长在后台「财务设置」里把网关货币改成大写的三位货币代码，例如 USD'
                );
            }

            $rate = $data['rates'][$to] / $data['rates'][$from];
            $redis->setex('exchange_rate:' . $from . '_' . $to, 3600, $rate);
        }

        return (float) $rate;
    }
}
