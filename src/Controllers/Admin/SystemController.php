<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Services\AppProfile;
use App\Services\Health;
use App\Services\Migrations;
use App\Services\Release;
use Exception;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_keys;
use function array_map;
use function explode;
use function getenv;
use function is_dir;
use function realpath;
use function trim;
use function version_compare;
use const BASE_PATH;
use const PHP_EOL;
use const VERSION;

final class SystemController extends BaseController
{
    /**
     * 后台系统状态页面
     *
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('version', VERSION)
                ->assign('db_version', (new Migrations())->version())
                ->assign('checks', Health::checks())
                ->assign('own_templates', array_keys((new AppProfile())->differences()))
                ->fetch('admin/system.tpl')
        );
    }

    /**
     * 本站的订阅模板和默认模板的差别
     *
     * @throws Exception
     */
    public function template(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $differences = array_map(
            static fn (string $difference): array => array_map(static fn (string $line): array => [
                'text' => $line,
                'color' => match ($line[0] ?? '') {
                    '+' => 'text-green',
                    '-' => 'text-red',
                    default => '',
                },
            ], explode(PHP_EOL, trim($difference))),
            (new AppProfile())->differences()
        );

        return $response->write(
            $this->view()
                ->assign('differences', $differences)
                ->fetch('admin/template.tpl')
        );
    }

    /**
     * 检查版本更新
     */
    public function checkUpdate(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            $latest_version = (new Release())->getLatestVersion();
        } catch (RuntimeException $e) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $e->getMessage(),
            ]);
        }

        return $response->withJson([
            'ret' => 1,
            'is_upto_date' => version_compare($latest_version, VERSION, '<='),
            'latest_version' => $latest_version,
            'command' => self::upgradeCommand(),
        ]);
    }

    /**
     * 检查证书到期时间
     */
    public function checkCertificate(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->withJson(Health::certificate());
    }

    /**
     * @return string '' if the files came without git, then they have to be downloaded
     */
    private static function upgradeCommand(): string
    {
        // Every Docker site has one of the two in its .env.
        if (getenv('SSPANEL_BASE_URL') !== false || getenv('SSPANEL_BASE_URL_FILE') !== false) {
            return 'docker compose pull && docker compose up -d';
        }

        return is_dir(BASE_PATH . '/.git') ? 'cd ' . realpath(BASE_PATH) . ' && ./update.sh' : '';
    }
}
