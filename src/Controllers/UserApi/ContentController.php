<?php

declare(strict_types=1);

namespace App\Controllers\UserApi;

use App\Models\Ann;
use App\Models\Config;
use App\Models\Docs;
use App\Services\DocContent;
use Illuminate\Database\Eloquent\Builder;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function explode;
use function html_entity_decode;
use function max;
use function mb_strimwidth;
use function preg_replace;
use function strip_tags;
use function strtotime;
use function trim;

final class ContentController extends Base
{
    private const DOCS_CATEGORY = '使用文档';

    public function notices(ServerRequest $request, Response $response): ResponseInterface
    {
        $id = self::input($request, 'id');

        if ($id !== '') {
            $notice = Ann::query()->where('status', '>', 0)->find((int) $id);

            return self::answer($response, $notice === null ? throw new RequestRefused('公告不存在') : self::notice($notice));
        }

        $notices = Ann::query()->where('status', '>', 0);
        $total = $notices->count();
        $notices->orderBy('status', 'desc')->orderBy('sort')->orderBy('date', 'desc');
        $size = (int) self::input($request, 'pageSize');

        if ($size > 0) {
            $notices->forPage(max((int) self::input($request, 'current'), 1), $size);
        }

        return self::answer($response, $notices->get()->map(self::notice(...))->all(), ['total' => $total]);
    }

    public function knowledge(ServerRequest $request, Response $response): ResponseInterface
    {
        $id = self::input($request, 'id');
        $shown = Config::obtain('display_docs') &&
            ! (Config::obtain('display_docs_only_for_paid_user') && self::user($request)->class === 0);

        if ($id !== '') {
            $doc = $shown ? self::docs()->find((int) $id) : null;

            return self::answer($response, $doc === null
                ? throw new RequestRefused('文档不存在')
                : self::doc($doc) + ['body' => DocContent::for(self::user($request), $doc)]);
        }

        $query = self::docs();
        $query->orderBy('sort')->orderBy('id', 'desc');
        $docs = $shown ? $query->get()->map(self::doc(...))->all() : [];

        return self::answer($response, $docs === [] ? (object) [] : [self::DOCS_CATEGORY => $docs]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function notice(Ann $notice): array
    {
        $time = (int) strtotime($notice->date);

        return [
            'id' => (int) $notice->id,
            'title' => self::firstLine($notice->content),
            'content' => $notice->content,
            'show' => 1,
            'img_url' => null,
            'tags' => [],
            'created_at' => $time,
            'updated_at' => $time,
        ];
    }

    /**
     * Announcements have no title of their own.
     */
    private static function firstLine(string $html): string
    {
        $text = strip_tags((string) preg_replace('#<br\s*/?>|</(?:p|h[1-6]|div|li|tr)>#i', "\n", $html));

        foreach (explode("\n", html_entity_decode($text)) as $line) {
            if (trim($line) !== '') {
                return mb_strimwidth(trim($line), 0, 60, '…');
            }
        }

        return '公告';
    }

    /**
     * @return Builder<Docs>
     */
    private static function docs(): Builder
    {
        return Docs::query()->where('status', 1);
    }

    /**
     * @return array<string, mixed>
     */
    private static function doc(Docs $doc): array
    {
        return [
            'id' => (int) $doc->id,
            'category' => self::DOCS_CATEGORY,
            'title' => $doc->title,
            'updated_at' => (int) strtotime($doc->date),
        ];
    }
}
