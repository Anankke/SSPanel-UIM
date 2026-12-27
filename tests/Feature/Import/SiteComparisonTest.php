<?php

declare(strict_types=1);

use App\Controllers\Admin\NodeController;
use App\Models\Config;
use App\Models\Link;
use App\Models\Node;
use App\Models\SubscribeLog;
use App\Models\User;
use App\Services\DB;
use App\Services\Import\Access;
use App\Services\Import\Comparison;
use App\Services\Import\ImportRefused;
use App\Services\Import\Nodes;
use App\Services\Import\People;
use App\Services\Import\SiteAnswers;
use App\Services\Import\SiteComparison;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Tests\Fixtures\OldPanel;

const OLD_REALITY = [
    'server_name' => 'www.microsoft.com', 'server_port' => '443', 'public_key' => 'HWH9nUGVLDNKHvkt2zFipT5b1d_o0jhi_HGHcNfxrBE',
    'private_key' => 'z6XFJkiZ-teqvqBjqOt0_mT9JdmJcaNOk5hF7XFhNvU', 'short_id' => '02fe39be', 'fingerprint' => 'chrome', 'allow_insecure' => '0',
];
const OLD_REALITY_PROXY = [
    'tls' => true, 'skip-cert-verify' => false, 'client-fingerprint' => 'chrome', 'servername' => 'www.microsoft.com',
    'reality-opts' => ['public-key' => 'HWH9nUGVLDNKHvkt2zFipT5b1d_o0jhi_HGHcNfxrBE', 'short-id' => '02fe39be', 'support-x25519mlkem768' => true],
];

/**
 * What V2Board 1.7.4 and the wyx2685 fork answered for nodes of each kind, 2026-12-25
 */
dataset('old nodes', [
    'single-port Shadowsocks on a port range' => ['shadowsocks', ['cipher' => 'aes-128-gcm', 'port' => '30000-30100'],
        ['cipher' => 'aes-128-gcm', 'obfs' => null, 'obfs_settings' => null],
        ['type' => 'ss', 'port' => 30034, 'cipher' => 'aes-128-gcm', 'password' => '{uuid}']],
    'Shadowsocks 2022' => ['shadowsocks', ['cipher' => '2022-blake3-aes-128-gcm', 'created_at' => 1650259203],
        ['cipher' => '2022-blake3-aes-128-gcm', 'obfs' => null, 'server_key' => 'OWVjNGNlNDcwMTg4MWU3Mw=='],
        ['type' => 'ss', 'cipher' => '2022-blake3-aes-128-gcm', 'password' => 'OWVjNGNlNDcwMTg4MWU3Mw==:{uuid16}']],
    'VMess over TCP' => ['vmess', ['network' => 'tcp', 'tls' => 0],
        ['network' => 'tcp', 'networkSettings' => null, 'tls' => 0],
        ['type' => 'vmess', 'uuid' => '{uuid}', 'alterId' => 0, 'cipher' => 'auto']],
    'VMess with an HTTP header' => ['vmess', ['network' => 'tcp', 'tls' => 0, 'networkSettings' => ['header' => ['type' => 'http', 'request' => ['path' => ['/'], 'headers' => ['Host' => ['www.example.com']]]]]],
        ['network' => 'tcp', 'networkSettings' => ['header' => ['type' => 'http', 'request' => ['path' => ['/'], 'headers' => ['Host' => ['www.example.com']]]]], 'tls' => 0],
        ['type' => 'vmess', 'uuid' => '{uuid}', 'cipher' => 'auto', 'network' => 'http', 'http-opts' => ['headers' => ['Host' => ['www.example.com']], 'path' => ['/']]]],
    'the same in a subscription of 1.7.4' => ['vmess', ['network' => 'tcp', 'tls' => 0, 'networkSettings' => ['header' => ['type' => 'http', 'request' => ['path' => ['/'], 'headers' => ['Host' => ['www.example.com']]]]]],
        ['network' => 'tcp', 'networkSettings' => ['header' => ['type' => 'http', 'request' => ['path' => ['/'], 'headers' => ['Host' => ['www.example.com']]]]], 'tls' => 0],
        ['type' => 'vmess', 'uuid' => '{uuid}', 'cipher' => 'auto', 'network' => 'http', 'http-opts' => ['path' => '/']]],
    'VMess over WebSocket with TLS' => ['vmess', ['network' => 'ws', 'tls' => 1, 'networkSettings' => ['path' => '/ws?ed=2048', 'headers' => ['Host' => 'vm.example.com']], 'tlsSettings' => ['serverName' => 'vm.example.com', 'allowInsecure' => 1]],
        ['network' => 'ws', 'networkSettings' => ['path' => '/ws?ed=2048', 'headers' => ['Host' => 'vm.example.com']], 'tls' => 1],
        ['type' => 'vmess', 'uuid' => '{uuid}', 'cipher' => 'auto', 'tls' => true, 'skip-cert-verify' => true, 'servername' => 'vm.example.com', 'network' => 'ws', 'ws-opts' => ['path' => '/ws?ed=2048', 'headers' => ['Host' => 'vm.example.com']]]],
    'VMess behind a domain front, PROXY protocol on' => ['vmess', ['network' => 'ws', 'tls' => 1, 'networkSettings' => ['path' => '/ws', 'headers' => ['Host' => 'hidden.example.com'], 'acceptProxyProtocol' => true], 'tlsSettings' => ['serverName' => 'front.example.com']],
        ['network' => 'ws', 'networkSettings' => ['path' => '/ws', 'headers' => ['Host' => 'hidden.example.com'], 'acceptProxyProtocol' => true], 'tls' => 1],
        ['type' => 'vmess', 'uuid' => '{uuid}', 'cipher' => 'auto', 'tls' => true, 'servername' => 'front.example.com', 'network' => 'ws', 'ws-opts' => ['path' => '/ws', 'headers' => ['Host' => 'hidden.example.com']]]],
    'VMess over WebSocket with TLS and no Host, at an IP address' => ['vmess', ['host' => '192.0.2.1', 'network' => 'ws', 'tls' => 1, 'networkSettings' => ['path' => '/ws'], 'tlsSettings' => ['serverName' => 'vm.example.com']],
        ['network' => 'ws', 'networkSettings' => ['path' => '/ws'], 'tls' => 1],
        ['type' => 'vmess', 'uuid' => '{uuid}', 'cipher' => 'auto', 'tls' => true, 'servername' => 'vm.example.com', 'network' => 'ws', 'ws-opts' => ['path' => '/ws']]],
    'VLESS the same way' => ['vless', ['host' => '192.0.2.1', 'network' => 'ws', 'tls' => 1, 'network_settings' => ['path' => '/ws'], 'tls_settings' => ['server_name' => 'vl.example.com']],
        ['network' => 'ws', 'networkSettings' => ['path' => '/ws'], 'tls' => 1, 'flow' => null, 'tls_settings' => ['server_name' => 'vl.example.com']],
        ['type' => 'vless', 'uuid' => '{uuid}', 'tls' => true, 'client-fingerprint' => 'chrome', 'servername' => 'vl.example.com', 'network' => 'ws', 'ws-opts' => ['path' => '/ws']]],
    'VMess over gRPC' => ['vmess', ['network' => 'grpc', 'tls' => 0, 'networkSettings' => ['serviceName' => 'grpc5']],
        ['network' => 'grpc', 'networkSettings' => ['serviceName' => 'grpc5'], 'tls' => 0],
        ['type' => 'vmess', 'uuid' => '{uuid}', 'cipher' => 'auto', 'network' => 'grpc', 'grpc-opts' => ['grpc-service-name' => 'grpc5']]],
    'Trojan' => ['trojan', ['server_name' => 'tj.example.com'],
        ['host' => 'old.example.com', 'server_name' => 'tj.example.com'],
        ['type' => 'trojan', 'password' => '{uuid}', 'sni' => 'tj.example.com']],
    'Trojan without a name' => ['trojan', ['allow_insecure' => 1, 'network' => null],
        ['host' => 'old.example.com', 'network' => null, 'networkSettings' => null, 'server_name' => null],
        ['type' => 'trojan', 'password' => '{uuid}', 'sni' => '', 'skip-cert-verify' => true]],
    'Trojan over WebSocket' => ['trojan', ['server_name' => 'tj.example.com', 'network' => 'ws', 'network_settings' => ['path' => '/tj', 'headers' => ['Host' => 'cdn.example.com']]],
        ['host' => 'old.example.com', 'network' => 'ws', 'networkSettings' => ['path' => '/tj', 'headers' => ['Host' => 'cdn.example.com']], 'server_name' => 'tj.example.com'],
        ['type' => 'trojan', 'password' => '{uuid}', 'sni' => 'tj.example.com', 'skip-cert-verify' => false, 'network' => 'ws', 'ws-opts' => ['path' => '/tj', 'headers' => ['Host' => 'cdn.example.com']]]],
    'Trojan over WebSocket and no Host' => ['trojan', ['server_name' => 'tj.example.com', 'network' => 'ws', 'network_settings' => ['path' => '/tj']],
        ['host' => 'old.example.com', 'network' => 'ws', 'networkSettings' => ['path' => '/tj'], 'server_name' => 'tj.example.com'],
        ['type' => 'trojan', 'password' => '{uuid}', 'sni' => 'tj.example.com', 'skip-cert-verify' => false, 'network' => 'ws', 'ws-opts' => ['path' => '/tj']]],
    'Trojan over gRPC' => ['trojan', ['server_name' => 'tj.example.com', 'network' => 'grpc', 'network_settings' => ['serviceName' => 'tj6']],
        ['host' => 'old.example.com', 'network' => 'grpc', 'networkSettings' => ['serviceName' => 'tj6'], 'server_name' => 'tj.example.com'],
        ['type' => 'trojan', 'password' => '{uuid}', 'sni' => 'tj.example.com', 'skip-cert-verify' => false, 'network' => 'grpc', 'grpc-opts' => ['grpc-service-name' => 'tj6']]],
    'Hysteria 2 without limits' => ['hysteria', ['version' => 2, 'up_mbps' => 0, 'down_mbps' => 0, 'server_name' => 'hy.example.com', 'insecure' => 0],
        ['version' => 2, 'host' => 'old.example.com', 'server_name' => 'hy.example.com', 'up_mbps' => 0, 'down_mbps' => 0, 'ignore_client_bandwidth' => true, 'obfs' => null, 'obfs-password' => null],
        ['type' => 'hysteria2', 'password' => '{uuid}', 'skip-cert-verify' => false, 'sni' => 'hy.example.com']],
    'Hysteria 2 with limits, obfuscation and port hopping' => ['hysteria', ['version' => 2, 'port' => '22000-22100', 'up_mbps' => 500, 'down_mbps' => 400, 'server_name' => 'hy.example.com', 'insecure' => 1, 'obfs' => 'salamander', 'obfs_password' => 'secret'],
        ['version' => 2, 'host' => 'old.example.com', 'server_name' => 'hy.example.com', 'up_mbps' => 500, 'down_mbps' => 400, 'ignore_client_bandwidth' => false, 'obfs' => 'salamander', 'obfs-password' => 'secret'],
        ['type' => 'hysteria2', 'port' => 22000, 'ports' => '22000-22100', 'mport' => '22000-22100', 'password' => '{uuid}', 'skip-cert-verify' => true, 'sni' => 'hy.example.com', 'obfs' => 'salamander', 'obfs-password' => 'secret']],
    'VLESS over WebSocket with TLS' => ['vless', ['tls' => 1, 'tls_settings' => ['server_name' => 'vl.example.com', 'allow_insecure' => '0', 'fingerprint' => 'chrome'], 'network' => 'ws', 'network_settings' => ['path' => '/vl', 'headers' => ['Host' => 'cdn.example.com']]],
        ['network' => 'ws', 'networkSettings' => ['path' => '/vl', 'headers' => ['Host' => 'cdn.example.com']], 'tls' => 1, 'flow' => null, 'tls_settings' => ['server_name' => 'vl.example.com', 'allow_insecure' => '0', 'fingerprint' => 'chrome'], 'encryption' => null, 'encryption_settings' => null],
        ['type' => 'vless', 'uuid' => '{uuid}', 'tls' => true, 'skip-cert-verify' => false, 'client-fingerprint' => 'chrome', 'servername' => 'vl.example.com', 'network' => 'ws', 'ws-opts' => ['path' => '/vl', 'headers' => ['Host' => 'cdn.example.com']]]],
    'VLESS over XHTTP' => ['vless', ['tls' => 1, 'tls_settings' => ['server_name' => 'vl.example.com'], 'network' => 'xhttp', 'network_settings' => ['path' => '/vl', 'host' => 'vl.example.com', 'mode' => 'stream-up', 'extra' => ['xPaddingBytes' => '100-1000']]],
        ['network' => 'xhttp', 'networkSettings' => ['path' => '/vl', 'host' => 'vl.example.com', 'mode' => 'stream-up', 'extra' => ['xPaddingBytes' => '100-1000']], 'tls' => 1, 'flow' => null, 'tls_settings' => ['server_name' => 'vl.example.com'], 'encryption' => null],
        ['type' => 'vless', 'uuid' => '{uuid}', 'tls' => true, 'skip-cert-verify' => false, 'client-fingerprint' => 'chrome', 'servername' => 'vl.example.com', 'network' => 'xhttp', 'xhttp-opts' => ['path' => '/vl', 'host' => 'vl.example.com', 'mode' => 'stream-up']]],
    'VLESS with REALITY' => ['vless', ['tls' => 2, 'tls_settings' => OLD_REALITY, 'flow' => 'xtls-rprx-vision', 'network' => 'tcp'],
        ['network' => 'tcp', 'networkSettings' => null, 'tls' => 2, 'flow' => 'xtls-rprx-vision', 'tls_settings' => OLD_REALITY, 'encryption' => null],
        ['type' => 'vless', 'uuid' => '{uuid}', 'flow' => 'xtls-rprx-vision'] + OLD_REALITY_PROXY],
    'VLESS with encryption' => ['vless', ['tls' => 0, 'flow' => 'xtls-rprx-vision', 'network' => 'tcp', 'encryption' => 'mlkem768x25519plus', 'encryption_settings' => ['mode' => 'native', 'rtt' => '0rtt', 'ticket' => '600s', 'server_padding' => '100-111-1111', 'client_padding' => '75-0-111', 'private_key' => 'f5cZBRbefuXeQF6F0-sXaynmued41La8sBcDWqMDBCs', 'password' => 'ATjivS2FmVs4XnBi-De8htZAPAzHavTxcQsMHps2JVk']],
        ['network' => 'tcp', 'networkSettings' => null, 'tls' => 0, 'flow' => 'xtls-rprx-vision', 'tls_settings' => null, 'encryption' => 'mlkem768x25519plus', 'encryption_settings' => ['mode' => 'native', 'rtt' => '0rtt', 'ticket' => '600s', 'server_padding' => '100-111-1111', 'client_padding' => '75-0-111', 'private_key' => 'f5cZBRbefuXeQF6F0-sXaynmued41La8sBcDWqMDBCs', 'password' => 'ATjivS2FmVs4XnBi-De8htZAPAzHavTxcQsMHps2JVk']],
        ['type' => 'vless', 'uuid' => '{uuid}', 'flow' => 'xtls-rprx-vision', 'encryption' => 'mlkem768x25519plus.native.0rtt.75-0-111.ATjivS2FmVs4XnBi-De8htZAPAzHavTxcQsMHps2JVk']],
    'AnyTLS' => ['anytls', ['server_name' => 'at.example.com', 'insecure' => 1, 'padding_scheme' => ['stop=8', '0=30-30']],
        ['server_name' => 'at.example.com', 'padding_scheme' => ['stop=8', '0=30-30']],
        ['type' => 'anytls', 'password' => '{uuid}', 'client-fingerprint' => 'chrome', 'alpn' => ['h2', 'http/1.1'], 'sni' => 'at.example.com', 'skip-cert-verify' => true]],
    'v2node with VMess' => ['v2node', ['protocol' => 'vmess', 'listen_ip' => '::', 'tls' => 1, 'tls_settings' => ['server_name' => 'vn.example.com', 'cert_mode' => 'dns', 'provider' => 'cloudflare', 'dns_env' => 'CF_TOKEN=x'], 'network' => 'ws', 'network_settings' => ['path' => '/vn', 'headers' => ['Host' => 'vn.example.com']], 'up_mbps' => 0, 'down_mbps' => 0],
        ['listen_ip' => '::', 'network' => 'ws', 'network_settings' => ['path' => '/vn', 'headers' => ['Host' => 'vn.example.com']], 'protocol' => 'vmess', 'tls' => 1, 'tls_settings' => ['server_name' => 'vn.example.com', 'cert_mode' => 'dns', 'provider' => 'cloudflare', 'dns_env' => 'CF_TOKEN=x'], 'ignore_client_bandwidth' => true],
        ['type' => 'vmess', 'uuid' => '{uuid}', 'cipher' => 'auto', 'tls' => true, 'network' => 'ws', 'ws-opts' => ['path' => '/vn', 'headers' => ['Host' => 'vn.example.com']]]],
    'v2node with Hysteria 2' => ['v2node', ['protocol' => 'hysteria2', 'tls' => 1, 'tls_settings' => ['server_name' => 'vn.example.com', 'allow_insecure' => '0'], 'network' => 'tcp', 'up_mbps' => 200, 'down_mbps' => 0, 'obfs' => 'salamander', 'obfs_password' => 'secret'],
        ['listen_ip' => '0.0.0.0', 'network' => 'tcp', 'network_settings' => null, 'protocol' => 'hysteria2', 'tls' => 1, 'tls_settings' => ['server_name' => 'vn.example.com', 'allow_insecure' => '0'], 'up_mbps' => 200, 'down_mbps' => 0, 'obfs' => 'salamander', 'obfs_password' => 'secret', 'ignore_client_bandwidth' => false],
        ['type' => 'hysteria2', 'password' => '{uuid}', 'skip-cert-verify' => false, 'sni' => 'vn.example.com', 'obfs' => 'salamander', 'obfs-password' => 'secret']],
    'v2node with REALITY' => ['v2node', ['protocol' => 'vless', 'tls' => 2, 'tls_settings' => OLD_REALITY, 'flow' => 'xtls-rprx-vision', 'network' => 'tcp'],
        ['listen_ip' => '0.0.0.0', 'network' => 'tcp', 'network_settings' => null, 'protocol' => 'vless', 'tls' => 2, 'tls_settings' => OLD_REALITY, 'encryption' => null, 'flow' => 'xtls-rprx-vision'],
        ['type' => 'vless', 'uuid' => '{uuid}', 'flow' => 'xtls-rprx-vision'] + OLD_REALITY_PROXY],
]);

/**
 * What Xboard answered, 2026-12-25
 */
dataset('Xboard nodes', [
    'Shadowsocks 2022' => ['shadowsocks', ['cipher' => '2022-blake3-aes-128-gcm'],
        ['protocol' => 'shadowsocks', 'network' => null, 'networkSettings' => null, 'cipher' => '2022-blake3-aes-128-gcm', 'plugin' => null, 'server_key' => 'OWVjNGNlNDcwMTg4MWU3Mw=='],
        ['type' => 'ss', 'cipher' => '2022-blake3-aes-128-gcm', 'password' => 'OWVjNGNlNDcwMTg4MWU3Mw==:{uuid16}'], ['created_at' => '2022-04-18 13:20:03']],
    'VMess with a fingerprint' => ['vmess', ['tls' => 1, 'network' => 'ws', 'network_settings' => ['path' => '/ws', 'headers' => ['Host' => 'vm.example.com']], 'tls_settings' => ['server_name' => 'vm.example.com', 'allow_insecure' => false], 'utls' => ['enabled' => true, 'fingerprint' => 'firefox']],
        ['protocol' => 'vmess', 'network' => 'ws', 'networkSettings' => ['path' => '/ws', 'headers' => ['Host' => 'vm.example.com']], 'tls' => 1, 'tls_settings' => ['server_name' => 'vm.example.com', 'allow_insecure' => false, 'ech' => null], 'multiplex' => null],
        ['type' => 'vmess', 'uuid' => '{uuid}', 'alterId' => 0, 'cipher' => 'auto', 'tls' => true, 'skip-cert-verify' => false, 'servername' => 'vm.example.com', 'client-fingerprint' => 'firefox', 'network' => 'ws', 'ws-opts' => ['path' => '/ws', 'headers' => ['Host' => 'vm.example.com']]]],
    'VMess over HTTPUpgrade' => ['vmess', ['tls' => 0, 'network' => 'httpupgrade', 'network_settings' => ['path' => '/up', 'host' => 'vm.example.com']],
        ['protocol' => 'vmess', 'network' => 'httpupgrade', 'networkSettings' => ['path' => '/up', 'host' => 'vm.example.com'], 'tls' => 0, 'tls_settings' => null],
        ['type' => 'vmess', 'uuid' => '{uuid}', 'cipher' => 'auto', 'network' => 'ws', 'ws-opts' => ['v2ray-http-upgrade' => true, 'path' => '/up', 'headers' => ['Host' => 'vm.example.com']]]],
    'VLESS without a fingerprint' => ['vless', ['tls' => 1, 'network' => 'tcp', 'tls_settings' => ['server_name' => 'vl.example.com']],
        ['protocol' => 'vless', 'network' => 'tcp', 'networkSettings' => null, 'tls' => 1, 'flow' => null, 'decryption' => null, 'tls_settings' => ['server_name' => 'vl.example.com']],
        ['type' => 'vless', 'uuid' => '{uuid}', 'alterId' => 0, 'cipher' => 'auto', 'flow' => null, 'encryption' => 'none', 'tls' => true, 'skip-cert-verify' => false, 'servername' => 'vl.example.com', 'network' => 'tcp']],
    'VLESS with REALITY' => ['vless', ['tls' => 2, 'network' => 'tcp', 'flow' => 'xtls-rprx-vision', 'reality_settings' => array_diff_key(OLD_REALITY, ['fingerprint' => 0]), 'utls' => ['enabled' => true]],
        ['protocol' => 'vless', 'network' => 'tcp', 'networkSettings' => null, 'tls' => 2, 'flow' => 'xtls-rprx-vision', 'tls_settings' => array_diff_key(OLD_REALITY, ['fingerprint' => 0])],
        ['type' => 'vless', 'uuid' => '{uuid}', 'cipher' => 'auto', 'flow' => 'xtls-rprx-vision', 'encryption' => 'none', 'reality-opts' => ['public-key' => 'HWH9nUGVLDNKHvkt2zFipT5b1d_o0jhi_HGHcNfxrBE', 'short-id' => '02fe39be']] + OLD_REALITY_PROXY],
    'VLESS with encryption' => ['vless', ['tls' => 0, 'network' => 'tcp', 'flow' => 'xtls-rprx-vision', 'encryption' => ['enabled' => true, 'encryption' => 'mlkem768x25519plus.native.0rtt.ATjivS2FmVs4XnBi-De8htZAPAzHavTxcQsMHps2JVk', 'decryption' => 'mlkem768x25519plus.native.600s.f5cZBRbefuXeQF6F0-sXaynmued41La8sBcDWqMDBCs']],
        ['protocol' => 'vless', 'network' => 'tcp', 'networkSettings' => null, 'tls' => 0, 'flow' => 'xtls-rprx-vision', 'decryption' => 'mlkem768x25519plus.native.600s.f5cZBRbefuXeQF6F0-sXaynmued41La8sBcDWqMDBCs', 'tls_settings' => null],
        ['type' => 'vless', 'uuid' => '{uuid}', 'cipher' => 'auto', 'flow' => 'xtls-rprx-vision', 'encryption' => 'mlkem768x25519plus.native.0rtt.ATjivS2FmVs4XnBi-De8htZAPAzHavTxcQsMHps2JVk', 'tls' => false, 'network' => 'tcp']],
    'Trojan with a fingerprint' => ['trojan', ['tls' => 1, 'network' => 'tcp', 'tls_settings' => ['server_name' => 'tj.example.com', 'allow_insecure' => true], 'utls' => ['enabled' => true, 'fingerprint' => 'safari']],
        ['protocol' => 'trojan', 'network' => 'tcp', 'networkSettings' => null, 'host' => 'old.example.com', 'server_name' => 'tj.example.com', 'tls' => 1, 'tls_settings' => ['server_name' => 'tj.example.com', 'allow_insecure' => true]],
        ['type' => 'trojan', 'password' => '{uuid}', 'skip-cert-verify' => true, 'sni' => 'tj.example.com', 'client-fingerprint' => 'safari', 'network' => 'tcp']],
    'Hysteria 2 with a password that is not in use' => ['hysteria', ['version' => 2, 'bandwidth' => ['up' => null, 'down' => null], 'obfs' => ['open' => false, 'type' => 'salamander', 'password' => 'unused'], 'tls' => ['server_name' => 'hy.example.com']],
        ['protocol' => 'hysteria', 'network' => null, 'networkSettings' => null, 'version' => 2, 'host' => 'old.example.com', 'server_name' => 'hy.example.com', 'up_mbps' => 0, 'down_mbps' => 0, 'obfs' => null, 'obfs-password' => 'unused'],
        ['type' => 'hysteria2', 'password' => '{uuid}', 'sni' => 'hy.example.com', 'up' => null, 'down' => null, 'skip-cert-verify' => false]],
    'Hysteria 2 with port hopping' => ['hysteria', ['version' => 2, 'bandwidth' => ['up' => 500, 'down' => 400], 'obfs' => ['open' => true, 'type' => 'salamander', 'password' => 'secret'], 'tls' => ['server_name' => 'hy.example.com'], 'hop_interval' => 30],
        ['protocol' => 'hysteria', 'version' => 2, 'host' => 'old.example.com', 'server_name' => 'hy.example.com', 'up_mbps' => 500, 'down_mbps' => 400, 'obfs' => 'salamander', 'obfs-password' => 'secret'],
        ['type' => 'hysteria2', 'port' => 22034, 'ports' => '22000-22100', 'hop-interval' => 30, 'password' => '{uuid}', 'sni' => 'hy.example.com', 'up' => 500, 'down' => 400, 'obfs' => 'salamander', 'obfs-password' => 'secret'], ['port' => '22000-22100']],
    'AnyTLS' => ['anytls', ['padding_scheme' => ['stop=8', '0=30-30'], 'tls' => ['server_name' => 'at.example.com', 'allow_insecure' => false]],
        ['protocol' => 'anytls', 'network' => null, 'networkSettings' => null, 'server_name' => 'at.example.com', 'padding_scheme' => ['stop=8', '0=30-30']],
        ['type' => 'anytls', 'password' => '{uuid}', 'sni' => 'at.example.com']],
    'Mieru' => ['mieru', ['transport' => 'UDP', 'traffic_pattern' => 'GgQIARAK'],
        ['protocol' => 'mieru', 'network' => null, 'networkSettings' => null, 'transport' => 'UDP', 'traffic_pattern' => 'GgQIARAK'],
        ['type' => 'mieru', 'username' => '{uuid}', 'password' => '{uuid}', 'transport' => 'UDP']],
    'a node with an outbound, routes and a certificate of its own' => ['trojan', ['tls' => 1, 'network' => 'tcp', 'tls_settings' => ['server_name' => 'tj.example.com']],
        ['protocol' => 'trojan', 'network' => 'tcp', 'server_name' => 'tj.example.com', 'tls' => 1, 'custom_outbounds' => [['tag' => 'us', 'protocol' => 'socks', 'settings' => ['server' => '203.0.113.9']]], 'custom_routes' => [['domain_suffix' => ['openai.com'], 'outbound' => 'us']], 'cert_config' => ['cert_file' => '/etc/fullchain.pem', 'cert_mode' => 'file']],
        ['type' => 'trojan', 'password' => '{uuid}', 'sni' => 'tj.example.com', 'network' => 'tcp'],
        ['custom_outbounds' => [['tag' => 'us', 'protocol' => 'socks', 'settings' => ['server' => '203.0.113.9']]], 'custom_routes' => [['domain_suffix' => ['openai.com'], 'outbound' => 'us']], 'cert_config' => ['mode' => 'file', 'cert_file' => '/etc/fullchain.pem']]],
]);

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();

    foreach (['enable_v2board_api' => '1', 'enable_rate_limit' => '0', 'subscribe_log' => '0'] as $item => $value) {
        Config::set($item, $value);
    }

    Node::query()->delete();
    Link::query()->delete();
    User::query()->delete();
    $_ENV['muKey'] = OldPanel::TOKEN;
    $this->panel = new OldPanel();
    $this->move = function (): void {
        $nodes = $this->panel->nodes();
        $access = Access::of(array_values(array_unique(array_column($this->panel->users, 'group_id'))), $nodes);
        Nodes::add($nodes, $access);
        (new People(array_values($this->panel->users), $access, time()))->add();
    };
    $this->tamper = fn (ResponseInterface $response): ResponseInterface => $response;
    $this->compare = function (): Comparison {
        $new = new Client(['base_uri' => 'http://new.test', 'http_errors' => false, 'handler' => fn (RequestInterface $request) => Create::promiseFor(($this->tamper)(
            $this->app->handle($this->createRequest('GET', (string) $request->getUri())->withHeader('Host', $request->getHeaderLine('Host')))
        ))]);

        return SiteComparison::run(
            $this->panel,
            new SiteAnswers('旧站', $this->panel->http(), OldPanel::TOKEN),
            new SiteAnswers('新站', $new, OldPanel::TOKEN, 'test.example.com'),
            time()
        );
    };
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('finds a node that was brought over the same as it was', function (string $type, array $row, array $config, array $proxy) {
    $this->panel->addNode($type, $row, $config, $proxy);
    $this->panel->addUser(11, 1);
    ($this->move)();
    $result = ($this->compare)();
    $controller = (new ReflectionClass(NodeController::class))->newInstanceWithoutConstructor();
    $node = Node::query()->first();

    expect($result->differences)->toBe([])
        ->and($result->compared)->toHaveKeys(['节点配置', '节点上的用户', '订阅里的节点', '账号', '合计'])
        ->and((new ReflectionMethod($controller, 'validateCustomConfig'))->invoke($controller, $node->sort, $node->custom_config))->toBeNull();
})->with('old nodes');

it('finds a node of Xboard the same as it was, also by its code', function (string $type, array $settings, array $config, array $proxy, array $row = []) {
    $this->panel->path = '/s/{token}';
    Config::set('v2board_subscribe_path', $this->panel->path);
    $this->app = AppFactory::create();
    (require BASE_PATH . '/app/routes.php')($this->app);
    $this->panel->addXboardNode('vmess', ['id' => 1, 'show' => 0, 'protocol_settings' => ['network' => 'tcp']], ['network' => 'tcp', 'tls' => 0]);
    $this->panel->addXboardNode($type, $row + ['id' => 5, 'code' => '1', 'protocol_settings' => $settings], $config, $proxy);
    $this->panel->addUser(11, 1);
    ($this->move)();
    $result = ($this->compare)();

    expect($result->differences)->toBe([])
        ->and(Config::obtain('uniproxy_node_ids'))->toHaveKey(':1', 5)
        ->and($result->compared)->toHaveKeys(['节点配置', '节点上的用户', '订阅里的节点', '账号', '合计']);
})->with('Xboard nodes');

it('knows what else Xboard does in its own way', function () {
    $this->panel->addXboardNode('vless', ['protocol_settings' => ['tls' => 1, 'utls' => ['enabled' => true, 'fingerprint' => 'random'], 'multiplex' => ['enabled' => true]]],
        ['network' => null, 'tls' => 1, 'multiplex' => ['enabled' => true]],
        ['type' => 'vless', 'uuid' => '{uuid}', 'tls' => true, 'client-fingerprint' => 'ios', 'smux' => ['enabled' => true]]);
    $this->panel->addXboardNode('vmess', ['transfer_enable' => 9, 'u' => 5, 'd' => 4], ['network' => null, 'tls' => 0]);
    $this->panel->addUser(11, 1);
    ($this->move)();
    $result = ($this->compare)();

    expect($result->differences)->toBe([])
        ->and($result->expected)->toBe([
            '流量用完的节点：旧站只从订阅里拿掉，新站连后端也不给用户' => 1,
            '旧站的 Clash 订阅开了多路复用，新站不开，照样能连' => 1,
            'TLS 指纹是随机的节点：旧站每次随便挑一种，新站让客户端自己挑' => 1,
            '新站的 Surge 订阅多给了旧站写不出的节点' => 1,
            '新站的 Quantumult X 订阅多给了旧站写不出的节点' => 1,
        ]);
});

it('counts what is let through although it is not the same', function () {
    $header = ['header' => ['type' => 'http', 'request' => ['path' => ['/'], 'headers' => ['Host' => ['www.example.com']]]]];
    $this->panel->addNode('vmess', ['network' => 'tcp', 'tls' => 0, 'port' => '30000-30100', 'networkSettings' => $header], ['network' => 'tcp', 'networkSettings' => $header, 'tls' => 0], [
        'type' => 'vmess', 'uuid' => '{uuid}', 'cipher' => 'auto', 'port' => 30034, 'network' => 'http', 'http-opts' => ['path' => '/'],
    ]);
    $this->panel->addUser(11, 1);
    ($this->move)();

    expect(($this->compare)()->expected)->toBe([
        '端口是一段的节点：旧站每次随便给一个，新站都给第一个' => 2,
        'V2Board 1.7.4 的 Clash 订阅没写 HTTP 伪装的 Host，新站写了' => 1,
        '旧站的 Surge 订阅把节点的传输方式漏掉了，本来就连不上，新站不给' => 1,
        '旧站的 Surfboard 订阅把节点的传输方式漏掉了，本来就连不上，新站不给' => 1,
    ]);
});

describe('with nodes of several protocols', function () {
    beforeEach(function () {
        $tls = ['type' => 'trojan', 'password' => '{uuid}', 'sni' => 'tj.example.com'];
        $this->panel->addNode('vmess', ['network' => 'tcp', 'tls' => 0], ['network' => 'tcp', 'tls' => 0], ['type' => 'vmess', 'uuid' => '{uuid}', 'cipher' => 'auto']);
        $this->panel->addNode('trojan', ['server_name' => 'tj.example.com'], ['server_name' => 'tj.example.com'], $tls);
        $this->panel->addNode('trojan', ['server_name' => 'tj.example.com', 'parent_id' => 1, 'port' => '8443'], [], $tls);
        $this->panel->addNode('hysteria', ['name' => 'left behind', 'version' => 1], [], ['type' => 'hysteria', 'auth_str' => '{uuid}']);
        $this->panel->addUser(11, 1);
        $this->panel->addUser(12, 1, ['expires_at' => null, 'speed_limit' => 100]);
        $this->panel->addUser(13, 1, ['expires_at' => time() - 86400]);
    });

    it('finds both sites the same, with a node that has another number and one that is left behind', function () {
        ($this->move)();
        $result = ($this->compare)();

        expect($result->differences)->toBe([])
            ->and($result->expected)->toBe(['没有带过来的节点' => 2])
            ->and(Config::obtain('uniproxy_node_ids'))->toBe(['trojan:1' => 3])
            ->and(Node::query()->where('node_heartbeat', '>', 0)->count())->toBe(0);
    });

    it('says what is different', function (Closure $break, array $differences) {
        ($this->move)();
        $break();

        expect(($this->compare)()->differences)->toBe($differences);
    })->with([
        'the port of a node' => [
            fn () => Node::query()->where('id', 1)->update(['custom_config' => '{"offset_port_node":"1","offset_port_user":"443","network":"tcp"}']),
            ['节点 vmess 1（vmess:1），监听端口：旧站 10443，新站 1'],
        ],
        'when an account ends' => [
            fn () => User::query()->where('id', 12)->update(['class_expire' => '2099-01-01 00:00:00']),
            ['用户 12（old12@example.com），到期：旧站 2099-12-31 00:00:00，新站 2099-01-01 00:00:00'],
        ],
        'the number of a node' => [
            fn () => Config::set('uniproxy_node_ids', []),
            [
                '节点 trojan 1（trojan:1）的配置：新站没有给出来（HTTP 404 {"message":"Node not found."}）',
                '节点 trojan 1（trojan:1）的用户：新站没有给出来（HTTP 404 {"message":"Node not found."}）',
            ],
        ],
        'who may use a node' => [
            fn () => User::query()->where('id', 11)->update(['class' => 0]),
            [
                '节点 vmess 1（vmess:1）：旧站给了用户 11（old11@example.com），新站没给',
                '节点 trojan 1（trojan:1）：旧站给了用户 11（old11@example.com），新站没给',
                '用户 11（old11@example.com）的订阅：旧站有节点 vmess 1，新站没有',
                '用户 11（old11@example.com）的订阅：旧站有节点 trojan 1，新站没有',
                '用户 11（old11@example.com）的订阅：旧站有节点 trojan 2，新站没有',
                '用户 11（old11@example.com）的 Surge 订阅：旧站有节点 vmess 1，新站没有',
                '用户 11（old11@example.com）的 Surge 订阅：旧站有节点 trojan 1，新站没有',
                '用户 11（old11@example.com）的 Surge 订阅：旧站有节点 trojan 2，新站没有',
                '用户 11（old11@example.com）的 Surfboard 订阅：旧站有节点 vmess 1，新站没有',
                '用户 11（old11@example.com）的 Surfboard 订阅：旧站有节点 trojan 1，新站没有',
                '用户 11（old11@example.com）的 Surfboard 订阅：旧站有节点 trojan 2，新站没有',
                '用户 11（old11@example.com）的 Quantumult X 订阅：旧站有节点 vmess 1，新站没有',
                '用户 11（old11@example.com）的 Quantumult X 订阅：旧站有节点 trojan 1，新站没有',
                '用户 11（old11@example.com）的 Quantumult X 订阅：旧站有节点 trojan 2，新站没有',
                '用户 11（old11@example.com），等级有效：旧站 是，新站 否',
            ],
        ],
        'the balance' => [
            fn () => User::query()->where('id', 13)->update(['money' => '1.49', 'commission' => '0.24']),
            [
                '用户 13（old13@example.com），余额：旧站 1.50，新站 1.49',
                '用户 13（old13@example.com），佣金：旧站 0.25，新站 0.24',
                '全站，余额合计：旧站 4.50，新站 4.49',
                '全站，佣金合计：旧站 0.75，新站 0.74',
            ],
        ],
    ]);

    it('reads names in every script', function () {
        $this->panel->addNode('trojan', ['name' => '免流 酅 Đ …'], [], ['type' => 'trojan', 'password' => '{uuid}']);
        ($this->move)();

        expect(($this->compare)()->differences)->toBe([]);
    });

    it('looks at the address and the password that Surge and Quantumult X get', function () {
        ($this->move)();
        $this->tamper = static function (ResponseInterface $response): ResponseInterface {
            $body = (string) $response->getBody();
            $lines = base64_decode($body, true);

            return $response->withBody(Utils::streamFor($lines === false
                ? str_replace('= trojan, old.example.com, 8443', '= trojan, old.example.com, 8444', $body)
                : base64_encode(str_replace('method=chacha20-poly1305, password=0', 'method=chacha20-poly1305, password=1', $lines))));
        };
        $whose = '用户 11（old11@example.com）的';

        expect(array_slice(($this->compare)()->differences, 0, 6))->toBe([
            $whose . ' Surge 订阅里的节点 trojan 2，端口：旧站 8443，新站 8444',
            str_replace('11', '12', $whose) . ' Surge 订阅里的节点 trojan 2，端口：旧站 8443，新站 8444',
            $whose . ' Surfboard 订阅里的节点 trojan 2，端口：旧站 8443，新站 8444',
            str_replace('11', '12', $whose) . ' Surfboard 订阅里的节点 trojan 2，端口：旧站 8443，新站 8444',
            $whose . ' Quantumult X 订阅里的节点 vmess 1，凭据：旧站 00000000-0000-4000-8000-000000000011，新站 10000000-0000-4000-8000-000000000011',
            str_replace('11', '12', $whose) . ' Quantumult X 订阅里的节点 vmess 1，凭据：旧站 00000000-0000-4000-8000-000000000012，新站 10000000-0000-4000-8000-000000000012',
        ]);
    });

    it('does not count it against the new site that an administrator may use every node', function () {
        $this->panel->addNode('trojan', ['group_id' => ['2']], [], ['type' => 'trojan', 'password' => '{uuid}']);
        $this->panel->addUser(14, 2);
        $this->panel->addUser(15, 1, ['is_admin' => true]);
        ($this->move)();
        $result = ($this->compare)();

        expect($result->differences)->toBe([])->and($result->expected['管理员能用所有节点'])->toBeGreaterThan(0);
    });

    it('stops when the new site does not know the key of the back ends', function () {
        ($this->move)();
        $_ENV['muKey'] = 'another';

        expect($this->compare)->toThrow(ImportRefused::class, '新站不认旧站的 server_token');
    });

    it('stops when the old site answers at the address of the new one', function () {
        ($this->move)();
        $old = new SiteAnswers('旧站', $this->panel->http(), OldPanel::TOKEN);

        expect(fn () => SiteComparison::run($this->panel, $old, $old, time()))->toThrow(ImportRefused::class, '不是新站');
    });

    it('has no limit of requests and no log meanwhile, and leaves both as they were', function (bool $stops) {
        ($this->move)();
        Config::set('enable_rate_limit', '1');
        Config::set('subscribe_log', '1');
        Config::set('rate_limit_sub_ip', '1');
        $old = new SiteAnswers('旧站', $this->panel->http(), OldPanel::TOKEN);

        $stops
            ? expect(fn () => SiteComparison::run($this->panel, $old, $old, time()))->toThrow(ImportRefused::class)
            : expect(($this->compare)()->differences)->toBe([]);

        expect([Config::obtain('enable_rate_limit'), Config::obtain('subscribe_log')])->toBe([true, true])
            ->and(SubscribeLog::query()->count())->toBe(0);
    })->with([false, true]);
});

it('keeps the user keys of Shadowsocks 2022', function () {
    $cipher = '2022-blake3-aes-128-gcm';
    $this->panel->addNode('shadowsocks', ['cipher' => $cipher, 'created_at' => 1650259203], ['cipher' => $cipher, 'server_key' => 'OWVjNGNlNDcwMTg4MWU3Mw=='], [
        'type' => 'ss', 'cipher' => $cipher, 'password' => 'OWVjNGNlNDcwMTg4MWU3Mw==:{uuid16}',
    ]);
    $this->panel->addUser(11, 1);
    ($this->move)();
    $result = ($this->compare)();

    expect($result->differences)->toBe([])
        ->and($result->expected)->toBe([
            '新站的 Surge 订阅多给了旧站写不出的节点' => 1,
            '新站的 Surfboard 订阅多给了旧站写不出的节点' => 1,
            '新站的 Quantumult X 订阅多给了旧站写不出的节点' => 1,
        ]);

    $this->tamper = static fn (ResponseInterface $response): ResponseInterface => $response->withBody(
        Utils::streamFor(preg_replace('/"uuid":"\w{4}/', '"uuid":"ffff', (string) $response->getBody()))
    );

    expect(($this->compare)()->differences)->toHaveCount(1)->sequence(static fn ($difference) => $difference->toContain('old11@example.com', '凭据'));
});

it('keeps the subscription path of the old site', function (string $path) {
    $this->panel->path = $path;
    $this->panel->addNode('trojan', [], [], ['type' => 'trojan', 'password' => '{uuid}']);
    $this->panel->addUser(11, 1);
    ($this->move)();
    Config::set('v2board_subscribe_path', $path);
    $this->app = AppFactory::create();
    (require BASE_PATH . '/app/routes.php')($this->app);

    expect(($this->compare)()->differences)->toBe([])
        ->and($this->get('/api/v1/guest/comm/config')->getStatusCode())->toBe(200);
})->with(['/lab/sub', '/api/v1/client/subscribe', '/a.b~c/(d)', '/s/{token}', '/a/b/{token}']);
