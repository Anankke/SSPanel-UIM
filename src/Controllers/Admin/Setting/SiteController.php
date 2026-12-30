<?php

declare(strict_types=1);

namespace App\Controllers\Admin\Setting;

use App\Controllers\BaseController;
use App\Models\Config;
use App\Services\SiteImage;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Smarty\Exception;
use function array_combine;
use function array_filter;
use function array_key_exists;
use function array_values;
use function basename;
use function filter_var;
use function glob;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function preg_split;
use function trim;
use const BASE_PATH;
use const FILTER_VALIDATE_INT;

/**
 * Every setting of the classes below gets its field from what settings.json says about it.
 *
 * @phpstan-import-type Setting from Config
 */
final class SiteController extends BaseController
{
    private const TABS = [
        'site' => '站点',
        'account' => '账户',
        'node' => '节点',
        'limit' => '请求限制',
        'template' => '订阅',
        'download' => '客户端下载',
    ];

    /**
     * @param array<string, string> $args
     *
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $fields = [];

        foreach (self::settings() as $item => $setting) {
            $fields[$setting['class']][$item] = [
                'label' => $setting['mark'],
                'type' => $setting['type'],
                'options' => self::options($setting),
                'value' => self::toField(Config::obtain($item)),
            ];
        }

        $view = $this->view();
        $view->assign(['tabs' => self::TABS, 'fields' => $fields]);

        return $response->write((string) $view->fetch('admin/setting/site.tpl'));
    }

    /**
     * @param array<string, string> $args
     */
    public function save(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $values = [];

        foreach (self::settings() as $item => $setting) {
            $value = trim((string) $request->getParsedBodyParam($item));
            $options = self::options($setting);

            if ($options !== [] && ! array_key_exists($value, $options)
                || $setting['type'] === 'int' && filter_var($value, FILTER_VALIDATE_INT) === false
                || in_array($item, ['site_logo', 'site_icon']) && $value !== '' && ! SiteImage::isAddress($value)
            ) {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => '「' . $setting['mark'] . '」填写有误',
                ]);
            }

            $values[$item] = $setting['type'] === 'array'
                ? array_values(array_filter(preg_split('/\s+/', $value) ?: [], static fn (string $line): bool => $line !== ''))
                : $value;
        }

        foreach ($values as $item => $value) {
            if (! Config::set($item, $value)) {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => '保存 ' . $item . ' 时出错',
                ]);
            }
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '保存成功',
        ]);
    }

    /**
     * @param bool|int|array<mixed>|string $value
     */
    private static function toField(bool|int|array|string $value): string
    {
        return is_array($value) ? implode("\n", $value) : (string) (is_bool($value) ? (int) $value : $value);
    }

    /**
     * @return array<string, Setting>
     */
    private static function settings(): array
    {
        return array_filter(
            Config::shipped(),
            static fn (array $setting): bool => array_key_exists($setting['class'], self::TABS)
        );
    }

    /**
     * @param Setting $setting
     *
     * @return array<int|string, string> labels by value, empty if any value will do
     */
    private static function options(array $setting): array
    {
        return match ($setting['item']) {
            'theme' => self::names(BASE_PATH . '/resources/views/*', BASE_PATH . '/local/views/*'),
            'locale' => self::names(BASE_PATH . '/resources/locale/*.php'),
            'notify_limit_mode' => ['' => '不提醒', 'per' => '按剩余百分比', 'mb' => '按剩余流量（MB）'],
            'mail_filter' => [0 => '不限制', 1 => '只允许名单里的', 2 => '不允许名单里的'],
            'dns_select' => self::same('mine_853', 'mine_443', 'google', 'cloudflare', 'opendns', 'alidns'),
            'dns_type_853' => self::same('tls', 'quic'),
            'dns_type_443' => self::same('https', 'h3'),
            default => $setting['type'] === 'bool' ? [1 => '开启', 0 => '关闭'] : [],
        };
    }

    /**
     * @return array<string, string>
     */
    private static function names(string ...$patterns): array
    {
        $names = [];

        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $path) {
                $names[] = basename($path, '.php');
            }
        }

        return self::same(...$names);
    }

    /**
     * @return array<string, string>
     */
    private static function same(string ...$values): array
    {
        return array_combine($values, $values);
    }
}
