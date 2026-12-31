<?php

declare(strict_types=1);

use App\Services\Config\ClientConfig;

it('links every download to a file that the download command saves', function () {
    $programs = json_decode(file_get_contents(BASE_PATH . '/config/clients.json'), true)['clients'];
    $downloads = array_merge(...array_column($programs, 'downloads'));
    $sources = array_column($downloads, 'sourceName');
    $linked = [];

    foreach (array_merge(...array_values(ClientConfig::getClients('https://sub.test', 'Panel', false)['clients'])) as $client) {
        if (str_starts_with($client['downloadUrl'], '/clients/')) {
            $linked[] = basename($client['downloadUrl']);
        }
    }

    expect($linked)->not->toBe([])
        ->and(array_diff($linked, array_column($downloads, 'saveName')))->toBe([])
        ->and($sources)->toBe(array_map(trim(...), $sources));
});
