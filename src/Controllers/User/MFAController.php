<?php

declare(strict_types=1);

namespace App\Controllers\User;

use App\Controllers\BaseController;
use App\Models\MFADevice;
use App\Services\Account\Identity;
use App\Services\MFA\TOTP;
use App\Services\MFA\WebAuthn;
use App\Services\Refused;
use App\Utils\ResponseHelper;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;

/**
 *  MFAController
 */
final class MFAController extends BaseController
{
    public function identityRequest(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->withJson(Identity::challenge($this->user));
    }

    // Templates from before the start of a registration was a POST still ask here.
    public function registerRequest(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return ResponseHelper::error($response, Identity::ASK);
    }

    public function webauthnRegisterRequest(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $this->verified($request, $response, fn (): array => WebAuthn::registerRequest($this->user, 'passkey'));
    }

    public function webauthnRegisterHandle(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $this->register($request, $response, 'passkey');
    }

    public function totpRegisterRequest(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $this->verified($request, $response, fn (): array => TOTP::registerRequest($this->user));
    }

    public function totpRegisterHandle(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->withJson(TOTP::registerHandle($this->user, self::input($request, 'code')));
    }

    public function totpDelete(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $this->verified($request, $response, fn (): array => self::deleted(
            MFADevice::query()->where('userid', $this->user->id)->where('type', 'totp')->delete()
        ));
    }

    public function fidoRegisterRequest(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $this->verified($request, $response, fn (): array => WebAuthn::registerRequest($this->user, 'fido'));
    }

    public function fidoRegisterHandle(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $this->register($request, $response, 'fido');
    }

    public function keyDelete(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $this->verified($request, $response, function () use ($args): array {
            $keys = MFADevice::query()->where('userid', $this->user->id)->whereIn('type', MFADevice::KEYS);
            $key = $keys->clone()->find((int) $args['id']);

            return self::deleted($key === null ? 0 : $keys->where('rawid', $key->rawid)->delete());
        });
    }

    private function register(ServerRequest $request, Response $response, string $type): ResponseInterface
    {
        return $response->withJson(
            WebAuthn::registerHandle($this->user, $type, $this->antiXss->xss_clean((array) $request->getParsedBody()))
        );
    }

    private function verified(ServerRequest $request, Response $response, Closure $then): ResponseInterface
    {
        try {
            Identity::check($this->user, (array) $request->getParsedBody());
        } catch (Refused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        return $response->withJson($then());
    }

    private static function deleted(int $rows): array
    {
        return $rows === 0 ? ['ret' => 0, 'msg' => '设备不存在'] : ['ret' => 1, 'msg' => '删除成功'];
    }
}
