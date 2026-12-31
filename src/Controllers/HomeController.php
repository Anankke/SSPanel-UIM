<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\AssetVersion;
use App\Services\Auth;
use App\Services\SiteImage;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Smarty\Exception as SmartyException;
use function array_map;
use function in_array;
use function parse_url;
use function strtolower;
use const PHP_URL_HOST;
use const PHP_URL_PATH;

final class HomeController extends BaseController
{
    /**
     * @throws SmartyException
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write($this->view()->fetch('index.tpl'));
    }

    /**
     * @throws SmartyException
     */
    public function tos(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write($this->view()->fetch('tos.tpl'));
    }

    /**
     * @throws SmartyException
     */
    public function staff(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $user = Auth::getUser();

        if (! $user->isLogin) {
            return $response->withStatus(404)->write($this->view()->fetch('404.tpl'));
        }

        return $response->write($this->view()->fetch('staff.tpl'));
    }

    public function icon(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $icon = SiteImage::icon();

        if (self::leadsTo($icon, $request->getUri())) {
            $icon = AssetVersion::address(SiteImage::CORE_ICON);
        }

        return $response->withRedirect($icon)->withHeader('Cache-Control', 'public, max-age=86400');
    }

    /**
     * @throws SmartyException
     */
    public function notFound(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write($this->view()->fetch('404.tpl'));
    }

    /**
     * @throws SmartyException
     */
    public function methodNotAllowed(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write($this->view()->fetch('405.tpl'));
    }

    /**
     * @throws SmartyException
     */
    public function internalServerError(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write($this->view()->fetch('500.tpl'));
    }

    // Only the host: behind a proxy the panel sees another port and scheme than the browser.
    private static function leadsTo(string $address, UriInterface $here): bool
    {
        $host = parse_url($address, PHP_URL_HOST);
        $own = [$here->getHost(), parse_url($_ENV['baseUrl'], PHP_URL_HOST)];

        return parse_url($address, PHP_URL_PATH) === $here->getPath()
            && ($host === null || in_array(strtolower((string) $host), array_map(static fn ($name): string => strtolower((string) $name), $own), true));
    }
}
