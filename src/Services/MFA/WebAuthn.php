<?php

declare(strict_types=1);

namespace App\Services\MFA;

use App\Models\MFADevice;
use App\Models\User;
use App\Services\Cache;
use App\Services\DB;
use App\Utils\Tools;
use Cose\Algorithm\Manager;
use Cose\Algorithm\Signature\ECDSA\ES256;
use Cose\Algorithm\Signature\EdDSA\Ed25519;
use Cose\Algorithm\Signature\FullySpecified;
use Cose\Algorithm\Signature\RSA\RS256;
use Exception;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Serializer\SerializerInterface;
use TypeError;
use Webauthn\AttestationStatement\AndroidKeyAttestationStatementSupport;
use Webauthn\AttestationStatement\AppleAttestationStatementSupport;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\FidoU2FAttestationStatementSupport;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AttestationStatement\PackedAttestationStatementSupport;
use Webauthn\AttestationStatement\TPMAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialOptions;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use function array_filter;
use function array_map;
use function array_values;
use function date;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_substr;
use function random_bytes;
use function strlen;

final class WebAuthn
{
    public const CHALLENGE_TTL = 600;
    public const NONE_HERE = '你的通行密钥是在本站另一个网址加的，这里用不了。请回到那个网址登录，打不开就联系管理员。';

    private const TIMEOUT = 300_000;
    private const ALGORITHMS = [ES256::ID, Ed25519::ID, RS256::ID];
    private const REFUSED = ['ret' => 0, 'msg' => '验证失败'];

    /** @return array<string, mixed> */
    public static function registerRequest(User $user, string $type): array
    {
        return self::toArray(self::creationOptions($user, $type, self::newChallenge(self::registration($user, $type))));
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function registerHandle(User $user, string $type, array $data): array
    {
        $challenge = self::takeChallenge(self::registration($user, $type));

        if ($challenge === null) {
            return ['ret' => 0, 'msg' => '注册请求已过期，请重新添加'];
        }

        $response = self::read($data)?->response;

        if (! $response instanceof AuthenticatorAttestationResponse) {
            return ['ret' => 0, 'msg' => '密钥类型错误'];
        }

        try {
            $record = AuthenticatorAttestationResponseValidator::create(self::ceremonies()->creationCeremony())
                ->check($response, self::creationOptions($user, $type, $challenge), Tools::getSiteDomain());
        } catch (Exception) {
            return self::REFUSED;
        }

        $rawid = Base64UrlSafe::encodeUnpadded($record->publicKeyCredentialId);

        if (strlen($rawid) > 255) {
            return ['ret' => 0, 'msg' => '这把钥匙的编号太长，存不下，请换一把'];
        }

        $name = $data['name'] ?? null;
        $device = [
            'userid' => $user->id,
            'type' => $type,
            'name' => is_string($name) && $name !== '' ? mb_substr($name, 0, 255) : null,
            'rawid' => $rawid,
            'body' => self::serializer()->serialize($record, 'json'),
            'created_at' => date('Y-m-d H:i:s'),
        ];
        $added = DB::connection()->transaction(static function () use ($device): bool {
            return User::findLocked($device['userid']) !== null
                && ! MFADevice::query()->where('rawid', $device['rawid'])->exists()
                && (new MFADevice())->forceFill($device)->save();
        }, 3);

        return $added ? ['ret' => 1, 'msg' => '注册成功'] : ['ret' => 0, 'msg' => '这把钥匙已经添加过了'];
    }

    /** @return array<string, mixed> */
    public static function loginRequest(string $token): array
    {
        return self::toArray(self::requestOptions(
            self::newChallenge(self::login($token)),
            PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED
        ));
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function loginHandle(?string $token, array $data): array
    {
        return self::check(
            $token === null ? null : self::takeChallenge(self::login($token)),
            $data,
            PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            null
        );
    }

    /** @return array<string, mixed> */
    public static function assertRequest(User $user, string $purpose): array
    {
        $keys = self::descriptors($user);

        return $keys === [] ? ['ret' => 0, 'msg' => self::NONE_HERE] : self::toArray(self::requestOptions(
            self::newChallenge($purpose),
            PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_PREFERRED,
            $keys
        ));
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function assertHandle(User $user, string $purpose, array $data): array
    {
        return self::check(
            self::takeChallenge($purpose),
            $data,
            PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_PREFERRED,
            $user
        );
    }

    public static function forgetChallenge(string $purpose): void
    {
        (new Cache())->initRedis()->del(self::challengeKey($purpose));
    }

    public static function serializer(): SerializerInterface
    {
        return (new WebauthnSerializerFactory(AttestationStatementSupportManager::create([
            NoneAttestationStatementSupport::create(),
            FidoU2FAttestationStatementSupport::create(),
            AppleAttestationStatementSupport::create(),
            AndroidKeyAttestationStatementSupport::create(),
            TPMAttestationStatementSupport::create(new NativeClock()),
            PackedAttestationStatementSupport::create(self::algorithms()),
        ])))->create();
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function check(?string $challenge, array $data, string $verification, ?User $user): array
    {
        if ($challenge === null) {
            return ['ret' => 0, 'msg' => '验证请求已过期，请重试', 'expired' => true];
        }

        $credential = self::read($data);

        if (! $credential?->response instanceof AuthenticatorAssertionResponse) {
            return self::REFUSED;
        }

        $rawid = Base64UrlSafe::encodeUnpadded($credential->rawId);
        $devices = MFADevice::query()->where('rawid', $rawid);
        $user === null
            ? $devices->where('type', 'passkey')
            : $devices->where('userid', $user->id)->whereIn('type', MFADevice::KEYS);
        $device = $devices->get()->first(static fn (MFADevice $device): bool => self::record($device) !== null);
        $record = $device === null ? null : self::record($device);

        if ($record === null) {
            return ['ret' => 0, 'msg' => '设备未注册'];
        }

        $user ??= User::query()->where('id', $device->userid)->first();

        if ($user === null) {
            return ['ret' => 0, 'msg' => '用户不存在'];
        }

        try {
            $record = AuthenticatorAssertionResponseValidator::create(self::ceremonies()->requestCeremony())->check(
                $record,
                $credential->response,
                self::requestOptions($challenge, $verification),
                Tools::getSiteDomain(),
                $record->userHandle
            );
        } catch (Exception) {
            return self::REFUSED;
        }

        $record->rpId = Tools::getSiteDomain();
        $rows = MFADevice::query()->where('userid', $user->id)->where('rawid', $rawid)->whereIn('type', MFADevice::KEYS)->pluck('id');
        MFADevice::query()->whereIn('id', $rows)->update([
            'body' => self::serializer()->serialize($record, 'json'),
            'used_at' => date('Y-m-d H:i:s'),
        ]);

        return ['ret' => 1, 'msg' => '验证成功', 'user' => $user];
    }

    private static function creationOptions(User $user, string $type, string $challenge): PublicKeyCredentialCreationOptions
    {
        return PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create('', Tools::getSiteDomain()),
            PublicKeyCredentialUserEntity::create($user->email, $user->uuid, $user->email),
            $challenge,
            array_map(
                PublicKeyCredentialParameters::createPk(...),
                array_values(array_filter(self::ALGORITHMS, self::algorithms()->has(...)))
            ),
            $type === 'passkey' ? AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED
            ) : AuthenticatorSelectionCriteria::create(),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            self::descriptors($user),
            self::TIMEOUT
        );
    }

    /** @param list<PublicKeyCredentialDescriptor> $keys */
    private static function requestOptions(string $challenge, string $verification, array $keys = []): PublicKeyCredentialRequestOptions
    {
        return PublicKeyCredentialRequestOptions::create($challenge, Tools::getSiteDomain(), $keys, $verification, self::TIMEOUT);
    }

    /** @return list<PublicKeyCredentialDescriptor> */
    private static function descriptors(User $user): array
    {
        $keys = [];

        foreach (MFADevice::query()->where('userid', $user->id)->get()->sortBy('id') as $device) {
            $record = $device->isKeyForThisSite() ? self::record($device) : null;

            if ($record !== null) {
                $keys[$device->rawid] = $record->getPublicKeyCredentialDescriptor();
            }
        }

        return array_values($keys);
    }

    private static function record(MFADevice $device): ?CredentialRecord
    {
        try {
            return self::serializer()->deserialize($device->body, CredentialRecord::class, 'json');
        } catch (Exception|TypeError) {
            return null;
        }
    }

    /** @param array<mixed> $data */
    private static function read(array $data): ?PublicKeyCredential
    {
        try {
            return self::serializer()->deserialize((string) json_encode($data), PublicKeyCredential::class, 'json');
        } catch (Exception|TypeError) {
            return null;
        }
    }

    private static function ceremonies(): CeremonyStepManagerFactory
    {
        $ceremonies = new CeremonyStepManagerFactory();
        $ceremonies->setAlgorithmManager(self::algorithms());

        return $ceremonies;
    }

    // The library also registers keys that name an offered algorithm by its fully specified number.
    private static function algorithms(): Manager
    {
        $algorithms = Manager::create()->add(ES256::create(), RS256::create(), FullySpecified\ESP256::create());

        return Ed25519::isSupported()
            ? $algorithms->add(Ed25519::create(), FullySpecified\Ed25519::create())
            : $algorithms;
    }

    /** @return array<string, mixed> */
    private static function toArray(PublicKeyCredentialOptions $options): array
    {
        return (array) json_decode(self::serializer()->serialize($options, 'json'), true);
    }

    private static function newChallenge(string $purpose): string
    {
        $challenge = random_bytes(32);
        (new Cache())->initRedis()->setex(self::challengeKey($purpose), self::CHALLENGE_TTL, $challenge);

        return $challenge;
    }

    private static function takeChallenge(string $purpose): ?string
    {
        $key = self::challengeKey($purpose);
        [$challenge] = (new Cache())->initRedis()->multi()->get($key)->del($key)->exec();

        return is_string($challenge) ? $challenge : null;
    }

    private static function challengeKey(string $purpose): string
    {
        return 'webauthn_challenge:' . $purpose;
    }

    private static function registration(User $user, string $type): string
    {
        return 'register:' . $type . ':' . $user->id;
    }

    private static function login(string $token): string
    {
        return 'login:' . $token;
    }
}
