<?php

declare(strict_types=1);

namespace App\Command;

use App\Services\DB;
use App\Services\Maintenance;
use App\Services\Node\NodePush as Push;
use App\Services\Node\PushStatus;
use App\Services\Node\PushSubscription;
use Closure;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Timer;
use Workerman\Worker;
use function array_all;
use function clearstatcache;
use function filemtime;
use function fopen;
use function function_exists;
use function ini_set;
use function max;
use function microtime;
use function posix_getppid;
use function posix_kill;
use function sys_get_temp_dir;
use function tempnam;
use function time;
use const BASE_PATH;
use const PHP_EOL;
use const SIGTERM;
use const STDERR;

final class NodePush extends Command
{
    private const LISTEN = '127.0.0.1:8076';
    // Workerman 用到的
    private const NEEDED = ['pcntl_signal', 'pcntl_signal_dispatch', 'pcntl_alarm', 'pcntl_fork', 'pcntl_wait'];
    // 到期、手工改的库，没有人来说
    private const COMPARE_EVERY = 60;
    // 短于 NodeService::ALIVE_WINDOW
    private const RENEW_EVERY = 60;
    // 连着来的几声合成一次
    private const GATHER = 0.2;
    // 比一遍用了多久，至少歇它的几倍
    private const REST = 10;
    private const RETRY_AFTER = 3;
    private const PING_EVERY = 55;
    private const ALIVE_EVERY = 10;
    // 连着的节点不再自己来拉，比不出来就得放它们回去拉
    private const GIVE_UP_AFTER = 60;
    // Workerman 发不出去的先存着，存满就丢，缺省 1 MB 装不下两万人的用户表
    private const SEND_BUFFER = 32 * 1024 * 1024;

    public string $description = <<<EOL
├─=: php xcat NodePush [地址:端口] - 常驻，用户和节点的改动几秒内推给连着的节点，默认听 127.0.0.1:8076；网站关着或改了 .config.php 时自己退出，由 systemd 或 Docker 再起
EOL;

    private Push $push;
    private int $compared_at;
    private bool $is_waiting = false;
    private float $rests_until = 0;
    private int $config_changed_at;

    public function boot(): void
    {
        if (! array_all(self::NEEDED, static fn (string $function): bool => function_exists($function))) {
            echo '命令行的 PHP 没有 pcntl 扩展，或者它的函数被 disable_functions 关掉了，节点推送起不来' . PHP_EOL;
            exit(1);
        }

        ini_set('memory_limit', '-1');
        DB::connection()->disableQueryLog();
        // Workerman 另起一个进程干活，两个进程不能共用一条数据库连接
        DB::connection()->disconnect();

        Worker::$command = 'start -q';
        Worker::$pidFile = (string) tempnam(sys_get_temp_dir(), 'node-push');
        Worker::$statusFile = Worker::$pidFile . '.status';
        Worker::$logFile = '/dev/null';
        // systemd 的 STDOUT 是个套接字，Workerman 以为它断了，什么都不写
        Worker::$outputStream = fopen('php://output', 'w') ?: STDERR;
        TcpConnection::$defaultMaxSendBufferSize = self::SEND_BUFFER;

        $worker = new Worker('websocket://' . ($this->argv[2] ?? self::LISTEN));
        $worker->name = 'node-push';
        $worker->onWorkerStart = $this->start(...);
        $worker->onWebSocketConnected = $this->join(...);
        $worker->onMessage = fn (TcpConnection $connection, string $message) => self::attempt(function () use ($connection, $message): void {
            if ($this->push->heard($connection->id, $message)) {
                $this->compareSoon();
            }
        });
        $worker->onClose = fn (TcpConnection $connection) => $this->push->leave($connection->id);
        $worker->onWorkerStop = static fn () => self::attempt(PushStatus::stopped(...));
        Worker::runAll();

        // It only comes back when it could not start
        exit(1);
    }

    private function start(): void
    {
        $this->push = new Push(Worker::log(...));
        $this->compared_at = time();
        $this->config_changed_at = self::configChangedAt();

        // 刚改完就来读，从库可能还没有
        DB::connection()->useWriteConnectionWhenReading();

        Timer::repeat(1, $this->watch(...));
        Timer::repeat(self::PING_EVERY, $this->push->ping(...));
        Timer::repeat(self::COMPARE_EVERY, $this->compareSoon(...));
        Timer::repeat(self::RENEW_EVERY, fn () => self::attempt($this->push->renewDevices(...)));
        Timer::repeat(self::ALIVE_EVERY, $this->sayAlive(...));
        $this->sayAlive();
        new PushSubscription($this->compareSoon(...));
    }

    private function join(TcpConnection $connection, Request $request): void
    {
        $joined = self::attempt(fn () => $this->push->join(
            $connection->id,
            self::psrRequest($connection, $request),
            static fn (string $message): bool => $connection->send($message) !== false,
            static fn (?string $message) => $connection->close($message)
        ));

        if (! $joined) {
            $connection->close();

            return;
        }

        $this->compareSoon();
        Timer::delay(Push::REPEAT_AFTER, $this->compareSoon(...));
    }

    private function compareSoon(): void
    {
        if (! $this->is_waiting) {
            $this->is_waiting = true;
            Timer::delay(max(self::GATHER, $this->rests_until - microtime(true)), $this->compare(...));
        }
    }

    private function compare(): void
    {
        $this->is_waiting = false;
        $start = microtime(true);
        $is_done = false;
        $has_compared = self::attempt(function () use (&$is_done): void {
            $is_done = $this->push->compare();
        });
        $this->rests_until = microtime(true) + ($has_compared ? self::REST * (microtime(true) - $start) : self::RETRY_AFTER);

        if ($has_compared) {
            $this->compared_at = time();
        } elseif (time() - $this->compared_at > self::GIVE_UP_AFTER + self::COMPARE_EVERY) {
            self::leave();
        }

        if (! $is_done) {
            $this->compareSoon();
        }
    }

    private function sayAlive(): void
    {
        self::attempt(fn () => PushStatus::alive($this->push->nodeCount()));
    }

    private function watch(): void
    {
        clearstatcache();

        if (Maintenance::state() !== null || self::configChangedAt() !== $this->config_changed_at) {
            self::leave();
        }
    }

    /**
     * 只退出干活的进程，Workerman 会用旧代码再起一个，所以先让主进程停下
     */
    private static function leave(): void
    {
        posix_kill(posix_getppid(), SIGTERM);
        Worker::stopAll();
    }

    private static function attempt(Closure $do): bool
    {
        try {
            $do();
        } catch (Throwable $e) {
            Worker::log($e::class . ': ' . $e->getMessage());

            return false;
        }

        return true;
    }

    private static function configChangedAt(): int
    {
        return (int) filemtime(BASE_PATH . '/config/.config.php');
    }

    private static function psrRequest(TcpConnection $connection, Request $request): ServerRequestInterface
    {
        return (new ServerRequest(
            'GET',
            '/ws/node',
            ['Host' => (string) $request->header('host')],
            null,
            '1.1',
            // 只有本站的 Nginx 或 Caddy 连得到这里，来源地址由它写
            ['REMOTE_ADDR' => $request->header('x-real-ip', $connection->getRemoteIp())]
        ))->withQueryParams($request->get());
    }
}
