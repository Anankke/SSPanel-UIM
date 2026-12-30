<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Models\Config;
use MailchimpTransactional\ApiClient;
use RuntimeException;
use Throwable;
use function in_array;
use function is_array;
use function json_encode;

final class Mailchimp extends Base
{
    private ApiClient $mc;
    private string $from_email;
    private string $from_name;

    public function __construct()
    {
        $configs = Config::getClass('email');

        $this->mc = new class(self::httpOptions()) extends ApiClient {
            public function __construct(private readonly array $options)
            {
                parent::__construct();
            }

            public function getRequestOptions(): array
            {
                return $this->options;
            }
        };
        $this->mc->setApiKey($configs['mailchimp_key']);
        $this->from_email = $configs['mailchimp_from_email'];
        $this->from_name = $configs['mailchimp_from_name'];
    }

    public function send($to, $subject, $body): void
    {
        $result = $this->mc->messages->send([
            'message' => [
                'html' => $body,
                'subject' => $subject,
                'from_email' => $this->from_email,
                'from_name' => $this->from_name,
                'to' => [['email' => $to]],
            ],
        ]);

        if ($result instanceof Throwable) {
            throw $result;
        }

        $status = is_array($result) ? $result[0]->status ?? '' : '';

        if (! in_array($status, ['sent', 'queued', 'scheduled'], true)) {
            throw new RuntimeException('Mailchimp did not accept the message: ' . json_encode($result));
        }
    }
}
