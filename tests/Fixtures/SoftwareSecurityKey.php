<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use OpenSSLAsymmetricKey;

/**
 * An ES256 authenticator that answers registration and assertion options the way the browser library does.
 */
final class SoftwareSecurityKey
{
    private const FLAG_USER_PRESENT = 0x01;
    private const FLAG_USER_VERIFIED = 0x04;
    private const FLAG_ATTESTED_DATA = 0x40;

    private OpenSSLAsymmetricKey $key;

    private string $id;

    private int $counter = 0;

    public function __construct()
    {
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->id = random_bytes(32);
    }

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public function register(array $options, string $origin, string $name): array
    {
        $point = openssl_pkey_get_details($this->key)['ec'];
        $coseKey = "\xa5\x01\x02\x03\x26\x20\x01"
            . "\x21\x58\x20" . str_pad($point['x'], 32, "\0", STR_PAD_LEFT)
            . "\x22\x58\x20" . str_pad($point['y'], 32, "\0", STR_PAD_LEFT);
        $authData = $this->authenticatorData($options['rp']['id'], self::FLAG_ATTESTED_DATA)
            . str_repeat("\0", 16) . pack('n', strlen($this->id)) . $this->id . $coseKey;
        $attestationObject = "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x58" . chr(strlen($authData)) . $authData;

        return [
            'id' => self::encode($this->id),
            'rawId' => self::encode($this->id),
            'type' => 'public-key',
            'clientExtensionResults' => [],
            'response' => [
                'clientDataJSON' => self::encode($this->clientData('webauthn.create', $options, $origin)),
                'attestationObject' => self::encode($attestationObject),
                'transports' => ['usb'],
            ],
            'name' => $name,
        ];
    }

    public function sign(array $options, string $origin): array
    {
        $this->counter++;
        $authData = $this->authenticatorData($options['rpId']);
        $clientData = $this->clientData('webauthn.get', $options, $origin);
        openssl_sign($authData . hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return [
            'id' => self::encode($this->id),
            'rawId' => self::encode($this->id),
            'type' => 'public-key',
            'clientExtensionResults' => [],
            'response' => [
                'clientDataJSON' => self::encode($clientData),
                'authenticatorData' => self::encode($authData),
                'signature' => self::encode($signature),
            ],
        ];
    }

    private function authenticatorData(string $rpId, int $flags = 0): string
    {
        return hash('sha256', $rpId, true)
            . chr($flags | self::FLAG_USER_PRESENT | self::FLAG_USER_VERIFIED)
            . pack('N', $this->counter);
    }

    private function clientData(string $type, array $options, string $origin): string
    {
        return json_encode([
            'type' => $type,
            'challenge' => $options['challenge'],
            'origin' => $origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
