<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\Link;
use App\Models\Node;
use App\Models\SubscribeLog;
use App\Models\User;
use App\Services\Node\NodeService;
use App\Services\Subscribe\Base;
use App\Services\Subscribe\Clash;
use App\Services\Subscribe\Hysteria2;
use App\Services\Subscribe\Json;
use App\Services\Subscribe\Links;
use App\Services\Subscribe\Loon;
use App\Services\Subscribe\Only;
use App\Services\Subscribe\QuantumultX;
use App\Services\Subscribe\SingBox;
use App\Services\Subscribe\SIP002;
use App\Services\Subscribe\SIP008;
use App\Services\Subscribe\SS;
use App\Services\Subscribe\Stash;
use App\Services\Subscribe\Surfboard;
use App\Services\Subscribe\Surge;
use App\Services\Subscribe\Trojan;
use App\Services\Subscribe\V2Ray;
use App\Services\Subscribe\V2RayJson;
use App\Utils\ResponseHelper;
use App\Utils\Tools;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Collection;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use RedisException;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Telegram\Bot\Exceptions\TelegramSDKException;
use voku\helper\AntiXSS;
use function in_array;
use function is_string;
use function mb_substr;
use function preg_match;
use function rawurlencode;
use function strtotime;
use const JSON_UNESCAPED_UNICODE;

final class Subscribe
{
    private const FORMATS = [
        'json' => Json::class,
        'clash' => Clash::class,
        'sip008' => SIP008::class,
        'singbox' => SingBox::class,
        'v2rayjson' => V2RayJson::class,
        'sip002' => SIP002::class,
        'ss' => SS::class,
        'v2ray' => V2Ray::class,
        'trojan' => Trojan::class,
        'hysteria2' => Hysteria2::class,
        'links' => Links::class,
        'surge' => Surge::class,
        'surfboard' => Surfboard::class,
        'quantumultx' => QuantumultX::class,
        'loon' => Loon::class,
    ];
    private const CACHE_CONTROL = 'private, no-store';

    public static function getUniversalSubLink($user): string
    {
        return $_ENV['subUrl'] . '/sub/' . self::token($user);
    }

    /**
     * The link that gives every client the format it reads.
     */
    public static function getClientLink(User $user): string
    {
        return Config::obtain('enable_v2board_api')
            ? $_ENV['subUrl'] . '/api/v1/client/subscribe?token=' . self::token($user)
            : self::getUniversalSubLink($user);
    }

    public static function token(User $user): string
    {
        $link = (new Link())->where('userid', $user->id)->first();

        if ($link === null) {
            $link = new Link();
            $link->userid = $user->id;
            $link->token = Tools::genSubToken();
            $link->save();
        }

        return $link->token;
    }

    public static function getUserNodes($user): Collection
    {
        return NodeService::nodesOf($user)->orderBy('display_order')->orderBy('name')->get();
    }

    public static function getContent($user, string $type): string
    {
        return self::getClient($type)->getContent($user);
    }

    /**
     * @param Collection<int, Node>|null $nodes
     */
    public static function getClient(string $type, ?Collection $nodes = null, ?Only $only = null): Base
    {
        return new (self::formats()[$type] ?? Json::class)($nodes, $only);
    }

    /**
     * The client is known by what it adds to the link as flag, or by its User-Agent.
     */
    public static function formatFor(ServerRequest $request): string
    {
        $flag = $request->getParam('flag');
        $client = is_string($flag) && $flag !== '' ? $flag : $request->getHeaderLine('User-Agent');

        return match (1) {
            preg_match('/surfboard/i', $client) => 'surfboard',
            preg_match('/\bsurge\b/i', $client) => 'surge',
            preg_match('/quantumult(%20|[ -])x/i', $client) => 'quantumultx',
            preg_match('/\bloon\b/i', $client) => 'loon',
            preg_match('/sing-?box|hiddify|\bsf[aimt]\b/i', $client) => 'singbox',
            preg_match('/stash/i', $client) => isset(self::formats()['stash']) ? 'stash' : 'clash',
            preg_match('/clash|meta|mihomo|verge|nyanpasu/i', $client) => 'clash',
            default => 'links',
        };
    }

    /**
     * Answers a subscription link: who the token belongs to, rate limits, the content, its headers and the log.
     *
     * @throws ClientExceptionInterface
     * @throws GuzzleException
     * @throws RedisException
     * @throws TelegramSDKException
     */
    public static function respond(
        ServerRequest $request,
        Response $response,
        string $token,
        string $format
    ): ResponseInterface {
        if (! isset(self::formats()[$format])) {
            return self::refuse($response);
        }

        $antiXss = new AntiXSS();
        $token = $antiXss->xss_clean($token);

        $wait = Config::obtain('enable_rate_limit')
            ? (new RateLimit())->secondsToNextUpdate($request->getServerParam('REMOTE_ADDR'), $token)
            : 0;

        if ($wait > 0) {
            // sing-box shows its user this text as it is.
            return $response->withStatus(429)
                ->withHeader('Retry-After', (string) $wait)
                ->withHeader('Cache-Control', self::CACHE_CONTROL)
                ->withJson(['ret' => 0, 'msg' => '订阅更新得太频繁，请 ' . $wait . ' 秒后再试'], null, JSON_UNESCAPED_UNICODE);
        }

        $link = (new Link())->where('token', $token)->first();

        if ($link === null || ! $link->isValid()) {
            return self::refuse($response);
        }

        $user = $link->user();
        $only = Only::of($request->getQueryParam('only'));
        $nodes = $only->isAll() ? null : $only->nodes(self::getUserNodes($user));
        $content = $nodes?->isEmpty() ? '' : self::getClient($format, $nodes, $only)->getContent($user);

        if (! $only->isAll() && $content === '') {
            // With another status a client would replace the nodes it has.
            return self::withUsage($response, $user)->withStatus(404)
                ->withHeader('Cache-Control', self::CACHE_CONTROL)
                ->withJson(['ret' => 0, 'msg' => '没有符合条件的节点，请到用户中心重新选'], null, JSON_UNESCAPED_UNICODE);
        }

        if (Config::obtain('subscribe_log')) {
            (new SubscribeLog())->add(
                $user,
                $format,
                mb_substr($antiXss->xss_clean(mb_substr($request->getHeaderLine('User-Agent'), 0, 1024)), 0, 1024)
            );
        }

        if (in_array($format, ['clash', 'stash', 'surge', 'surfboard'], true)) {
            $response = $response->withHeader(
                'Content-Disposition',
                "attachment; filename*=UTF-8''" . rawurlencode((string) Config::obtain('appName')) . (in_array($format, ['clash', 'stash'], true) ? '' : '.conf')
            );
        }

        if (in_array($format, ['clash', 'stash'], true)) {
            $response = $response->withHeader('Profile-Update-Interval', (string) Config::obtain('subscribe_update_interval'))
                ->withHeader('Profile-Web-Page-Url', $_ENV['baseUrl']);
        }

        return self::withUsage($response, $user)->withHeader('Content-Type', match ($format) {
            'clash', 'stash' => 'application/yaml',
            'json', 'sip008', 'singbox', 'v2rayjson' => 'application/json',
            default => 'text/plain',
        })->withHeader('Cache-Control', self::CACHE_CONTROL)->write($content);
    }

    public static function refuse(Response $response): ResponseInterface
    {
        return ResponseHelper::error($response->withHeader('Cache-Control', self::CACHE_CONTROL), '订阅链接无效');
    }

    private static function withUsage(Response $response, User $user): Response
    {
        return $response->withHeader(
            'Subscription-Userinfo',
            ' upload=' . $user->u
            . '; download=' . $user->d
            . '; total=' . $user->transfer_enable
            . '; expire=' . strtotime($user->class_expire)
        );
    }

    /**
     * @return array<string, class-string<Base>>
     */
    private static function formats(): array
    {
        return self::FORMATS + (AppProfile::has('Stash_Config') ? ['stash' => Stash::class] : []) + Extension::get()->subscribeFormats();
    }
}
