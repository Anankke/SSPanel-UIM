<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Models\Config;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use const VERSION;

final class Mailkube extends Base
{
    /**
     * @param Client $client HTTP client; tests pass one with a mock handler.
     */
    public function __construct(private readonly Client $client = new Client())
    {
    }

    /**
     * @param string $to      Recipient address.
     * @param string $subject Message subject.
     * @param string $body    HTML body.
     *
     * @return void
     *
     * @throws GuzzleException on a transport failure or a 4xx or 5xx response.
     */
    public function send($to, $subject, $body): void
    {
        // Config::getClass omits settings added after the last importSetting run.
        $configs = Config::getClass('email');
        $userAgent = trim(($configs['mailkube_user_agent'] ?? ''));

        if ($userAgent === '') {
            $userAgent = sprintf('sspanel-uim/%s', VERSION);
        }

        $this->client->post('https://api.mailkube.com/mta/v1/emails', [
            'headers' => [
                'Authorization' => sprintf('Bearer %s', ($configs['mailkube_api_key'] ?? '')),
                'User-Agent' => $userAgent,
            ],
            'json' => [
                'from' => ($configs['mailkube_from'] ?? ''),
                'to' => $to,
                'subject' => $subject,
                'html' => $body,
            ],
        ]);
    }
}
