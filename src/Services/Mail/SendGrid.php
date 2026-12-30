<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Models\Config;
use RuntimeException;
use SendGrid as SG;
use SendGrid\Mail\Mail;
use SendGrid\Mail\TypeException;
use const CURLOPT_CONNECTTIMEOUT;
use const CURLOPT_TIMEOUT;

final class SendGrid extends Base
{
    private SG $sg;
    private Mail $email;

    /**
     * @throws TypeException
     */
    public function __construct()
    {
        $configs = Config::getClass('email');

        $this->sg = new SG($configs['sendgrid_key'], [
            'curl' => [
                CURLOPT_CONNECTTIMEOUT => self::$connect_timeout,
                CURLOPT_TIMEOUT => self::$timeout,
            ],
        ]);
        $this->email = new Mail();
        $this->email->setFrom($configs['sendgrid_sender'], $configs['sendgrid_name']);
    }

    /**
     * @throws TypeException
     */
    public function send($to, $subject, $body): void
    {
        $this->email->setSubject($subject);
        $this->email->addTo($to);
        $this->email->addContent('text/html', $body);

        $response = $this->sg->send($this->email);

        if ($response->statusCode() < 200 || $response->statusCode() >= 300) {
            throw new RuntimeException('SendGrid HTTP ' . $response->statusCode() . ': ' . $response->body());
        }
    }
}
