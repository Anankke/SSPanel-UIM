<?php

declare(strict_types=1);

namespace App\Services;

use App\Command\Command as ConsoleCommand;
use App\Models\Node;
use App\Models\User;
use App\Services\Node\AliveIp;
use App\Services\Node\TrafficDelta;
use App\Services\Schedule\Job;
use App\Services\Subscribe\Base;
use Illuminate\Support\Collection;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Telegram\Bot\Commands\Command;
use function is_file;
use const BASE_PATH;

class Extension
{
    private static ?self $site = null;

    final public static function get(): self
    {
        return self::$site ??= is_file(BASE_PATH . '/local/extension.php')
            ? require BASE_PATH . '/local/extension.php'
            : new self();
    }

    /** @param App<ContainerInterface|null> $app */
    public function http(App $app): void
    {
    }

    // Before the node rate, not rounded. No side effects: the transaction may run again.
    public function billedTraffic(Node $node, TrafficDelta $delta): TrafficDelta
    {
        return $delta;
    }

    // Inside the transaction that billed the report. $billed is before the rate.
    /** @param list<TrafficDelta> $billed */
    public function trafficRecorded(Node $node, array $billed, float $rate, int $now): void
    {
    }

    // Between its renewals the push only passes the new ones; renewals and HTTP can pass all.
    /** @param list<AliveIp> $ips */
    public function aliveIpsRecorded(Node $node, array $ips, int $now): void
    {
    }

    public function nodeRequest(Node $node, ServerRequestInterface $request): void
    {
    }

    // registration() is then the one to check it: a visitor who cannot pass it still gets an account.
    public function showRegistrationCaptcha(string $invite_code): bool
    {
        return false;
    }

    /** @throws RegistrationRefused */
    public function registration(ServerRequestInterface $request): ?Registration
    {
        return null;
    }

    // Outside any transaction, so it may ask another service.
    public function checkinReward(User $user, int $megabytes): int
    {
        return $megabytes;
    }

    public function dayTradeName(): string
    {
        return '换流量';
    }

    public function autoDayTradeName(): string
    {
        return '自动换流量';
    }

    /** @return array<string, class-string<Base>> */
    public function subscribeFormats(): array
    {
        return [];
    }

    // {nodes} is still to become the nodes that the client can use.
    /**
     * @param array<string, mixed> $config
     * @param Collection<int, Node> $nodes
     *
     * @return array<string, mixed>
     */
    public function clashGroups(array $config, User $user, Collection $nodes): array
    {
        return $config;
    }

    /** @return list<Command> */
    public function telegramCommands(): array
    {
        return [];
    }

    /** @return array<string, class-string<ConsoleCommand>> */
    public function consoleCommands(): array
    {
        return [];
    }

    /** @return list<Job> */
    public function jobs(): array
    {
        return [];
    }
}
