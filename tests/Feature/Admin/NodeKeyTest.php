<?php

declare(strict_types=1);

use App\Models\Node;
use App\Models\User;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('answers with the new key after a reset', function () {
    $node = new Node();
    $node->name = 'node-key';
    $node->password = 'old-' . bin2hex(random_bytes(6));
    $node->save();

    $answer = json_decode((string) $this->post("/admin/node/{$node->id}/reset_password")->getBody(), true);

    expect($answer['password'])->toBe(Node::find($node->id)->password)
        ->and($answer['password'])->not->toBe($node->password);
});
