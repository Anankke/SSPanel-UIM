<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Models\Config;
use GuzzleHttp\Client;
use Resend as RS;
use Resend\Transporters\HttpTransporter;
use Resend\ValueObjects\ApiKey;
use Resend\ValueObjects\Transporter\BaseUri;
use Resend\ValueObjects\Transporter\Headers;
use RuntimeException;

final class Resend extends Base
{
    private RS\Client $resend;
    private string $from;

    public function __construct()
    {
        $configs = Config::getClass('email');
        $this->resend = new RS\Client(new HttpTransporter(
            new Client(self::httpOptions()),
            BaseUri::from(getenv('RESEND_BASE_URL') ?: 'api.resend.com'),
            Headers::withAuthorization(ApiKey::from($configs['resend_api_key']))
        ));
        $this->from = $configs['resend_from'];
    }

    public function send($to, $subject, $body): void
    {
        $email = $this->resend->emails->send([
            'from' => $this->from,
            'to' => [$to],
            'subject' => $subject,
            'html' => $body,
        ]);

        if ($email->id === null) {
            throw new RuntimeException('Resend did not accept the message: ' . $email->toJson());
        }
    }
}
