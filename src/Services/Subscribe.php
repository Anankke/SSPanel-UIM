<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\Link;
use App\Models\SubscribeLog;
use App\Models\User;
use App\Services\Node\NodeService;
use App\Services\Subscribe\Base;
use App\Services\Subscribe\Clash;
use App\Services\Subscribe\Hysteria2;
use App\Services\Subscribe\Json;
use App\Services\Subscribe\Links;
use App\Services\Subscribe\QuantumultX;
use App\Services\Subscribe\SingBox;
use App\Services\Subscribe\SIP002;
use App\Services\Subscribe\SIP008;
use App\Services\Subscribe\SS;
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
    ];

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

    public static function getClient(string $type): Base
    {
        return new (self::formats()[$type] ?? Json::class)();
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
            preg_match('/sing-?box|hiddify|\bsf[aimt]\b/i', $client) => 'singbox',
            preg_match('/clash|meta|mihomo|verge|stash|nyanpasu/i', $client) => 'clash',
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
        $err_msg = '订阅链接无效';

        if (! isset(self::formats()[$format])) {
            return ResponseHelper::error($response, $err_msg);
        }

        $antiXss = new AntiXSS();
        $token = $antiXss->xss_clean($token);

        if (Config::obtain('enable_rate_limit') &&
            (! (new RateLimit())->checkRateLimit('sub_ip', $request->getServerParam('REMOTE_ADDR')) ||
            ! (new RateLimit())->checkRateLimit('sub_token', $token))
        ) {
            return ResponseHelper::error($response, $err_msg);
        }

        $link = (new Link())->where('token', $token)->first();

        if ($link === null || ! $link->isValid()) {
            return ResponseHelper::error($response, $err_msg);
        }

        $user = $link->user();
        $content = self::getContent($user, $format);

        if (Config::obtain('subscribe_log')) {
            (new SubscribeLog())->add(
                $user,
                $format,
                mb_substr($antiXss->xss_clean(mb_substr($request->getHeaderLine('User-Agent'), 0, 1024)), 0, 1024)
            );
        }

        if (in_array($format, ['clash', 'surge', 'surfboard'], true)) {
            $response = $response->withHeader(
                'Content-Disposition',
                "attachment; filename*=UTF-8''" . rawurlencode((string) Config::obtain('appName')) . ($format === 'clash' ? '' : '.conf')
            );
        }

        if ($format === 'clash') {
            $response = $response->withHeader('Profile-Update-Interval', (string) Config::obtain('subscribe_update_interval'))
                ->withHeader('Profile-Web-Page-Url', $_ENV['baseUrl']);
        }

        return $response->withHeader(
            'Subscription-Userinfo',
            ' upload=' . $user->u
            . '; download=' . $user->d
            . '; total=' . $user->transfer_enable
            . '; expire=' . strtotime($user->class_expire)
        )->withHeader('Content-Type', match ($format) {
            'clash' => 'application/yaml',
            'json', 'sip008', 'singbox', 'v2rayjson' => 'application/json',
            default => 'text/plain',
        })->write($content);
    }

    /**
     * @return array<string, class-string<Base>>
     */
    private static function formats(): array
    {
        return self::FORMATS + Extension::get()->subscribeFormats();
    }
}
