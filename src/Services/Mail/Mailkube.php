<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Models\Config;
use Mailkube\Client;
use Mailkube\Exception\MailkubeException;
use Psr\Http\Client\ClientInterface;
use const VERSION;

final class Mailkube extends Base
{
    private Client $client;
    private string $from;

    /**
     * @throws MailkubeException
     */
    public function __construct(?ClientInterface $httpClient = null)
    {
        $configs = Config::getClass('email');
        $user_agent = trim($configs['mailkube_user_agent']);

        $this->client = new Client(
            apiKey: $configs['mailkube_api_key'],
            httpClient: $httpClient,
            userAgentSuffix: $user_agent === '' ? 'sspanel-uim/' . VERSION : $user_agent,
        );
        $this->from = $configs['mailkube_from'];
    }

    /**
     * @throws MailkubeException
     */
    public function send($to, $subject, $body): void
    {
        $this->client->emails->send(
            from: $this->from,
            to: $to,
            subject: $subject,
            html: $body,
        );
    }
}
