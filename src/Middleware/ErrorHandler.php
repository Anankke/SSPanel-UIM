<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\Auth as AuthService;
use App\Services\View;
use App\Utils\Cookie;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\CallableResolver;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Handlers\ErrorHandler as SlimErrorHandler;
use Throwable;
use function error_log;
use function preg_replace;
use function Sentry\captureException;
use function str_replace;
use function str_starts_with;
use function time;
use const PHP_EOL;

final class ErrorHandler implements MiddlewareInterface
{
    /**
     * @throws Exception
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $user = AuthService::getUser();
        $path = $request->getUri()->getPath();

        if (str_contains($path, '/admin') && ! $user->is_admin) {
            $response_factory = AppFactory::determineResponseFactory();
            $response = $response_factory->createResponse(302);

            if ($user->isLogin) {
                return $response->withHeader('Location', '/user');
            }

            if ($request->getMethod() === 'GET' && str_starts_with($path, '/admin')) {
                Cookie::set(['redir' => $request->getRequestTarget()], time() + 3600);
            }

            return $response->withHeader('Location', '/auth/login');
        }

        try {
            $response = $handler->handle($request);
        } catch (HttpNotFoundException | HttpMethodNotAllowedException $e) {
            // 404 or 405 thrown by router
            $code = $e->getCode();
            $response_factory = AppFactory::determineResponseFactory();
            $response = $response_factory->createResponse($code);
            $smarty = View::getSmarty();
            $response->getBody()->write($smarty->fetch("{$code}.tpl"));
            $response = $response->withStatus($code);
        } catch (Throwable $e) {
            self::log($request, $e);
            $response_factory = AppFactory::determineResponseFactory();

            if ($_ENV['sentry_dsn'] !== '') {
                captureException($e);
            }

            if ($_ENV['debug']) {
                $callable_resolver = new CallableResolver(null);
                $error_handler = new SlimErrorHandler($callable_resolver, $response_factory);
                $response = $error_handler($request, $e, true, true, false);
            } else {
                $response = $response_factory->createResponse(500);
                $smarty = View::getSmarty();
                $response->getBody()->write($smarty->fetch('500.tpl'));
            }
        }

        return $response;
    }

    private static function log(ServerRequestInterface $request, Throwable $e): void
    {
        $entry = '500 ' . $request->getMethod() . ' ' . self::withoutSecrets($request->getUri()->getPath());

        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $entry .= PHP_EOL . $cause::class . ': ' . self::withoutSecrets($cause->getMessage())
                . ' in ' . $cause->getFile() . ':' . $cause->getLine();

            // Not getTraceAsString(): depending on php.ini it shows the arguments, passwords among them.
            foreach ($cause->getTrace() as $number => $frame) {
                $entry .= PHP_EOL . '#' . $number . ' ' . ($frame['file'] ?? '[internal]') . ':' . ($frame['line'] ?? 0)
                    . ' ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'] . '()';
            }
        }

        // It stops at a NUL, and the names of anonymous classes have one.
        error_log(str_replace("\0", ' ', $entry));
    }

    /**
     * Without the tokens in addresses, those of users and that of the Telegram bot, and without the queries of
     * QueryException, which have the values filled in.
     */
    private static function withoutSecrets(string $text): string
    {
        return (string) preg_replace(
            ['~, SQL: .*~s', '~/(link|sub|token)/[^/\s]+~', '~/[\w:-]{32,}(?![\w.:-])~'],
            [')', '/$1/***', '/***'],
            $text
        );
    }
}
