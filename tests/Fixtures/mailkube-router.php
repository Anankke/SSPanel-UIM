<?php

declare(strict_types=1);

// Fake Mailkube API for the email settings feature test: it logs each request and accepts one key.
$headers = getallheaders();
$authorization = $headers['Authorization'] ?? '';

file_put_contents(
    sys_get_temp_dir() . '/mailkube-stub-' . $_SERVER['SERVER_PORT'] . '.log',
    json_encode([
        'method' => $_SERVER['REQUEST_METHOD'],
        'path' => $_SERVER['REQUEST_URI'],
        'authorization' => $authorization,
        'user_agent' => $headers['User-Agent'] ?? '',
        'body' => json_decode(file_get_contents('php://input'), true),
    ]) . PHP_EOL,
    FILE_APPEND
);

header('Content-Type: application/json');

if ($authorization !== 'Bearer mk_test_key') {
    http_response_code(403);
    echo json_encode(['name' => 'invalid_api_key', 'message' => 'API key is invalid.', 'statusCode' => 403]);

    return;
}

echo json_encode([
    'id' => '8f1d2c3b-4a5e-6f70-8910-a1b2c3d4e5f6',
    'message_id' => '<8f1d2c3b-4a5e-6f70-8910-a1b2c3d4e5f6@msg.mailkube.com>',
]);
