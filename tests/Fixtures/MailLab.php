<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use RuntimeException;

/**
 * Runs the real mail drivers against servers on 127.0.0.1. The drivers are not told about it: their HTTPS requests
 * reach the lab through the proxy and CA settings of the process they run in.
 */
final class MailLab
{
    public const DRIVERS = [
        'alibabacloud' => [
            'alibabacloud_dm_access_key_id' => 'lab-ali-id',
            'alibabacloud_dm_access_key_secret' => 'lab-ali-secret',
            'alibabacloud_dm_endpoint' => 'dm.aliyuncs.com',
            'alibabacloud_dm_account_name' => 'panel@example.com',
            'alibabacloud_dm_from_alias' => 'Lab',
        ],
        'mailchimp' => [
            'mailchimp_key' => 'lab-mailchimp-key',
            'mailchimp_from_email' => 'panel@example.com',
            'mailchimp_from_name' => 'Lab',
        ],
        'mailgun' => [
            'mailgun_key' => 'lab-mailgun-key',
            'mailgun_domain' => 'example.com',
            'mailgun_sender' => 'panel@example.com',
            'mailgun_sender_name' => 'Lab',
        ],
        'mailkube' => [
            'mailkube_api_key' => 'lab-mailkube-key',
            'mailkube_from' => 'panel@example.com',
        ],
        'postal' => [
            'postal_host' => 'https://postal.example.com',
            'postal_key' => 'lab-postal-key',
            'postal_sender' => 'panel@example.com',
            'postal_name' => 'Lab',
        ],
        'postmark' => [
            'postmark_key' => 'lab-postmark-key',
            'postmark_sender' => 'panel@example.com',
            'postmark_stream' => 'outbound',
        ],
        'resend' => [
            'resend_api_key' => 'lab-resend-key',
            'resend_from' => 'panel@example.com',
        ],
        'sendgrid' => [
            'sendgrid_key' => 'lab-sendgrid-key',
            'sendgrid_sender' => 'panel@example.com',
            'sendgrid_name' => 'Lab',
        ],
        'ses' => [
            'aws_ses_access_key_id' => 'lab-ses-id',
            'aws_ses_access_key_secret' => 'lab-ses-secret',
            'aws_ses_region' => 'us-east-1',
            'aws_ses_sender' => 'panel@example.com',
        ],
        'smtp' => [
            'smtp_host' => '127.0.0.1',
            'smtp_username' => 'lab-smtp-user',
            'smtp_password' => 'lab-smtp-password',
            'smtp_ssl' => '0',
            'smtp_sender' => 'panel@example.com',
            'smtp_name' => 'Lab',
        ],
    ];

    /**
     * An answer of each HTTP provider that takes the mail, and one that refuses it.
     */
    public const ACCEPTED = [
        'alibabacloud' => ['body' => '{"EnvId":"1","RequestId":"1"}'],
        'mailchimp' => ['body' => '[{"email":"user@example.com","status":"sent","_id":"1"}]'],
        'mailgun' => ['body' => '{"id":"<1@example.com>","message":"Queued. Thank you."}'],
        'mailkube' => ['body' => '{"id":"1"}'],
        'postal' => [
            'body' => '{"status":"success","data":{"message_id":"1","messages":{"user@example.com":{"id":1,"token":"1"}}}}',
        ],
        'postmark' => ['body' => '{"ErrorCode":0,"Message":"OK","MessageID":"1"}'],
        'resend' => ['body' => '{"id":"1"}'],
        'sendgrid' => ['status' => 202],
        'ses' => [
            'content_type' => 'text/xml',
            'body' => '<SendEmailResponse xmlns="http://ses.amazonaws.com/doc/2010-12-01/"><SendEmailResult>'
                . '<MessageId>1</MessageId></SendEmailResult></SendEmailResponse>',
        ],
    ];

    public const REFUSED = [
        'alibabacloud' => ['status' => 400, 'body' => '{"Code":"InvalidMailAddress.NotFound","Message":"no such sender"}'],
        'mailchimp' => ['body' => '[{"email":"user@example.com","status":"rejected","reject_reason":"hard-bounce"}]'],
        'mailgun' => ['status' => 401, 'body' => 'Forbidden', 'content_type' => 'text/plain'],
        'mailkube' => ['status' => 403, 'body' => '{"message":"invalid API key"}'],
        'postal' => ['body' => '{"status":"error","data":{"code":"InvalidServerAPIKey","message":"no such key"}}'],
        'postmark' => ['status' => 202, 'body' => '{"ErrorCode":406,"Message":"inactive recipient"}'],
        'resend' => ['status' => 403, 'body' => '{"statusCode":403,"name":"invalid_api_key","message":"API key is invalid"}'],
        'sendgrid' => ['status' => 401, 'body' => '{"errors":[{"message":"authorization grant is invalid"}]}'],
        'ses' => [
            'status' => 400,
            'content_type' => 'text/xml',
            'body' => '<ErrorResponse><Error><Code>MessageRejected</Code><Message>not verified</Message></Error></ErrorResponse>',
        ],
    ];

    private const HOSTS = [
        'dm.aliyuncs.com', 'mandrillapp.com', 'api.mailgun.net', 'api.mailkube.com', 'postal.example.com',
        'api.postmarkapp.com', 'api.resend.com', 'api.sendgrid.com', 'email.us-east-1.amazonaws.com',
    ];

    private string $dir;
    private array $servers = [];
    private array $databases = [];

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/mail-lab-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->writeCertificate();
    }

    /**
     * Starts a server and returns its port; see mail-server.php for the script.
     */
    public function serve(array $script): int
    {
        $name = $this->dir . '/server-' . count($this->servers);
        $process = proc_open(
            [
                PHP_BINARY, __DIR__ . '/mail-server.php', $name . '.port', $name . '.log',
                json_encode($script + ['cert' => $this->dir . '/server.pem'], JSON_THROW_ON_ERROR),
            ],
            [['file', '/dev/null', 'r'], ['file', $name . '.out', 'w'], ['file', $name . '.out', 'a']],
            $pipes
        );
        $this->servers[] = $process;

        for ($i = 0; $i < 200; $i++) {
            if (is_file($name . '.port')) {
                $port = (int) file_get_contents($name . '.port');
                rename($name . '.port', $name . '.started');
                touch($this->dir . '/' . $port . '.log');
                unlink($this->dir . '/' . $port . '.log');
                symlink($name . '.log', $this->dir . '/' . $port . '.log');

                return $port;
            }

            usleep(50000);
        }

        throw new RuntimeException('mail server did not start: ' . file_get_contents($name . '.out'));
    }

    /**
     * What the server on this port saw, one event a line.
     */
    public function events(int $port): array
    {
        $log = $this->dir . '/' . $port . '.log';

        return is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [];
    }

    /**
     * A port that refuses connections; it stays bound, so that nothing else can take it.
     */
    public static function closedPort(): int
    {
        static $socket = null;
        $socket ??= stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);

        return (int) explode(':', stream_socket_get_name($socket, false))[1];
    }

    public static function job(string $driver, int $port, array $job = []): array
    {
        $job['config'] = ($job['config'] ?? [])
            + ['email_driver' => $driver, 'smtp_port' => (string) $port]
            + self::DRIVERS[$driver];

        return $job + ['port' => $port];
    }

    /**
     * Runs the jobs side by side. The outcome of a job still running after $limit seconds is null.
     */
    public function run(array $jobs, float $limit = 60): array
    {
        $processes = array_map($this->start(...), $jobs);
        $deadline = microtime(true) + $limit;
        $outcomes = [];

        foreach ($processes as $name => [$out, $process]) {
            while (($running = proc_get_status($process)['running']) && microtime(true) < $deadline) {
                usleep(50000);
            }

            if ($running) {
                proc_terminate($process, 9);
            }

            proc_close($process);
            $lines = explode(PHP_EOL, file_get_contents($out));
            $outcome = json_decode((string) end($lines), true);

            if (! $running && ! is_array($outcome)) {
                throw new RuntimeException("job {$name} died: " . file_get_contents($out) . file_get_contents($out . '.err'));
            }

            $outcomes[$name] = $running ? null : $outcome;
        }

        return $outcomes;
    }

    /**
     * Starts a job and kills it the moment the server on this port has seen the event.
     */
    public function killAt(array $job, int $port, string $event): void
    {
        [, $process] = $this->start($job);
        $deadline = microtime(true) + 20;

        while (! in_array($event, $this->events($port), true)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException("the server never saw: {$event}");
            }

            usleep(20000);
        }

        proc_terminate($process, 9);
        proc_close($process);
    }

    public function close(): void
    {
        foreach ($this->servers as $process) {
            proc_terminate($process, 9);
            proc_close($process);
        }

        array_map(LabDatabase::drop(...), $this->databases);
        array_map('unlink', glob($this->dir . '/*'));
        rmdir($this->dir);
    }

    private function start(array $job): array
    {
        if (! isset($job['database'])) {
            $job['database'] = $this->databases[] = 'sspanel_test_mail_' . bin2hex(random_bytes(6));
            LabDatabase::create($job['database']);
        }

        $proxy = 'http://127.0.0.1:' . $job['port'];
        $out = $this->dir . '/job-' . bin2hex(random_bytes(6));

        return [$out, proc_open(
            [
                PHP_BINARY,
                '-d', 'curl.cainfo=' . $this->dir . '/ca.pem',
                '-d', 'openssl.cafile=' . $this->dir . '/ca.pem',
                __DIR__ . '/mail-client.php',
                json_encode($job, JSON_THROW_ON_ERROR),
            ],
            [['file', '/dev/null', 'r'], ['file', $out, 'w'], ['file', $out . '.err', 'w']],
            $pipes,
            null,
            [
                'HTTPS_PROXY' => $proxy, 'https_proxy' => $proxy, 'HTTP_PROXY' => $proxy, 'http_proxy' => $proxy,
                'NO_PROXY' => '', 'no_proxy' => '', 'SSL_CERT_FILE' => $this->dir . '/ca.pem',
            ] + getenv()
        )];
    }

    private function writeCertificate(): void
    {
        $config = $this->dir . '/openssl.cnf';
        file_put_contents($config, "[req]\ndistinguished_name=dn\nx509_extensions=ext\n[dn]\n[ext]\nbasicConstraints=CA:TRUE\n"
            . 'subjectAltName=DNS:' . implode(',DNS:', self::HOSTS) . "\n");
        $options = ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'ext', 'private_key_bits' => 2048];
        $key = openssl_pkey_new($options);
        $request = openssl_csr_new(['commonName' => 'mail lab'], $key, $options);
        $certificate = openssl_csr_sign($request, null, $key, 2, $options);
        openssl_x509_export($certificate, $certificatePem);
        openssl_pkey_export($key, $keyPem, null, $options);
        file_put_contents($this->dir . '/ca.pem', $certificatePem);
        file_put_contents($this->dir . '/server.pem', $certificatePem . $keyPem);
    }
}
