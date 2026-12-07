<?php

declare(strict_types=1);

use Smarty\Smarty;

it(
    'offers Clash and sing-box subscription copy buttons only when the client cards are hidden',
    function (bool $displayClients) {
        $source = file_get_contents(BASE_PATH.'/resources/views/tabler/user/index.tpl');
        expect($source)->toBeString();

        $start = strpos($source, '<h5 class="mb-2">高级订阅格式</h5>');
        $end = strpos($source, '查看连接信息');
        expect($start)->toBeInt();
        expect($end)->toBeInt();

        $length = $end - $start;
        $fragment = substr($source, $start, $length);

        $compileDir = sys_get_temp_dir().'/sspanel-user-index-'.bin2hex(random_bytes(8));
        mkdir($compileDir, 0700);

        try {
            $smarty = new Smarty();
            $smarty->setCompileDir($compileDir);
            $smarty->assign('UniversalSub', 'https://sub.example.invalid/sub/token');

            $publicSetting = ['display_clients' => $displayClients, 'enable_ss_sub' => true, 'enable_v2_sub' => true, 'enable_trojan_sub' => true];
            $smarty->assign('public_setting', $publicSetting);

            $rendered = $smarty->fetch('string:'.$fragment);
        } finally {
            $files = glob($compileDir.'/*') ?: [];
            foreach ($files as $file) {
                if (is_file($file) && dirname($file) === $compileDir) {
                    unlink($file);
                }
            }

            rmdir($compileDir);
        }

        expect($rendered)->toContain('data-clipboard-text="https://sub.example.invalid/sub/token/json"');

        foreach (['clash', 'singbox'] as $subtype) {
            $button = 'data-clipboard-text="https://sub.example.invalid/sub/token/'.$subtype.'"';

            if ($displayClients === true) {
                expect($rendered)->not->toContain($button);
            } else {
                expect($rendered)->toContain($button);
            }
        }
    }
)->with(['display_clients on' => [true], 'display_clients off' => [false]]);
