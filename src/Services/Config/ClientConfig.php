<?php

declare(strict_types=1);

namespace App\Services\Config;

final class ClientConfig
{
    private static ?array $config = null;

    public static function getClients(string $sub, string $name, bool $r2, string $query = ''): array
    {
        if (self::$config === null) {
            $file = BASE_PATH . '/config/client_display.json';
            if (! is_readable($file)) {
                throw new \RuntimeException("Client config file not found: {$file}");
            }

            $content = file_get_contents($file);
            if ($content === false) {
                throw new \RuntimeException("Failed to read client config file: {$file}");
            }

            try {
                self::$config = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new \RuntimeException('Invalid JSON in client config file: ' . $e->getMessage());
            }
        }

        $result = [];
        foreach (self::$config['clients'] as $client) {
            foreach ($client['platforms'] as $platform => $data) {
                $result[$platform][] = [
                    'name' => $client['name'],
                    'description' => $data['desc'] ?? $client['description'],
                    'format' => $client['format'],
                    'importUrl' => str_replace(
                        ['{sub}', '{base64}', '{urlencoded}', '{name}'],
                        [
                            $sub,
                            rtrim(strtr(base64_encode($sub . '/' . $client['format'] . $query), '+/', '-_'), '='),
                            rawurlencode($sub . '/' . $client['format'] . $query),
                            rawurlencode($name),
                        ],
                        self::withQuery($data['importUrl'] ?? $client['importUrl'], $query)
                    ),
                    'downloadUrl' => $data['storeUrl'] ??
                        (isset($data['ext']) ? ($r2 ? '/user' : '') . '/clients/' . ($data['file'] ?? str_replace(' ', '.', $client['name'])) . ".{$data['ext']}" : ''),
                    'isAppStore' => isset($data['storeUrl']),
                ];
            }
        }

        return ['clients' => $result, 'icons' => self::$config['icons']];
    }

    public static function getSaveName(array $download): string
    {
        return $download['saveName'] !== '' ? $download['saveName'] : $download['sourceName'];
    }

    public static function isDownloadable(string $fileName): bool
    {
        $clients = json_decode(file_get_contents(BASE_PATH . '/config/clients.json'), true);

        foreach ($clients['clients'] as $client) {
            foreach ($client['downloads'] as $download) {
                if (self::getSaveName($download) === $fileName) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function withQuery(string $template, string $query): string
    {
        return $query === '' ? $template : (string) preg_replace_callback(
            '~(\{sub\}(?:(?!%(?:3F|26|23))[^?&#])*+)(\?|%3F)?~i',
            static fn (array $match): string => $match[1] . $query . (isset($match[2]) ? '%26' : ''),
            $template
        );
    }
}
