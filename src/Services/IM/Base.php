<?php

declare(strict_types=1);

namespace App\Services\IM;

use function mb_scrub;

abstract class Base
{
    protected const array TIMEOUTS = ['connect_timeout' => 10, 'timeout' => 30];

    public function send(string $to, string $msg): void
    {
        $this->deliver($to, [new Span(mb_scrub($msg, 'UTF-8'))]);
    }

    public function sendHtml(string $to, string $html): void
    {
        $this->deliver($to, HtmlReader::read($html));
    }

    /**
     * @param list<Span> $spans
     */
    abstract protected function deliver(string $to, array $spans): void;
}
