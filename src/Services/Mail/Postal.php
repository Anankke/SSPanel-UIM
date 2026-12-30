<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Models\Config;
use GuzzleHttp\Client as HttpClient;
use Postal\Client;
use Postal\Send\Message;

final class Postal extends Base
{
    private Client $client;
    private Message $message;

    public function __construct()
    {
        $configs = Config::getClass('email');

        // Postal's own client has no timeout and tries up to seven times.
        $this->client = new Client($configs['postal_host'], $configs['postal_key'], new HttpClient([
            'base_uri' => $configs['postal_host'] . '/api/v1/',
            'headers' => ['X-Server-API-Key' => $configs['postal_key']],
        ] + self::httpOptions()));
        $this->message = new Message();
        $this->message->sender($configs['postal_sender']); # 发件邮箱
        $this->message->from($configs['postal_name'] . ' <' . $configs['postal_sender'] . '>'); # 发件人
        $this->message->replyTo($configs['postal_sender']);
    }

    public function send($to, $subject, $body): void
    {
        $this->message->subject($subject);
        $this->message->to($to);
        $this->message->plainBody($body);
        $this->message->htmlBody($body);

        $this->client->send->message($this->message);
    }
}
