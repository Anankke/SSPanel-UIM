<?php

declare(strict_types=1);

use App\Models\MFADevice;
use App\Models\User;
use App\Services\Cache;
use App\Services\RateLimit;
use OTPHP\TOTP as Otp;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;
use Tests\Fixtures\SoftwareSecurityKey;

const SECOND_FACTOR_EMAIL_PATTERN = 'secondfactor%@example.invalid';
const SECOND_FACTOR_ORIGIN = 'https://test.example.com';
const SECOND_FACTOR_PASSWORD = 'correct horse battery';

function secondFactorServer(): array
{
    for ($attempt = 0; $attempt < 10; $attempt++) {
        // Below the ephemeral ports: connecting to one of those that nobody listens on can end up at itself.
        $port = random_int(20000, 32767);
        $null = ['file', '/dev/null', 'w'];
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/panel-router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => $null, 2 => $null],
            $pipes
        );

        for ($i = 0; $i < 60 && proc_get_status($process)['running']; $i++) {
            $socket = secondFactorConnect($port);

            if ($socket !== false) {
                fclose($socket);
                // If another server had the port and answered, this one exits now.
                usleep(50000);

                if (proc_get_status($process)['running']) {
                    return [$process, $port];
                }
            }

            usleep(50000);
        }

        proc_terminate($process);
        proc_close($process);
    }

    throw new RuntimeException('could not start the PHP built-in server');
}

function secondFactorConnect(int $port)
{
    set_error_handler(static fn (): bool => true);

    try {
        return fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    } finally {
        restore_error_handler();
    }
}

// The panel only sets Secure cookies, which curl does not send back over HTTP.
function secondFactorRequest(array &$jar, string $method, string $path, ?array $body = null): array
{
    $headers = ['Host: test.example.com', 'User-Agent: pest', 'X-Test-Time: ' . test()->secondFactorTime];

    if ($jar !== []) {
        $headers[] = 'Cookie: ' . implode('; ', array_map(
            static fn (string $name, string $value): string => $name . '=' . $value,
            array_keys($jar),
            $jar
        ));
    }

    $curl = curl_init('http://127.0.0.1:' . test()->secondFactorPort . $path);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_INTERFACE => test()->secondFactorAddress,
    ]);

    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }

    curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
    $answer = curl_exec($curl);

    if ($answer === false) {
        throw new RuntimeException("{$method} {$path}: " . curl_error($curl));
    }

    [$head, $content] = explode("\r\n\r\n", $answer, 2) + ['', ''];
    $response = [
        'status' => curl_getinfo($curl, CURLINFO_HTTP_CODE),
        'location' => null,
        'redirect' => null,
        'cookies' => [],
        'body' => $content,
        'json' => json_decode($content, true),
    ];

    foreach (explode("\r\n", $head) as $line) {
        [$name, $value] = explode(': ', $line, 2) + ['', ''];

        if (strcasecmp($name, 'Location') === 0) {
            $response['location'] = $value;
        } elseif (strcasecmp($name, 'HX-Redirect') === 0) {
            $response['redirect'] = $value;
        } elseif (strcasecmp($name, 'Set-Cookie') === 0) {
            [$pair] = explode(';', $value, 2);
            [$cookie, $content] = explode('=', $pair, 2);
            $response['cookies'][$cookie] = $value;

            if ($content === '' || $content === 'deleted') {
                unset($jar[$cookie]);
            } else {
                $jar[$cookie] = $content;
            }
        }
    }

    return $response;
}

function secondFactorUser(): User
{
    $user = new User();
    $user->email = 'secondfactor' . bin2hex(random_bytes(6)) . '@example.invalid';
    $user->user_name = 'secondfactor';
    $user->pass = quickPasswordHash(SECOND_FACTOR_PASSWORD);
    $user->api_token = bin2hex(random_bytes(32));
    $user->port = random_int(20000, 60000);
    $user->passwd = bin2hex(random_bytes(16));
    $user->uuid = Uuid::uuid4()->toString();
    $user->class_expire = date('Y-m-d H:i:s', strtotime('+1 year'));
    $user->theme = 'tabler';
    $user->locale = 'zh_CN';
    $user->save();

    return $user;
}

function secondFactorDevice(User $user, string $type, array $body): void
{
    $device = new MFADevice();
    $device->userid = $user->id;
    $device->name = strtoupper($type);
    $device->rawid = strtoupper($type);
    $device->body = json_encode($body);
    $device->type = $type;
    $device->created_at = date('Y-m-d H:i:s');
    $device->save();
}

function secondFactorTotp(User $user): string
{
    $secret = Otp::generate(new MockClock(), 20)->getSecret();
    secondFactorDevice($user, 'totp', ['token' => $secret]);

    return $secret;
}

function secondFactorCode(string $secret, int $steps = 0): string
{
    return Otp::createFromSecret($secret, new MockClock())->at(test()->secondFactorTime + 30 * $steps);
}

function secondFactorWrongCode(string $secret): string
{
    $valid = array_map(static fn (int $steps): string => secondFactorCode($secret, $steps), range(-2, 3));

    for ($code = 0; in_array(sprintf('%06d', $code), $valid, true); $code++);

    return sprintf('%06d', $code);
}

function secondFactorPassword(array &$jar, User $user): array
{
    return secondFactorRequest($jar, 'POST', '/auth/login', [
        'email' => $user->email,
        'password' => SECOND_FACTOR_PASSWORD,
        'remember_me' => 'false',
    ]);
}

function secondFactorIsLoggedIn(array $jar, User $user): bool
{
    $response = secondFactorRequest($jar, 'GET', '/user/profile');

    return $response['status'] === 200 && ($jar['uid'] ?? null) === (string) $user->id;
}

function secondFactorKeys(): array
{
    $redis = (new Cache())->initRedis();

    return array_merge($redis->keys('mfa_login_*'), $redis->keys('webauthn_challenge:*'));
}

function secondFactorRegisterKey(
    User $user,
    SoftwareSecurityKey $key,
    string $path,
    ?array $jar = null,
    array $proof = ['identity_password' => SECOND_FACTOR_PASSWORD]
): array {
    if ($jar === null) {
        $jar = [];
        secondFactorPassword($jar, $user);
    }

    $options = secondFactorRequest($jar, 'POST', $path . '/start', $proof)['json'];

    return secondFactorRequest($jar, 'POST', $path, $key->register($options, SECOND_FACTOR_ORIGIN, 'test key'));
}

function secondFactorKeyLogin(array &$jar, SoftwareSecurityKey $key, array $also = []): array
{
    $options = secondFactorRequest($jar, 'GET', '/auth/webauthn')['json'];

    return secondFactorRequest($jar, 'POST', '/auth/webauthn', $key->sign($options, SECOND_FACTOR_ORIGIN) + $also);
}

function secondFactorKeyStep(array &$jar, SoftwareSecurityKey $key): array
{
    $options = secondFactorRequest($jar, 'GET', '/auth/fido')['json'];

    return secondFactorRequest($jar, 'POST', '/auth/fido', $key->sign($options, SECOND_FACTOR_ORIGIN));
}

function secondFactorIdentity(array &$jar, SoftwareSecurityKey $key): array
{
    $options = secondFactorRequest($jar, 'GET', '/user/identity')['json'];

    return ['identity_key' => json_encode($key->sign($options, SECOND_FACTOR_ORIGIN))];
}

function secondFactorStartTotp(array &$jar): array
{
    return secondFactorRequest($jar, 'POST', '/user/totp/start', ['identity_password' => SECOND_FACTOR_PASSWORD])['json'];
}

function secondFactorBind(User $user, ?string $domain): void
{
    foreach (MFADevice::query()->where('userid', $user->id)->whereIn('type', MFADevice::KEYS)->get() as $device) {
        $body = array_diff_key(json_decode($device->body, true), ['rpId' => '']);
        $device->body = json_encode($domain === null ? $body : [...$body, 'rpId' => $domain]);
        $device->save();
    }
}

function secondFactorStart(): void
{
    $keys = secondFactorKeys();

    if ($keys !== []) {
        (new Cache())->initRedis()->del($keys);
    }

    [test()->secondFactorProcess, test()->secondFactorPort] = secondFactorServer();
    test()->secondFactorTime = time();
    test()->secondFactorAddress = '127.0.0.1';
}

function secondFactorStop(): void
{
    proc_terminate(test()->secondFactorProcess);
    proc_close(test()->secondFactorProcess);

    $users = (new User())->where('email', 'like', SECOND_FACTOR_EMAIL_PATTERN);
    $ids = $users->pluck('id');
    $ids->each((new RateLimit())->forgetWrongCodes(...));
    (new MFADevice())->whereIn('userid', $ids)->delete();
    $users->delete();
}
