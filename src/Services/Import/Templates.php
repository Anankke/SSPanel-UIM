<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Services\AppProfile;
use function array_filter;
use function array_keys;
use function copy;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function is_file;
use function is_link;
use function is_string;
use function is_writable;
use function readlink;
use const BASE_PATH;

/**
 * Puts the templates of the old site where this one looks for its own.
 */
final readonly class Templates
{
    public function __construct(private string $root = BASE_PATH)
    {
    }

    /**
     * @return list<string> what the administrator has to know
     */
    public function add(OldTemplates $old): array
    {
        $notes = [];
        $statements = [];

        foreach (['Clash' => $old->clash, 'Stash' => $old->stash] as $client => $yaml) {
            $statements[$client] = $yaml === null ? null : ClashTemplate::toPhp($client, $yaml);

            if ($yaml !== null && $statements[$client] === null) {
                $notes[] = '没有带过来：旧站自己的 ' . $client . ' 模板，它不是能读的 YAML，或者里面没有 proxy-groups';
            }
        }

        $statements['sing-box'] = $old->sing_box === null ? null : SingBoxTemplate::toPhp($old->sing_box);
        $statements = array_filter($statements, is_string(...));

        if ($statements !== []) {
            $notes[] = $this->put(
                implode('、', array_keys($statements)),
                'appprofile.php',
                (new AppProfile($this->root))->with(implode('', $statements))
            );
        }

        if ($old->surge !== null) {
            $notes[] = $this->put('Surge', 'surge.conf', $old->surge);
        }

        if ($old->surfboard !== null) {
            $notes[] = $this->put('Surfboard', 'surfboard.conf', $old->surfboard);
        }

        foreach ($old->others as $client) {
            $notes[] = '没有带过来：旧站自己的 ' . $client . ' 模板，新站的写法不一样，要的话在 config/appprofile.php 里重新写';
        }

        return $notes;
    }

    private function put(string $client, string $name, string $content): string
    {
        $path = $this->root . '/config/' . $name;
        // In the Docker image it leads to the data volume, where there may be no such file yet.
        $path = is_link($path) ? (string) readlink($path) : $path;

        if (! is_writable(is_file($path) ? $path : dirname($path))) {
            return '写不了 config/' . $name . '，旧站自己的 ' . $client . ' 模板没有带过来';
        }

        if (is_file($path) && file_get_contents($path) !== $content) {
            copy($path, $path . '.bak');
        }

        file_put_contents($path, $content);

        return '旧站自己的 ' . $client . ' 模板已经放进 config/' . $name;
    }
}
