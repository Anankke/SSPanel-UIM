<?php

declare(strict_types=1);

use App\Models\DetectBanLog;
use App\Models\DetectLog;
use App\Models\User;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    siteSetting('webAPI', true);
    siteSetting('enable_detect_ban', true);
    siteSetting('auto_detect_ban_number', 3);
    siteSetting('auto_detect_ban_time', 60);
    siteSetting('auto_detect_ban_allow_users', []);
    $this->node = nodeApiNode(14);
    $this->report = fn (array $user_ids) => $this->post(
        '/mod_mu/users/detectlog?node_id=' . $this->node->id . '&key=' . $_ENV['muKey'],
        ['data' => array_map(static fn (int $id): array => ['user_id' => $id, 'list_id' => 1], $user_ids)]
    );
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('bans at the hit that is one too many, once for a report', function () {
    [$many, $few] = [nodeApiUser(), nodeApiUser()];

    ($this->report)([$many->id, $few->id, $many->id]);

    expect($many->refresh()->only(['account_standing', 'all_detect_number']))->toBe(['account_standing' => 'active', 'all_detect_number' => 2]);

    $response = ($this->report)([$many->id, $few->id, $many->id]);

    expect((string) $response->getBody())->toBe('{"ret":1,"msg":"ok"}')
        ->and($many->refresh()->only(['account_standing', 'all_detect_number']))->toBe(['account_standing' => 'banned_detect', 'all_detect_number' => 4])
        ->and($many->detect_ban_until)->toBeGreaterThan(time())
        ->and($few->refresh()->only(['account_standing', 'all_detect_number']))->toBe(['account_standing' => 'active', 'all_detect_number' => 2])
        ->and(DetectBanLog::query()->where('user_id', $many->id)->pluck('detect_number')->all())->toBe([4]);
});

it('counts what an hourly audit had not got to', function () {
    $user = nodeApiUser();
    DetectLog::query()->insert(array_fill(0, 2, ['user_id' => $user->id, 'list_id' => 1, 'node_id' => 1, 'datetime' => time()]));

    ($this->report)([$user->id]);

    expect($user->refresh()->only(['account_standing', 'all_detect_number']))->toBe(['account_standing' => 'banned_detect', 'all_detect_number' => 3]);
});

it('only stores the hits when the audit does not ban', function () {
    siteSetting('enable_detect_ban', false);
    $user = nodeApiUser();
    DB::connection()->flushQueryLog();

    ($this->report)(array_fill(0, 5, $user->id));

    $queries = array_column(DB::connection()->getQueryLog(), 'query');
    $hits = array_search(true, array_map(static fn (string $query): bool => str_contains($query, 'detect_log'), $queries), true);

    expect(array_slice($queries, $hits))->toHaveCount(1)
        ->and(DetectLog::query()->where('user_id', $user->id)->where('status', 0)->count())->toBe(5)
        ->and($user->refresh()->all_detect_number)->toBe(0);
});
