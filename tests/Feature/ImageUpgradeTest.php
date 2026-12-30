<?php

declare(strict_types=1);

use App\Command\Tool;
use App\Services\DB;
use App\Services\ImageUpgrade;

beforeEach(function () {
    require_once BASE_PATH . '/app/predefine.php';
    DB::init();
    DB::connection()->beginTransaction();
    $directory = BASE_PATH . '/storage/backups';
    is_dir($directory) || mkdir($directory, 0700);
    $this->path = 'storage/backups/test-' . bin2hex(random_bytes(4)) . '.zip';
    touch(BASE_PATH . '/' . $this->path);
});

afterEach(function () {
    ImageUpgrade::finish();
    ImageUpgrade::forget();
    DB::connection()->rollBack();
    unlink(BASE_PATH . '/' . $this->path);
});

it('knows the backup of an upgrade until the upgrade is finished', function () {
    expect(ImageUpgrade::backup())->toBeNull();

    ImageUpgrade::begin($this->path, '26.4.0');
    ob_start();
    (new Tool(['xcat', 'Tool', 'importSetting']))->boot();
    ob_end_clean();
    expect(ImageUpgrade::backup())->toBe($this->path);

    ImageUpgrade::finish();
    expect(ImageUpgrade::backup())->toBeNull();
});

it('restores the backup of an upgrade that is finished or has begun', function () {
    ImageUpgrade::begin($this->path, '26.4.0');
    $way = ['version' => '26.4.0', 'backup' => $this->path];

    expect(ImageUpgrade::wayBack('26.4.0'))->toBe($way);

    ImageUpgrade::finish();
    expect(ImageUpgrade::wayBack(VERSION))->toBe($way);
});

it('leaves the database alone if this upgrade has not begun to change it', function () {
    // The record is that of an earlier try, after which the site was open on the old version again.
    ImageUpgrade::begin($this->path, '26.4.0');
    ImageUpgrade::finish();

    expect(ImageUpgrade::wayBack('26.4.0'))->toBe(['version' => '26.4.0', 'backup' => null]);
});

it('goes nowhere without an upgrade', function () {
    expect(ImageUpgrade::wayBack(VERSION))->toBeNull()
        ->and(ImageUpgrade::wayBack(''))->toBeNull();
});
