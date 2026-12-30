<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Models\Config;
use GuzzleHttp\Client;

final class Mailkube extends Base
{
    public function send($to, $subject, $body): void
    {
        $configs = Config::getClass('email');

        (new Client(self::httpOptions()))->post('https://api.mailkube.com/mta/v1/emails', [
            'headers' => ['Authorization' => 'Bearer ' . ($configs['mailkube_api_key'] ?? '')],
            'json' => [
                'from' => $configs['mailkube_from'] ?? '',
                'to' => $to,
                'subject' => $subject,
                'html' => $body,
            ],
        ]);
    }
}
