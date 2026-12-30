<?php

declare(strict_types=1);

$blocked = stream_socket_server('tcp://127.0.0.1:0') ?: exit(1);
$port = (int) substr(strrchr((string) stream_socket_get_name($blocked, false), ':'), 1);
$open = stream_socket_server("tcp://127.0.0.2:{$port}") ?: exit(1);
$connections = [];
$accepted = 0;
echo $port, "\n";

while (true) {
    $readable = [STDIN, $blocked, $open, ...$connections];
    $write = $except = null;
    stream_select($readable, $write, $except, null);

    foreach ($readable as $stream) {
        if ($stream === STDIN) {
            exit(0);
        }

        if ($stream === $blocked || $stream === $open) {
            $connections[++$accepted] = stream_socket_accept($stream);

            continue;
        }

        $number = array_search($stream, $connections, true);

        if (fgets($stream) === false) {
            unset($connections[$number]);

            continue;
        }

        while (trim((string) fgets($stream)) !== '') {
        }

        $address = strstr((string) stream_socket_get_name($stream, false), ':', true);
        [$status, $body] = $address === '127.0.0.1' ? ['403 Forbidden', ''] : ['200 OK', $argv[1]];
        echo $address, ' over connection ', $number, "\n";
        fwrite($stream, "HTTP/1.1 {$status}\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}");
    }
}
