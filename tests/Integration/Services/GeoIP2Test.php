<?php

declare(strict_types=1);

use App\Services\DB;
use App\Services\GeoIP2;
use App\Services\Health;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->downloaded = BASE_PATH . '/storage/geoip';
});

afterEach(function () {
    DB::connection()->rollBack();
    exec('rm -rf ' . escapeshellarg($this->downloaded));
});

it('reads the downloaded databases rather than the shipped ones', function () {
    $shipped = GeoIP2::builtAt();
    mkdir($this->downloaded . '/GeoLite2-City', 0700, true);
    file_put_contents($this->downloaded . '/GeoLite2-City/GeoLite2-City.mmdb', 'broken');
    siteSetting('maxmind_license_key', 'key');

    expect(Health::geoip()['status'])->toBe('error');

    copy(BASE_PATH . '/storage/GeoLite2-City/GeoLite2-City.mmdb', $this->downloaded . '/GeoLite2-City/GeoLite2-City.mmdb');

    expect(GeoIP2::builtAt())->toBe($shipped)
        ->and((new GeoIP2())->getCountry('8.8.8.8'))->not->toBeNull();
});

it('updates itself only where both the account and the key are filled in', function (string $account, string $key, bool $updates) {
    siteSetting('maxmind_account_id', $account);
    siteSetting('maxmind_license_key', $key);

    expect(GeoIP2::updatesItself())->toBe($updates);
})->with([['', '', false], ['', 'key', false], ['1', '', false], ['1', 'key', true]]);
