<?php

declare(strict_types=1);

use App\Services\Config\ClientConfig;

describe(
    'ClientConfig::getClients',
    function () {
        it(
            'links every displayed client download to a file that the download command saves',
            function () {
                $clients = json_decode(
                    file_get_contents(BASE_PATH.'/config/clients.json'),
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                )['clients'];

                $saved = [];
                foreach ($clients as $client) {
                    foreach ($client['downloads'] as $download) {
                        $saved[] = $download['saveName'];
                    }
                }

                $linked = [];
                foreach (ClientConfig::getClients('https://sub.test', 'Panel', false)['clients'] as $entries) {
                    foreach ($entries as $entry) {
                        if (str_starts_with($entry['downloadUrl'], '/clients/') === true) {
                            $linked[] = substr($entry['downloadUrl'], strlen('/clients/'));
                        }
                    }
                }

                expect($linked)->not->toBeEmpty();
                expect(array_values(array_diff($linked, $saved)))->toBe([]);
            }
        );
    }
);
