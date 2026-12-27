<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\DB;
use App\Services\Subscribe;
use Ramsey\Uuid\Uuid;

beforeEach(function () {
    DB::connection()->beginTransaction();
    $this->env = $_ENV;
    // The subscription templates are not part of the test config, load the shipped example profile.
    \App\Services\AppProfile::get('Clash_Config');
    $this->profile = static fn (User $user): array => yaml_parse(Subscribe::getContent($user, 'clash'));
});

afterEach(function () {
    $_ENV = $this->env;
    DB::connection()->rollBack();
});

it('is local and has a secret of its own for each user', function () {
    $user = User::find(paymentUser('0')->id);
    $other = clone $user;
    $other->uuid = Uuid::uuid4()->toString();
    $profile = ($this->profile)($user);

    expect($profile['external-controller'])->toStartWith('127.0.0.1:')
        ->and($profile['secret'])->toMatch('/\A[0-9a-f]{32}\z/')
        ->and(($this->profile)($user)['secret'])->toBe($profile['secret'])
        ->and(($this->profile)($other)['secret'])->not->toBe($profile['secret']);
});

it('follows the profile of the site', function (array $control, ?string $secret) {
    unset($_ENV['Clash_Config']['external-controller']);
    $_ENV['Clash_Config'] += $control;
    $profile = ($this->profile)(User::find(paymentUser('0')->id));

    expect($profile['secret'] ?? null)->toBe($secret);
})->with([
    'no control port' => [[], null],
    'a secret already set' => [['external-controller' => '0.0.0.0:9090', 'secret' => 'chosen'], 'chosen'],
]);

it('follows the default control address, and keeps one that the site chose', function (string $own, string $served) {
    $_ENV['Clash_Config']['external-controller'] = $own;

    expect(($this->profile)(User::find(paymentUser('0')->id))['external-controller'])->toBe($served);
})->with([
    ['0.0.0.0:9091', '127.0.0.1:9091'],
    ['0.0.0.0:9090', '127.0.0.1:9090'],
    ['0.0.0.0:9999', '0.0.0.0:9999'],
    ['192.0.2.1:9091', '192.0.2.1:9091'],
]);

it('gives a secret to a profile that has an empty one', function () {
    $_ENV['Clash_Config']['secret'] = '';

    expect(($this->profile)(User::find(paymentUser('0')->id))['secret'])->toMatch('/\A[0-9a-f]{32}\z/');
});
