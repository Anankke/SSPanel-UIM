<?php

declare(strict_types=1);

/**
 * Create test user
 */
function createTestUser(array $attributes = []): \App\Models\User
{
    $faker = \Faker\Factory::create();
    
    $defaults = [
        'email' => $faker->unique()->safeEmail,
        'username' => $faker->userName,
        'password' => quickPasswordHash('password'),
        'port' => rand(10000, 60000),
        'passwd' => bin2hex(random_bytes(16)),
        'uuid' => \Ramsey\Uuid\Uuid::uuid4()->toString(),
        'method' => 'aes-256-gcm',
        'transfer_enable' => 1099511627776, // 1TB
        'u' => 0,
        'd' => 0,
        'money' => 0,
        'class' => 0,
        'node_group' => 0,
        'is_admin' => 0,
        'is_banned' => 0,
        'reg_date' => date('Y-m-d H:i:s'),
    ];
    
    $user = new \App\Models\User();
    foreach (array_merge($defaults, $attributes) as $key => $value) {
        $user->$key = $value;
    }
    
    return $user;
}

/**
 * Create test node
 */
function createTestNode(array $attributes = []): \App\Models\Node
{
    static $nodeId = 1;
    
    $defaults = [
        'id' => $nodeId++,
        'name' => 'Test Node ' . $nodeId,
        'type' => 'shadowsocks',
        'server' => 'node' . $nodeId . '.example.com',
        'sort' => 0,
        'info' => '1',
        'status' => 'online',
        'node_class' => 0,
        'node_group' => 0,
        'custom_config' => '{}',
    ];
    
    $node = new \App\Models\Node();
    foreach (array_merge($defaults, $attributes) as $key => $value) {
        $node->$key = $value;
    }
    
    return $node;
}

/**
 * Assert response is JSON format
 */
function assertJsonResponse($response): array
{
    $contentType = $response->getHeaderLine('Content-Type');
    PHPUnit\Framework\Assert::assertStringContainsString('application/json', $contentType);
    
    $body = (string) $response->getBody();
    $data = json_decode($body, true);
    PHPUnit\Framework\Assert::assertIsArray($data);
    
    return $data;
}

/**
 * Assert successful response
 */
function assertSuccessResponse($response): void
{
    PHPUnit\Framework\Assert::assertEquals(200, $response->getStatusCode());
    
    $data = assertJsonResponse($response);
    PHPUnit\Framework\Assert::assertEquals(1, $data['ret'] ?? $data['success'] ?? 0);
}

/**
 * Create test config
 */
function createTestConfig(array $items = []): void
{
    $defaults = [
        'appName' => 'SSPanel-Test',
        'version' => '2024.1',
        'baseUrl' => 'http://localhost',
        'muKey' => bin2hex(random_bytes(32)),
        'min_port' => 10000,
        'max_port' => 65535,
    ];
    
    foreach (array_merge($defaults, $items) as $key => $value) {
        \App\Models\Config::set($key, $value);
    }
}

/**
 * Saved node for the node API tests
 */
function nodeApiNode(int $sort, array $config = [], array $attributes = []): \App\Models\Node
{
    $node = new \App\Models\Node();
    $node->name = 'Node API ' . bin2hex(random_bytes(4));
    $node->server = 'node.example.com';
    $node->password = bin2hex(random_bytes(32));
    $node->type = 1;
    $node->sort = $sort;
    $node->custom_config = json_encode($config);

    foreach ($attributes as $key => $value) {
        $node->$key = $value;
    }

    $node->save();

    return $node->refresh();
}

/**
 * Saved user every node serves
 */
function nodeApiUser(array $attributes = []): \App\Models\User
{
    $user = new \App\Models\User();
    $user->email = 'node-api-' . bin2hex(random_bytes(6)) . '@example.com';
    $user->pass = '';
    $user->passwd = bin2hex(random_bytes(8));
    $user->uuid = \Ramsey\Uuid\Uuid::uuid4()->toString();
    $user->api_token = bin2hex(random_bytes(16));
    $user->port = random_int(10000, 60000);
    $user->transfer_enable = 1099511627776;
    $user->class_expire = date('Y-m-d H:i:s', time() + 86400);

    foreach ($attributes as $key => $value) {
        $user->$key = $value;
    }

    $user->save();

    return $user->refresh();
}

function paymentUser(string $money): \App\Models\User
{
    $user = new \App\Models\User();
    $user->email = 'payment-' . bin2hex(random_bytes(6)) . '@example.com';
    $user->pass = '';
    $user->passwd = bin2hex(random_bytes(16));
    $user->api_token = bin2hex(random_bytes(16));
    $user->uuid = \Ramsey\Uuid\Uuid::uuid4()->toString();
    $user->port = random_int(10000, 60000);
    $user->money = $money;
    $user->save();

    return $user;
}

function paymentInvoice(\App\Models\User $user, string $price, string $status = 'unpaid'): \App\Models\Invoice
{
    $order = new \App\Models\Order();
    $order->user_id = $user->id;
    $order->product_type = 'tabp';
    $order->price = $price;
    $order->status = 'pending_payment';
    $order->save();

    $invoice = new \App\Models\Invoice();
    $invoice->user_id = $user->id;
    $invoice->order_id = $order->id;
    $invoice->content = '[]';
    $invoice->price = $price;
    $invoice->status = $status;
    $invoice->type = 'product';
    $invoice->save();

    return $invoice;
}

/**
 * @param array<string, float|string>|null $rates what one CNY is worth, or null to know nothing
 */
function exchangeRates(?array $rates, bool $fresh = true): void
{
    $redis = (new \App\Services\Cache())->initRedis();
    $redis->del('exchange_rates:CNY', 'exchange_rates_fresh:CNY');

    if ($rates !== null) {
        $redis->setex('exchange_rates:CNY', 60, json_encode(array_map(floatval(...), $rates)));
    }

    if ($rates !== null && $fresh) {
        $redis->setex('exchange_rates_fresh:CNY', 60, '1');
    }
}

function paymentSetting(string $item, string $value): void
{
    (new \App\Models\Config())->where('item', $item)->delete();
    (new \App\Models\Config())->insert(['item' => $item, 'value' => $value, 'type' => 'string']);
    \App\Models\Config::reload();
}

function importTestSettings(): void
{
    if (\App\Models\Config::query()->exists()) {
        ob_start();
        (new \App\Command\Tool(['xcat', 'Tool', 'importSetting']))->importSetting();
        ob_end_clean();

        return;
    }

    insertSettings(array_map(
        static fn (array $setting): array => ['value' => \App\Services\LegacyConfigFile::firstValue($setting)] + $setting,
        \App\Models\Config::shipped()
    ));
    \App\Models\Config::reload();
    \App\Services\Health::deployed();
}

function insertSettings(array $settings): void
{
    // SQL Server takes 2100 values at a time.
    foreach (array_chunk($settings, 100) as $rows) {
        \App\Services\DB::table('config')->insert($rows);
    }
}

function quickPasswordHash(string $password): string
{
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
}

/**
 * What a cron run does to orders
 */
function runOrderJobs(): void
{
    ob_start();

    try {
        \App\Services\Cron::processPendingOrder();
        \App\Services\Cron::renewPlans();
        \App\Services\Cron::expirePlans();
        \App\Services\Cron::resetPlanTraffic();
        \App\Services\Cron::processOrderActivation();
    } finally {
        ob_end_clean();
    }
}

function paymentCheckout(
    \App\Services\Gateway\Base $gateway,
    \App\Models\User $user,
    \App\Models\Invoice $invoice,
    array $params = []
): \Psr\Http\Message\ResponseInterface {
    $factory = new \GuzzleHttp\Psr7\HttpFactory();
    $request = (new \Slim\Http\Factory\DecoratedServerRequestFactory($factory))
        ->createServerRequest('POST', '/user/payment/purchase/' . $gateway::_name())
        ->withParsedBody(['invoice_id' => (string) $invoice->id, ...$params]);

    $previousUser = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = $user;

    try {
        return $gateway->purchase(
            $request,
            (new \Slim\Http\Factory\DecoratedResponseFactory($factory, $factory))->createResponse(),
            []
        );
    } finally {
        $GLOBALS['user'] = $previousUser;
    }
}

const RACERS = 16;

/**
 * Runs one process per entry, all let loose at the same moment.
 *
 * @param list<list<int|string>> $moves action, user id, target and coupon or comment of each process
 *
 * @return int how many of them were not refused
 */
function race(array $moves): int
{
    $running = [];

    foreach ($moves as $move) {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, BASE_PATH . '/tests/Fixtures/racer.php', ...array_map(strval(...), $move)],
            [['pipe', 'r'], ['pipe', 'w'], STDERR],
            $pipes
        );
        $running[] = [$process, ...$pipes];
    }

    expect(array_map(static fn (array $run): string|false => fgets($run[2]), $running))->each->toBe("ready\n");
    $start = sprintf("%.3F\n", microtime(true) + 0.05);

    foreach ($running as [, $input]) {
        fwrite($input, $start);
    }

    $results = array_map(static function (array $run): string {
        $output = trim(stream_get_contents($run[2]));
        proc_close($run[0]);

        return $output;
    }, $running);

    expect(array_diff($results, ['done', 'refused']))->toBe([]);

    return count(array_keys($results, 'done'));
}

/**
 * Other defaults for the settings that are not in the table. Nothing is written, so other processes do not see them.
 */
function shippedSettings(array $values): void
{
    \Closure::bind(static function () use ($values): void {
        self::$settings = null;
        self::$shipped = null;

        foreach ($values as $item => $value) {
            self::shipped();
            self::$shipped[$item]['value'] = $value;
        }
    }, null, \App\Models\Config::class)();
}

/**
 * Set a setting for this test: its row is added if importSetting has not run, and rolled back with the rest.
 */
function siteSetting(string $item, mixed $value): void
{
    $setting = \App\Models\Config::shipped()[$item];
    $setting['value'] = is_array($value) ? json_encode($value) : (string) (is_bool($value) ? (int) $value : $value);
    (new \App\Models\Config())->newQuery()->updateOrInsert(['item' => $item], $setting);
    \App\Models\Config::reload();
}
