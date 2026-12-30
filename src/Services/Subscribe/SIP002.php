<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\Config;
use App\Services\Node\NodeSpec;
use function array_filter;
use function base64_encode;
use function implode;
use function rawurlencode;
use function rtrim;
use function str_contains;
use function str_starts_with;
use function strtr;
use const PHP_EOL;

final class SIP002 extends Base
{
    public function getContent($user): string
    {
        $links = '';
        //判断是否开启SS订阅
        if (! Config::obtain('enable_ss_sub')) {
            return $links;
        }

        $nodes_raw = $this->nodes($user);

        foreach ($nodes_raw as $node_raw) {
            $client = $this->shadowsocks($node_raw, $user);
            $plugin = NodeSpec::of($node_raw)->ssPlugin()->sip003();

            if ($client !== null && $plugin !== null) {
                $userinfo = rtrim(strtr(base64_encode($client['method'] . ':' . $client['password']), '+/', '-_'), '=');
                $host = (string) $node_raw->server;
                if (str_contains($host, ':') && ! str_starts_with($host, '[')) {
                    $host = '[' . $host . ']';
                }
                $plugin = implode(';', array_filter($plugin));
                $plugin_query = $plugin === '' ? '' : '/?plugin=' . rawurlencode($plugin);

                $links .= 'ss://' . $userinfo . '@' . $host . ':' . $client['port'] . $plugin_query . '#' .
                    rawurlencode($node_raw->name) . PHP_EOL;
            }
        }

        return $links;
    }
}
