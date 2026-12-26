<?php

declare(strict_types=1);

namespace App\Services;

use Exception;
use Sentry\Event;
use function date_default_timezone_set;
use function http_response_code;
use function microtime;
use function preg_replace;
use function Sentry\init;
use const PHP_EOL;

final class Boot
{
    public static function setTime(): void
    {
        date_default_timezone_set($_ENV['timeZone']);
        View::$beginTime = microtime(true);
    }

    public static function bootDb(): void
    {
        try {
            DB::init();
        } catch (Exception $e) {
            http_response_code(503);
            echo 'Database Error';

            if ($_ENV['debug']) {
                echo PHP_EOL . 'Reason: ' . $e->getMessage();
            }

            exit(1);
        }
    }

    public static function bootSentry(): void
    {
        if ($_ENV['sentry_dsn'] !== '') {
            init(self::sentryOptions());
        }
    }

    public static function sentryOptions(): array
    {
        return [
            'dsn' => $_ENV['sentry_dsn'],
            'max_request_body_size' => 'none',
            'before_send' => self::trimRequest(...),
        ];
    }

    private static function trimRequest(Event $event): Event
    {
        $request = $event->getRequest();
        unset($request['query_string'], $request['cookies'], $request['headers']);

        if (isset($request['url'])) {
            $request['url'] = preg_replace(
                ['~[?#].*~s', '~/(sub|password/token)/[^/]+~'],
                ['', '/$1/***'],
                $request['url']
            );
        }

        return $event->setRequest($request);
    }
}
