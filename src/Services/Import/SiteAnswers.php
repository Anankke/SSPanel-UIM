<?php

declare(strict_types=1);

namespace App\Services\Import;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use function array_values;
use function explode;
use function is_array;
use function json_decode;
use function mb_substr;
use function preg_match;
use function rawurlencode;
use function str_contains;
use function str_replace;
use function yaml_parse;

/**
 * What a site tells the back ends and the clients of the old one.
 */
final readonly class SiteAnswers
{
    public const CLASH = 'meta';
    public const SURGE = 'surge';
    public const SURFBOARD = 'surfboard';
    public const QUANTUMULT_X = 'quantumult%20x';

    /**
     * @param string $name for the reader
     * @param ClientInterface $http has the address of the site as base_uri, and http_errors off
     * @param string $api_host the Host that the back ends use, '' for the one of the address
     */
    public function __construct(
        public string $name,
        private ClientInterface $http,
        #[SensitiveParameter]
        private string $server_token,
        private string $api_host = '',
    ) {
    }

    /**
     * Whether it is one of ours. The old site has no such page.
     *
     * @throws ImportRefused
     */
    public function isNew(): bool
    {
        return isset(((array) json_decode((string) $this->get('/healthz', [])->getBody(), true))['status']);
    }

    /**
     * @param string $asked_as protocol:number, without the protocol for a back end that does not say it
     *
     * @return array<string, mixed>|string a string says why there is no answer
     *
     * @throws ImportRefused when the site refuses all back ends
     */
    public function listener(OldNode $node, string $asked_as): array|string
    {
        return $this->ask($node->protocol === 'v2node' ? '/api/v2/server/config' : '/api/v1/server/UniProxy/config', $asked_as);
    }

    /**
     * @return list<array<string, mixed>>|string
     *
     * @throws ImportRefused
     */
    public function users(OldNode $node): array|string
    {
        $answer = $this->ask('/api/v1/server/UniProxy/user', $node->key());

        return is_array($answer) ? array_values($answer['users'] ?? []) : $answer;
    }

    /**
     * @param string $path as OldSite::subscribePath() gives it
     * @param string $flag of the client, as V2Board knows it
     */
    public function subscription(string $path, #[SensitiveParameter] string $token, string $flag): PromiseInterface
    {
        $token = rawurlencode($token);
        $address = str_contains($path, '{token}') ? str_replace('{token}', $token, $path) . '?' : $path . '?token=' . $token . '&';

        return $this->http->requestAsync('GET', $address . 'flag=' . rawurlencode($flag))
            ->then(static function (ResponseInterface $response) use ($flag): array|string {
                $body = (string) $response->getBody();
                $proxies = match (true) {
                    $response->getStatusCode() !== 200 => null,
                    $flag === self::CLASH => preg_match('/^proxies:/m', $body) === 1 ? array_values((array) yaml_parse($body)['proxies']) : null,
                    $flag === self::QUANTUMULT_X => ProxyLines::ofQuantumultX($body),
                    default => ProxyLines::ofSurge($body),
                };

                return $proxies ?? self::explain($response, $body);
            });
    }

    /**
     * @return array<string, mixed>|string
     *
     * @throws ImportRefused
     */
    private function ask(string $path, string $asked_as): array|string
    {
        [$type, $number] = explode(':', $asked_as, 2);
        $response = $this->get($path, ['token' => $this->server_token, 'node_id' => $number] + ($type === '' ? [] : ['node_type' => $type]));
        $body = (string) $response->getBody();
        $answer = json_decode($body, true);

        if ($response->getStatusCode() === 401 || str_contains($body, 'token is error')) {
            throw new ImportRefused(
                $this->name . '不认旧站的 server_token。请在新站的 config/.config.php 里把它填进 muKey，把后端现在写的面板地址填进 webAPIUrl'
            );
        }

        return $response->getStatusCode() === 200 && is_array($answer) && ($answer['status'] ?? '') !== 'fail'
            ? $answer
            : self::explain($response, $body);
    }

    /**
     * @param array<string, string> $query
     *
     * @throws ImportRefused
     */
    private function get(string $path, #[SensitiveParameter] array $query): ResponseInterface
    {
        try {
            return $this->http->request('GET', $path, [
                'query' => $query,
                'headers' => $this->api_host === '' ? [] : ['Host' => $this->api_host],
            ]);
        } catch (GuzzleException $e) {
            throw new ImportRefused('连不上' . $this->name . '：' . $e->getMessage());
        }
    }

    private static function explain(ResponseInterface $response, string $body): string
    {
        return 'HTTP ' . $response->getStatusCode() . ' ' . mb_substr($body, 0, 100);
    }
}
