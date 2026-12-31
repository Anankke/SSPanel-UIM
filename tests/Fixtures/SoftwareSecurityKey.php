<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use OpenSSLAsymmetricKey;

final class SoftwareSecurityKey
{
    private const FLAG_USER_PRESENT = 0x01;
    private const FLAG_USER_VERIFIED = 0x04;
    private const FLAG_ATTESTED_DATA = 0x40;

    private OpenSSLAsymmetricKey|string $key;

    private string $id;

    private int $counter = 0;

    public function __construct(private int $algorithm = -7, private bool $verifiesUser = true, int $idLength = 32)
    {
        $this->key = match ($algorithm) {
            -8 => sodium_crypto_sign_keypair(),
            -7 => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']),
            -257 => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]),
        };
        $this->id = random_bytes($idLength);
    }

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public function register(array $options, string $origin, string $name): array
    {
        $authData = $this->authenticatorData($options['rp']['id'], self::FLAG_ATTESTED_DATA)
            . str_repeat("\0", 16) . pack('n', strlen($this->id)) . $this->id . $this->publicKey();
        $attestationObject = "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x59" . pack('n', strlen($authData)) . $authData;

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
        $signed = $authData . hash('sha256', $clientData, true);

        if ($this->algorithm === -8) {
            $signature = sodium_crypto_sign_detached($signed, sodium_crypto_sign_secretkey($this->key));
        } else {
            openssl_sign($signed, $signature, $this->key, OPENSSL_ALGO_SHA256);
        }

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

    private function publicKey(): string
    {
        if ($this->algorithm === -8) {
            return "\xa4\x01\x01\x03\x27\x20\x06\x21\x58\x20" . sodium_crypto_sign_publickey($this->key);
        }

        $key = openssl_pkey_get_details($this->key);

        return $this->algorithm === -7
            ? "\xa5\x01\x02\x03\x26\x20\x01"
                . "\x21\x58\x20" . str_pad($key['ec']['x'], 32, "\0", STR_PAD_LEFT)
                . "\x22\x58\x20" . str_pad($key['ec']['y'], 32, "\0", STR_PAD_LEFT)
            : "\xa4\x01\x03\x03\x39\x01\x00\x20\x59" . pack('n', strlen($key['rsa']['n'])) . $key['rsa']['n']
                . "\x21\x43" . $key['rsa']['e'];
    }

    private function authenticatorData(string $rpId, int $flags = 0): string
    {
        return hash('sha256', $rpId, true)
            . chr($flags | self::FLAG_USER_PRESENT | ($this->verifiesUser ? self::FLAG_USER_VERIFIED : 0))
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
