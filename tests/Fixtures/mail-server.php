<?php

declare(strict_types=1);

/*
 * Loopback stand-in for the mail providers: php mail-server.php <port file> <event log> <script as JSON>
 *
 * type http:  an HTTPS proxy that terminates TLS for every host itself. With "status" it answers every request with
 *             that status and "body" ("echo": true answers with the request it got), without it it never answers.
 *             "bad" is the script for a mail to a recipient like bad1@example.com.
 * type smtp:  an SMTP server. "replies" overrides the reply to a step, null means silence from there on;
 *             a reply that is not UTF-8 is written as "base64:...". "delay" is the number of seconds before every
 *             reply, "stall" the step after which the server stops reading, "hangup" the one after which it closes the
 *             connection instead of answering. Recipients starting with "bad" are refused.
 * type stuck: a port with a full accept queue, so that connecting to it never completes.
 */

[, $portFile, $eventLog, $json] = $argv;
$script = json_decode($json, true);

$context = stream_context_create([
    'socket' => ['backlog' => $script['type'] === 'stuck' ? 1 : 64],
    'ssl' => ['local_cert' => $script['cert'] ?? ''],
]);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
$address = stream_socket_get_name($server, false);
$held = [];

if ($script['type'] === 'stuck') {
    for ($i = 0; $i < 8; $i++) {
        $held[] = @stream_socket_client(
            'tcp://' . $address,
            $errno,
            $error,
            1,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
        );
    }

    usleep(200000);
}

file_put_contents($portFile . '.tmp', explode(':', $address)[1]);
rename($portFile . '.tmp', $portFile);

function record(string $event): void
{
    file_put_contents($GLOBALS['eventLog'], $event . PHP_EOL, FILE_APPEND);
}

function readHttp($connection): string
{
    $message = '';

    while (! str_contains($message, "\r\n\r\n")) {
        $chunk = fread($connection, 8192);

        if ($chunk === '' || $chunk === false) {
            return $message;
        }

        $message .= $chunk;
    }

    [$head, $body] = explode("\r\n\r\n", $message, 2);
    $chunked = stripos($head, 'Transfer-Encoding: chunked') !== false;
    $length = preg_match('/^Content-Length: (\d+)/mi', $head, $match) === 1 ? (int) $match[1] : 0;

    while ($chunked ? ! str_ends_with($body, "0\r\n\r\n") : strlen($body) < $length) {
        $chunk = fread($connection, 8192);

        if ($chunk === '' || $chunk === false) {
            break;
        }

        $body .= $chunk;
    }

    return $head . "\r\n\r\n" . $body;
}

function serveHttp($connection, array $script): bool
{
    if (! str_starts_with(readHttp($connection), 'CONNECT ')) {
        return false;
    }

    fwrite($connection, "HTTP/1.1 200 Connection established\r\n\r\n");

    if (@stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        record('tls-failed');

        return false;
    }

    $request = readHttp($connection);
    record('request ' . strtok($request, "?\r\n"));
    record('content ' . base64_encode($request));

    if (isset($script['bad']) && preg_match('/bad\d+(@|%40)/', $request) === 1) {
        $script = $script['bad'];
    }

    if (! isset($script['status'])) {
        return true;
    }

    $body = ($script['echo'] ?? false) ? $request : $script['body'] ?? '';
    fwrite($connection, "HTTP/1.1 {$script['status']} Lab\r\nContent-Type: " . ($script['content_type'] ?? 'application/json')
        . "\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);

    return false;
}

function smtpReply($connection, array $script, string $step, string $default): bool
{
    if ($step === ($script['hangup'] ?? null)) {
        return false;
    }

    $reply = array_key_exists($step, $script['replies'] ?? []) ? $script['replies'][$step] : $default;

    if ($reply === null) {
        stream_get_contents($connection);

        return false;
    }

    if (str_starts_with($reply, 'base64:')) {
        $reply = base64_decode(substr($reply, 7));
    }

    usleep((int) (($script['delay'] ?? 0) * 1000000));

    return @fwrite($connection, $reply . "\r\n") !== false;
}

function serveSmtp($connection, array $script): void
{
    $inData = false;
    $login = 0;
    $recipients = [];
    $content = '';

    if (! smtpReply($connection, $script, 'GREETING', '220 lab ESMTP')) {
        return;
    }

    while (($line = fgets($connection)) !== false) {
        $line = rtrim($line, "\r\n");

        if ($inData) {
            if (str_starts_with($line, 'lab:') || str_starts_with($line, 'Reply-To:')) {
                record($line);
            }

            if ($line !== '.') {
                $content .= $line . "\n";

                continue;
            }

            $inData = false;
            ($script['content'] ?? false) && record('content ' . base64_encode($content));
            record('delivered ' . implode(',', $recipients));
            [$step, $default] = ['DATA END', '250 queued'];
        } elseif ($login > 0) {
            [$step, $default] = $login === 1 ? ['USERNAME', '334 UGFzc3dvcmQ6'] : ['PASSWORD', '235 ok'];
            $login = $login === 1 ? 2 : 0;

            if ($script['echo'] ?? false) {
                [$step, $default] = ['ECHO', '535 unrecognized ' . $line . ' (' . base64_decode($line) . ')'];
            }
        } else {
            $verb = strtoupper(substr($line, 0, 4));
            [$step, $default] = match ($verb) {
                'EHLO' => ['EHLO', "250-lab\r\n250 AUTH LOGIN"],
                'HELO' => ['HELO', '250 lab'],
                'AUTH' => ['AUTH', '334 VXNlcm5hbWU6'],
                'MAIL' => ['MAIL', '250 ok'],
                'RCPT' => ['RCPT', str_contains($line, '<bad') ? '550 no such user' : '250 ok'],
                'DATA' => ['DATA', '354 go ahead'],
                'QUIT' => ['QUIT', '221 bye'],
                default => [$verb, '250 ok'],
            };
            $login = $verb === 'AUTH' ? 1 : 0;
            $inData = $verb === 'DATA';

            if ($verb === 'RCPT' && ! str_contains($line, '<bad')) {
                $recipients[] = substr($line, 9, -1);
            }
        }

        if (! smtpReply($connection, $script, $step, $default) || $step === 'QUIT') {
            return;
        }

        if ($step === ($script['stall'] ?? null)) {
            sleep(300);
        }
    }
}

if ($script['type'] === 'stuck') {
    sleep(300);
    exit;
}

while (true) {
    $connection = @stream_socket_accept($server, 300);

    if ($connection === false) {
        exit;
    }

    record('connection');

    if ($script['type'] === 'smtp') {
        serveSmtp($connection, $script);
        fclose($connection);
    } elseif (serveHttp($connection, $script)) {
        $held[] = $connection;
    } else {
        fclose($connection);
    }
}
