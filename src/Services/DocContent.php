<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\Docs;
use App\Models\User;
use function array_map;
use function base64_encode;
use function htmlspecialchars;
use function preg_replace;
use function rtrim;
use function strtotime;
use function strtr;
use function time;
use function urlencode;

/**
 * A document as one user sees it, with the variables and the marks that V2Board has for its articles.
 */
final class DocContent
{
    // A part that is not closed ends with the document, so that it never shows what was to be hidden.
    private const FOR_SUBSCRIBERS = '/<!--\s*access start\s*-->.*?(?:<!--\s*access end\s*-->|\z)/s';
    private const REFUSAL = '<div class="v2board-no-access">您必须拥有有效的订阅才可以查看该区域的内容</div>';

    public static function for(User $user, Docs $doc): string
    {
        $subscribes = $user->class > 0 && strtotime($user->class_expire) > time();
        $content = $subscribes ? $doc->content : (string) preg_replace(self::FOR_SUBSCRIBERS, self::REFUSAL, $doc->content);
        $link = Subscribe::getClientLink($user);
        /** @var string $site */
        $site = Config::obtain('appName');

        return strtr($content, array_map(htmlspecialchars(...), [
            '{{siteName}}' => $site,
            '{{subscribeUrl}}' => $link,
            '{{urlEncodeSubscribeUrl}}' => urlencode($link),
            '{{safeBase64SubscribeUrl}}' => rtrim(strtr(base64_encode($link), '+/', '-_'), '='),
            '{{subscribeToken}}' => Subscribe::token($user),
        ]));
    }
}
