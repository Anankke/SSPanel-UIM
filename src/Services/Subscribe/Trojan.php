<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\Config;
use App\Services\Node\NodeSpec;
use function rawurlencode;
use const PHP_EOL;

final class Trojan extends Base
{
    public function getContent($user): string
    {
        $links = '';
        //判断是否开启Trojan订阅
        if (! Config::obtain('enable_trojan_sub')) {
            return $links;
        }

        $nodes_raw = $this->nodes($user);

        foreach ($nodes_raw as $node_raw) {
            $spec = NodeSpec::of($node_raw);
            $node_custom_config = $spec->config;

            if ((int) $node_raw->sort === 14) {
                $trojan_port = $spec->clientPort();
                $host = $spec->host($node_raw, $user) ?? '';
                $allow_insecure = $node_custom_config['allow_insecure'] ?? false ? '1' : '0';
                $security = $node_custom_config['security'] ?? 'tls';
                $mux = $node_custom_config['mux'] ?? '0';
                $network = $node_custom_config['network'] ?? 'tcp';
                $transport_plugin = $node_custom_config['transport_plugin'] ?? '';
                $transport_method = $node_custom_config['transport_method'] ?? '';
                $over_http = $network === 'ws' || $network === 'httpupgrade';
                $path = $over_http ? $spec->path() : $node_custom_config['path'] ?? '';
                $transport_host = $over_http ? '&host=' . $spec->transportHost($host) : '';

                $links .= 'trojan://' . $user->uuid . '@' . $node_raw->server . ':' . $trojan_port . '?peer=' . $host . '&sni='
                    . $host . '&obfs=' . $transport_plugin . '&path=' . $path . $transport_host . '&mux=' . $mux . '&allowInsecure='
                    . $allow_insecure . '&insecure=' . $allow_insecure . '&obfsParam=' . $transport_method . '&type='
                    . $network . '&security=' . $security . '&serviceName=' . $spec->serviceName() . '#' . rawurlencode($node_raw->name) . PHP_EOL;
            }
        }

        return $links;
    }
}
