<?php

declare(strict_types=1);

namespace App\Services\Mail;

abstract class Base
{
    // In seconds. The mail queue holds a row lock and a web page waits this long.
    protected const CONNECT_TIMEOUT = 5;
    protected const TIMEOUT = 20;
    protected const HTTP_OPTIONS = ['connect_timeout' => self::CONNECT_TIMEOUT, 'timeout' => self::TIMEOUT];

    abstract public function send($to, $subject, $body): void;
}
