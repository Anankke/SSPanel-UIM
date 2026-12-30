<?php

declare(strict_types=1);

namespace App\Services\Mail;

abstract class Base
{
    // In seconds. The mail queue holds a row lock and a web page waits this long.
    protected static int $connect_timeout = 5;
    protected static int $timeout = 20;

    abstract public function send($to, $subject, $body): void;

    protected static function httpOptions(): array
    {
        return ['connect_timeout' => self::$connect_timeout, 'timeout' => self::$timeout];
    }
}
