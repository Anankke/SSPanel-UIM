<?php

declare(strict_types=1);

/**
 * @group database
 * @group feature
 * @group api
 */

require_once __DIR__ . '/../../../app/predefine.php';

use App\Command\NodeCredential as NodeCredentialCommand;
use App\Models\Node;
use App\Services\DB;

function credentialNode(): Node
{
    $node = new Node();
    $node->name = 'Credential Node';
    $node->server = 'credential.example.com';
    $node->password = bin2hex(random_bytes(32));
    $node->type = 1;
    $node->save();

    return $node->refresh();
}

/**
 * @return array{int, array}
 */
function credentialCommand(string $line, string $stdin = ''): array
{
    [$in, $out, $err] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
    fwrite($in, $stdin);
    rewind($in);
    $code = (new NodeCredentialCommand([]))->run(explode(' ', $line), $in, $out, $err);
    $stream = $code === 0 ? $out : $err;
    rewind($stream);

    return [$code, json_decode(stream_get_contents($stream), true)];
}

function credentialKey(int $node_id, string $deployment, string $purpose = 'node'): string
{
    $key = bin2hex(random_bytes(16));
    credentialCommand("issue --node-id $node_id --deployment $deployment --purpose $purpose", hash('sha256', $key) . "\n");

    return $key;
}

beforeEach(function () {
    DB::connection()->beginTransaction();
    $this->node = credentialNode();
    $this->other = credentialNode();
    $this->ask = fn (string $path, string $key, ?int $node_id = null): array => (function ($response): array {
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    })($this->get("/mod_mu/$path?key=$key" . ($node_id === null ? '' : "&node_id=$node_id")));
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('lets a node use its own key, for itself only', function () {
    $key = credentialKey($this->node->id, 'host.example.com/a');
    $info = fn (Node $node): string => "nodes/{$node->id}/info";

    expect(($this->ask)('users', $key, $this->node->id)[0])->toBe(200)
        ->and(($this->ask)($info($this->node), $key)[1]['ret'])->toBe(1)
        ->and(($this->ask)('func/detect_rules', $key)[1]['ret'])->toBe(1)
        ->and(($this->ask)('users', $key, $this->other->id))->toBe([401, ['ret' => 0, 'msg' => 'Invalid request.']])
        ->and(($this->ask)($info($this->other), $key)[0])->toBe(401)
        ->and(Node::find($this->node->id)->node_heartbeat)->toBeGreaterThan(0)
        ->and(Node::find($this->other->id)->node_heartbeat)->toBe(0);
});

it('stops accepting the site key on a closed node and only there', function () {
    $key = credentialKey($this->node->id, 'host.example.com/a');

    expect(($this->ask)('users', $_ENV['muKey'], $this->node->id)[0])->toBe(200)
        ->and(credentialCommand("legacy-close --node-id {$this->node->id}"))
        ->toBe([0, ['result' => 'closed', 'node_id' => $this->node->id]])
        ->and(credentialCommand("legacy-close --node-id {$this->node->id}")[1]['result'])->toBe('unchanged')
        ->and(($this->ask)('users', $_ENV['muKey'], $this->node->id)[0])->toBe(401)
        ->and(($this->ask)("nodes/{$this->node->id}/info", $_ENV['muKey'])[0])->toBe(401)
        ->and(($this->ask)('users', $key, $this->node->id)[0])->toBe(200)
        ->and(($this->ask)('users', $_ENV['muKey'], $this->other->id)[0])->toBe(200)
        ->and(array_column(credentialCommand('legacy-list')[1]['nodes'], 'node_id'))
        ->toContain($this->other->id)
        ->not->toContain($this->node->id);
});

it('refuses an empty key', function () {
    $_ENV['muKey'] = '';

    expect(($this->ask)('users', '', $this->node->id)[0])->toBe(401);
});

it('refuses a revoked key and keeps the other deployment of the node', function () {
    $key = credentialKey($this->node->id, 'host.example.com/a');
    $other = credentialKey($this->node->id, 'host.example.com/b');

    [$code, $result] = credentialCommand('revoke --deployment host.example.com/a');

    expect([$code, $result['matched'], count($result['revoked'])])->toBe([0, 1, 1])
        ->and(($this->ask)('users', $key, $this->node->id)[0])->toBe(401)
        ->and(($this->ask)('users', $other, $this->node->id)[0])->toBe(200)
        ->and(credentialCommand('revoke --deployment host.example.com/a')[1]['already_revoked'])->toHaveCount(1);
});

it('gives a test heartbeat key a heartbeat and no users', function () {
    $key = credentialKey($this->node->id, 'host.example.com/test', 'test_heartbeat');

    expect(($this->ask)('users', $key, $this->node->id))->toBe([200, ['ret' => 1, 'data' => []]])
        ->and(Node::find($this->node->id)->node_heartbeat)->toBeGreaterThan(0)
        ->and(($this->ask)("nodes/{$this->node->id}/info", $key)[0])->toBe(401)
        ->and(($this->ask)('func/detect_rules', $key, $this->node->id)[0])->toBe(401);
});

it('notes the minute a key was last used', function () {
    $key = credentialKey($this->node->id, 'host.example.com/a');
    $minute = intdiv(time(), 60) * 60;

    ($this->ask)('users', $key, $this->node->id);
    ($this->ask)('users', $_ENV['muKey'], $this->other->id);

    expect(credentialCommand('list --deployment-prefix host.example.com/')[1]['credentials'][0]['last_used_at'])
        ->toBeGreaterThanOrEqual($minute)
        ->and(Node::find($this->node->id)->legacy_mu_last_used_at)->toBeNull()
        ->and(Node::find($this->other->id)->legacy_mu_last_used_at)->toBeGreaterThanOrEqual($minute);
});

it('issues a verifier once', function () {
    $verifier = hash('sha256', bin2hex(random_bytes(16)));
    $issue = fn (int $node_id, string $verifier): array => credentialCommand(
        "issue --node-id $node_id --deployment host.example.com/a --purpose node",
        $verifier
    );

    expect($issue($this->node->id, $verifier)[1]['result'])->toBe('issued')
        ->and($issue($this->node->id, $verifier)[1]['result'])->toBe('unchanged')
        ->and(credentialCommand("issue --node-id {$this->other->id} --deployment host.example.com/b --purpose node", $verifier))
        ->toBe([3, ['error' => 'verifier_conflict', 'message' => 'the verifier is already in use']])
        ->and(credentialCommand("issue --node-id {$this->other->id} --deployment host.example.com/a --purpose test_heartbeat", $verifier)[1]['error'])
        ->toBe('verifier_conflict')
        ->and($issue($this->node->id, hash('sha256', $_ENV['muKey']))[1]['error'])->toBe('verifier_conflict')
        ->and($issue($this->node->id, 'plain-key')[1]['error'])->toBe('invalid_verifier')
        ->and($issue(999999999, hash('sha256', 'x'))[0])->toBe(4);

    credentialCommand('revoke --deployment host.example.com/a');

    expect($issue($this->node->id, $verifier)[1]['error'])->toBe('verifier_revoked')
        ->and($issue($this->other->id, $verifier)[1]['error'])->toBe('verifier_revoked')
        ->and(credentialCommand('list')[1])->toBe(['result' => 'list', 'credentials' => []])
        ->and(credentialCommand('list --include-revoked')[1]['credentials'][0]['status'])->toBe('revoked');
});

it('lets a deployment use its key for several nodes', function () {
    $key = credentialKey($this->node->id, 'host.example.com/a');
    $add = fn (string $deployment): array => credentialCommand("issue --node-id {$this->other->id} --deployment $deployment --same-key");

    expect($add('host.example.com/b')[1]['error'])->toBe('credential_not_found')
        ->and($add('host.example.com/a')[1]['result'])->toBe('issued')
        ->and($add('host.example.com/a')[1]['result'])->toBe('unchanged')
        ->and(($this->ask)('users', $key, $this->node->id)[0])->toBe(200)
        ->and(($this->ask)('users', $key, $this->other->id)[0])->toBe(200)
        ->and(($this->ask)('users', $key)[1]['ret'])->toBe(0)
        ->and(($this->ask)('users', $key, 999999999)[0])->toBe(401);

    credentialCommand("revoke --deployment host.example.com/a --node-id {$this->other->id}");

    expect(($this->ask)('users', $key, $this->other->id)[0])->toBe(401)
        ->and(($this->ask)('users', $key, $this->node->id)[0])->toBe(200)
        ->and($add('host.example.com/a')[1]['credential']['status'])->toBe('active')
        ->and(($this->ask)('users', $key, $this->other->id)[0])->toBe(200);

    credentialKey($this->node->id, 'host.example.com/a');

    expect($add('host.example.com/a')[1]['error'])->toBe('verifier_ambiguous');
});

it('limits the refused requests of an address', function () {
    siteSetting('checkNodeIp', false);
    siteSetting('enable_rate_limit', true);
    siteSetting('rate_limit_webapi_ip', 3);
    [$ip, $elsewhere] = ['2001:db8::1:' . bin2hex(random_bytes(2)), '2001:db8::2:' . bin2hex(random_bytes(2))];
    $ask = fn (string $ip, string $key): int => $this->app->handle($this->createRequest(
        'GET',
        "/mod_mu/nodes/{$this->node->id}/info?key=$key",
        ['REMOTE_ADDR' => $ip]
    ))->getStatusCode();

    expect(array_unique(array_map(static fn (): int => $ask($ip, $_ENV['muKey']), range(1, 200))))->toBe([200])
        ->and([$ask($ip, 'wrong'), $ask($ip, 'wrong 2')])->toBe([401, 401])
        ->and($ask($ip, $_ENV['muKey']))->toBe(200)
        ->and($ask($ip, 'wrong 3'))->toBe(401)
        ->and($ask($ip, $_ENV['muKey']))->toBe(401)
        ->and($ask($elsewhere, $_ENV['muKey']))->toBe(200);
});
