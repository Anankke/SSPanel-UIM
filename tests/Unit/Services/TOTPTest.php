<?php

use App\Models\User;
use App\Services\DB;
use App\Services\MFA\TOTP;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
});

afterEach(fn () => DB::connection()->rollBack());

it('names the site and the account in the address of the QR code', function (string $site, string $label, ?string $issuer) {
    siteSetting('appName', $site);
    $user = new User();
    $user->email = 'test@example.com';
    $url = parse_url(TOTP::url($user, 'JBSWY3DPEHPK3PXP'));
    parse_str($url['query'], $query);

    expect($url['scheme'] . '://' . $url['host'])->toBe('otpauth://totp')
        ->and(rawurldecode(ltrim($url['path'], '/')))->toBe($label)
        ->and($query['secret'])->toBe('JBSWY3DPEHPK3PXP')
        ->and($query['issuer'] ?? null)->toBe($issuer);
})->with([
    ['Test', 'Test:test@example.com', 'Test'],
    ['我的站', '我的站:test@example.com', '我的站'],
    ['Test: one', 'Test  one:test@example.com', 'Test  one'],
    ['', 'test@example.com', null],
    [':', 'test@example.com', null],
]);
