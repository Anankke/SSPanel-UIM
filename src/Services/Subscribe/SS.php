<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\Config;
use App\Services\Node\NodeSpec;
use function base64_encode;
use function rawurlencode;
use function rtrim;
use function strtr;
use const PHP_EOL;

final class SS extends Base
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

            if ($client !== null && ! NodeSpec::of($node_raw)->hasSsPlugin()) {
                $plain = $client['method'] . ':' . $client['password'] . '@' . $node_raw->server . ':' . $client['port'];
                $links .= 'ss://' . rtrim(strtr(base64_encode($plain), '+/', '-_'), '=') . '#' .
                    rawurlencode($node_raw->name) . PHP_EOL;
            }
        }

        return $links;
    }
}
