<?php

declare(strict_types=1);

namespace App\Services\Mail;

use PHPMailer\PHPMailer\SMTP;
use function ceil;
use function error_log;
use function is_resource;
use function max;
use function microtime;
use function min;
use function stream_set_timeout;

/**
 * Limits the whole conversation; PHPMailer's own timeouts start over at every command.
 */
final class SmtpConnection extends SMTP
{
    private float $deadline;
    private ?bool $accepted = null;

    public function __construct(int $seconds)
    {
        $this->deadline = microtime(true) + $seconds;
    }

    /**
     * Only the first address decides whether the mail counts as sent, the BCC after it does not.
     */
    public function recipient($address, $dsn = '')
    {
        if ($this->accepted === null) {
            return $this->accepted = parent::recipient($address, $dsn);
        }

        if ($this->accepted && ! parent::recipient($address, $dsn)) {
            error_log("BCC to {$address} refused: " . $this->getError()['detail']);
        }

        return $this->accepted;
    }

    protected function getSMTPConnection($host, $port = null, $timeout = 30, $options = [])
    {
        $connection = parent::getSMTPConnection($host, $port, max(1, min($timeout, $this->secondsLeft())), $options);
        $this->Timeout = $this->Timelimit = $this->secondsLeft();

        return $connection;
    }

    protected function sendCommand($command, $commandstring, $expect)
    {
        $this->Timeout = $this->Timelimit = $this->secondsLeft();

        if ($this->Timelimit === 0) {
            $this->setError("{$command} command not sent", 'out of time');

            return false;
        }

        return parent::sendCommand($command, $commandstring, $expect);
    }

    protected function edebug($str, $level = 0): void
    {
        // client_send() comes by here before every write, each line of a mail included.
        if (is_resource($this->smtp_conn)) {
            stream_set_timeout($this->smtp_conn, $this->secondsLeft(), 1);
        }

        parent::edebug($str, $level);
    }

    private function secondsLeft(): int
    {
        return max(0, (int) ceil($this->deadline - microtime(true)));
    }
}
