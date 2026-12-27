<?php

declare(strict_types=1);

use App\Command\Tool;
use App\Models\DetectBanLog;
use App\Models\DetectLog;
use App\Models\Link;
use App\Models\Node;
use App\Models\User;
use App\Services\AccountStanding;
use App\Services\AccountStandingRefused;
use App\Services\Cron;
use App\Services\DB;
use App\Services\Node\NodeService;
use App\Services\Reward;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    $this->env = $_ENV;
    siteSetting('auto_detect_ban_number', 2);
    siteSetting('auto_detect_ban_time', 60);
    siteSetting('auto_detect_ban_allow_admin', true);
    siteSetting('auto_detect_ban_allow_users', []);
});

afterEach(function () {
    $_ENV = $this->env;
    DB::connection()->rollBack();
});

const STANDINGS = [
    'active' => ['account_standing' => 'active', 'detect_ban_until' => 0, 'is_banned' => 0, 'banned_reason' => ''],
    'manual' => ['account_standing' => 'banned_manual', 'detect_ban_until' => 0, 'is_banned' => 1, 'banned_reason' => 'spam'],
    'detect' => ['account_standing' => 'banned_detect', 'detect_ban_until' => 4000000000, 'is_banned' => 1, 'banned_reason' => 'DetectBan'],
];

function standingUser(string $standing = 'active', array $attributes = []): User
{
    $user = paymentUser('0');
    User::query()->where('id', $user->id)->update([...STANDINGS[$standing], ...$attributes]);

    return $user->refresh();
}

function standingOf(User $user): array
{
    return User::query()->find($user->id)->only(array_keys(STANDINGS['active']));
}

function standingDetections(int $user_id, int $count): void
{
    DetectLog::query()->insert(array_fill(0, $count, ['user_id' => $user_id, 'list_id' => 1, 'node_id' => 1, 'datetime' => time()]));
}

function standingAudit(): void
{
    ob_start();
    Cron::processAuditBans();
    ob_end_clean();
}

it('counts the detections of each user once', function () {
    [$first, $second] = [standingUser(), standingUser()];
    siteSetting('auto_detect_ban_number', 4);
    standingDetections($first->id, 2);
    standingDetections($second->id, 1);
    standingDetections($first->id, 1);

    standingAudit();
    standingAudit();

    expect($first->refresh()->all_detect_number)->toBe(3)
        ->and($second->refresh()->all_detect_number)->toBe(1)
        ->and(standingOf($first))->toBe(STANDINGS['active'])
        ->and(DetectBanLog::query()->where('user_id', $first->id)->exists())->toBeFalse();
});

it('bans for the time that is set once there are enough detections since the last ban', function () {
    $user = standingUser('active', ['all_detect_number' => 7, 'last_detect_ban_time' => '2026-01-02 03:04:05']);
    DetectBanLog::query()->insert(['user_id' => $user->id, 'all_detect_number' => 6]);
    standingDetections($user->id, 1);

    standingAudit();

    $log = DetectBanLog::query()->where('user_id', $user->id)->orderByDesc('id')->first();

    expect($log->only(['detect_number', 'ban_time', 'start_time', 'all_detect_number']))->toBe([
        'detect_number' => 2,
        'ban_time' => 60,
        'start_time' => strtotime('2026-01-02 03:04:05'),
        'all_detect_number' => 8,
    ])
        ->and(time() - $log->end_time)->toBeBetween(0, 60)
        ->and(strtotime($user->refresh()->last_detect_ban_time))->toBe($log->end_time)
        ->and($user->all_detect_number)->toBe(8)
        ->and(standingOf($user))->toBe([...STANDINGS['detect'], 'detect_ban_until' => $log->end_time + 3600]);
});

it('drops the detections of a user who cannot be banned', function (string $standing, array $attributes, bool $listed) {
    $user = standingUser($standing, $attributes);
    siteSetting('auto_detect_ban_allow_users', $listed ? [$user->id] : []);
    standingDetections($user->id, 3);

    standingAudit();

    expect($user->refresh()->all_detect_number)->toBe(0)
        ->and(standingOf($user))->toBe(STANDINGS[$standing])
        ->and(DetectLog::query()->where('user_id', $user->id)->where('status', 0)->exists())->toBeFalse();
})->with([
    'banned by an administrator' => ['manual', [], false],
    'banned by the audit' => ['detect', [], false],
    'an administrator' => ['active', ['is_admin' => 1], false],
    'an exception' => ['active', [], true],
]);

it('bans an administrator when that is set', function () {
    $user = standingUser('active', ['is_admin' => 1]);
    siteSetting('auto_detect_ban_allow_admin', false);
    standingDetections($user->id, 2);

    standingAudit();

    expect(standingOf($user)['account_standing'])->toBe('banned_detect');
});

it('goes on after detections of a deleted user', function () {
    $user = standingUser();
    standingDetections($user->id, 2);
    User::query()->where('id', $user->id)->delete();

    standingAudit();

    expect(AccountStanding::detected())->not->toContain($user->id);
});

it('ends a ban by the audit when its time is over, and no other ban', function () {
    $over = standingUser('detect', ['detect_ban_until' => time()]);
    $running = standingUser('detect', ['detect_ban_until' => time() + 60]);
    $manual = standingUser('manual');

    standingAudit();

    expect(standingOf($over))->toBe(STANDINGS['active'])
        ->and(standingOf($running)['account_standing'])->toBe('banned_detect')
        ->and(standingOf($manual))->toBe(STANDINGS['manual'])
        ->and(AccountStanding::endDetectBan($running->id))->toBeFalse()
        ->and(AccountStanding::endDetectBan($manual->id))->toBeFalse();
});

it('keeps the columns of earlier versions in step', function (string $before, Closure $message, array $after) {
    $user = standingUser($before);

    $message($user->id);

    expect(standingOf($user))->toBe($after);
})->with([
    'ban' => ['active', fn (int $id) => AccountStanding::ban($id, 'spam'), STANDINGS['manual']],
    'ban without a reason' => ['active', fn (int $id) => AccountStanding::ban($id), [...STANDINGS['manual'], 'banned_reason' => '']],
    'ban again' => ['manual', fn (int $id) => AccountStanding::ban($id), STANDINGS['manual']],
    'ban again for another reason' => ['manual', fn (int $id) => AccountStanding::ban($id, 'fraud'), [...STANDINGS['manual'], 'banned_reason' => 'fraud']],
    'ban in place of the audit' => ['detect', fn (int $id) => AccountStanding::ban($id, 'spam'), STANDINGS['manual']],
    'keep the ban by the audit' => ['detect', fn (int $id) => AccountStanding::ban($id), STANDINGS['detect']],
    'keep the ban by the audit with its reason' => ['detect', fn (int $id) => AccountStanding::ban($id, 'DetectBan'), STANDINGS['detect']],
    'unban' => ['manual', fn (int $id) => AccountStanding::unban($id), [...STANDINGS['active'], 'banned_reason' => 'spam']],
    'unban from the audit' => ['detect', fn (int $id) => AccountStanding::unban($id), STANDINGS['active']],
    'note a reason' => ['active', fn (int $id) => AccountStanding::setReason($id, 'spam'), [...STANDINGS['active'], 'banned_reason' => 'spam']],
    'change the reason' => ['manual', fn (int $id) => AccountStanding::setReason($id, 'fraud'), [...STANDINGS['manual'], 'banned_reason' => 'fraud']],
    'change the reason of the audit' => ['detect', fn (int $id) => AccountStanding::setReason($id, 'spam'), STANDINGS['manual']],
    'keep the reason of the audit' => ['detect', fn (int $id) => AccountStanding::setReason($id, 'DetectBan'), STANDINGS['detect']],
    'shadow ban' => ['detect', fn (int $id) => AccountStanding::setShadowBan($id, true), STANDINGS['detect']],
]);

it('refuses to ban a user who does not exist', function () {
    $user = standingUser();
    $user->delete();

    expect(static fn () => AccountStanding::ban($user->id, 'spam'))->toThrow(AccountStandingRefused::class, '用户不存在');
});

it('refuses the reason that earlier versions take for a ban by the audit', function (string $standing, Closure $message) {
    $user = standingUser($standing);

    expect(static fn () => $message($user))->toThrow(AccountStandingRefused::class)
        ->and(standingOf($user))->toBe(STANDINGS[$standing]);
})->with([
    ['active', fn (User $user) => AccountStanding::ban($user->id, 'DetectBan')],
    ['manual', fn (User $user) => AccountStanding::ban($user->id, 'DetectBan')],
    ['manual', fn (User $user) => AccountStanding::setReason($user->id, 'DetectBan')],
    ['active', fn (User $user) => AccountStanding::banNew($user, 'DetectBan')],
]);

it('bans a user who is not saved yet', function () {
    $user = paymentUser('0');
    $new = $user->replicate();
    $user->delete();

    expect($new->isBanned())->toBeFalse();

    AccountStanding::banNew($new, 'spam');

    expect($new->isBanned())->toBeTrue()->and($new->exists)->toBeFalse();

    $new->save();

    expect(standingOf($new))->toBe(STANDINGS['manual']);
});

it('turns a shadow ban on and off', function () {
    $user = standingUser();

    AccountStanding::setShadowBan($user->id, true);
    expect($user->refresh()->is_shadow_banned)->toBe(1);

    AccountStanding::setShadowBan($user->id, false);
    expect($user->refresh()->is_shadow_banned)->toBe(0);
});

it('treats a user as banned by the new column alone', function (string $standing) {
    $user = standingUser('active', ['account_standing' => $standing, 'class_expire' => '2099-01-01 00:00:00', 'u' => 5]);
    $free = standingUser('active', ['is_banned' => 1, 'class_expire' => '2099-01-01 00:00:00', 'u' => 5]);
    $link = static fn (User $user): Link => (new Link())->forceFill(['userid' => $user->id]);
    paymentSetting('invite_pay_traffic_reward', '1');
    $node = new Node();
    $node->name = 'n';
    $node->password = bin2hex(random_bytes(16));
    $node->save();

    foreach ([$user, $free] as $inviter) {
        Reward::issueFirstPaymentReward($inviter->id);
    }

    ob_start();
    (new Tool(['xcat', 'Tool', 'resetBandwidth']))->resetBandwidth();
    ob_end_clean();
    $served = NodeService::usersOf($node->refresh())->pluck('id')->all();

    expect($served)->toContain($free->id)->not->toContain($user->id)
        ->and($link($user)->isValid())->toBeFalse()
        ->and($link($free)->isValid())->toBeTrue()
        ->and($user->refresh()->only(['transfer_enable', 'u']))->toBe(['transfer_enable' => 0, 'u' => 5])
        ->and($free->refresh()->transfer_enable)->toBeGreaterThan(0)
        ->and($free->u)->toBe(0);
})->with(['banned_manual', 'banned_detect']);
