<?php

declare(strict_types=1);

use App\Services\ImageUpgrade;

it('upgrades a site with and without a pinned version', function (string $before, string $after) {
    $directory = sys_get_temp_dir() . '/' . bin2hex(random_bytes(8));
    mkdir($directory);
    file_put_contents($directory . '/.env', "SSPANEL_BASE_URL=https://panel.example.com\n{$before}\nSSPANEL_KEY=1\n");

    exec('cd ' . $directory . ' && docker() { echo "$*"; } && ' . ImageUpgrade::command('27.0.0'), $ran, $code);

    expect($code)->toBe(0)
        ->and($ran)->toBe(['compose pull', 'compose up -d'])
        ->and(file_get_contents($directory . '/.env'))
        ->toBe("SSPANEL_BASE_URL=https://panel.example.com\n{$after}\nSSPANEL_KEY=1\n");

    unlink($directory . '/.env');
    rmdir($directory);
})->with([
    'pinned' => ['SSPANEL_VERSION=26.4.0', 'SSPANEL_VERSION=27.0.0'],
    'quoted' => ['SSPANEL_VERSION="26.4.0" # tested', 'SSPANEL_VERSION=27.0.0'],
    'exported' => ['export SSPANEL_VERSION = 26.4.0', 'export SSPANEL_VERSION =27.0.0'],
    'the placeholder of the README' => ['SSPANEL_VERSION=<新版本号>', 'SSPANEL_VERSION=27.0.0'],
    'commented out' => ['# SSPANEL_VERSION=26.4.0', '# SSPANEL_VERSION=26.4.0'],
    'latest' => ['SSPANEL_VERSION=latest', 'SSPANEL_VERSION=latest'],
    'not there' => ['SSPANEL_HTTP_PORT=80', 'SSPANEL_HTTP_PORT=80'],
]);
