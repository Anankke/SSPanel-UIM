<?php

declare(strict_types=1);

namespace App\Models;

use App\Utils\Tools;
use Illuminate\Database\Query\Builder;
use function in_array;
use function is_string;
use function json_decode;

/**
 * @property int $id
 * @property int $userid
 * @property string|null $name
 * @property string $rawid
 * @property string $body
 * @property string $created_at
 * @property string|null $used_at
 * @property string $type totp、passkey 或只能当第二步的 fido
 *
 * @mixin Builder
 */
final class MFADevice extends Model
{
    public const KEYS = ['passkey', 'fido'];

    protected $connection = 'default';
    protected $table = 'mfa_devices';

    // Records written before webauthn-lib 5.4 have none until the key is used again.
    public function rpId(): ?string
    {
        $rpId = json_decode($this->body, true)['rpId'] ?? null;

        return is_string($rpId) ? $rpId : null;
    }

    public function isSecondFactor(): bool
    {
        return $this->type !== 'passkey' || $this->rpId() !== null;
    }

    public function isKeyForThisSite(): bool
    {
        return in_array($this->type, self::KEYS, true)
            && $this->isReadable()
            && in_array($this->rpId(), [null, Tools::getSiteDomain()], true);
    }

    private function isReadable(): bool
    {
        $body = json_decode($this->body, true);

        return is_string($body['credentialPublicKey'] ?? null) && is_string($body['rpId'] ?? '');
    }
}
