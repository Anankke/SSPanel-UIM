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

/**
 * What a site adds to the panel. local/extension.php, not part of this repository, returns an object of the site's own
 * subclass; its other classes are App\Local\… in local/src.
 */
class Extension
{
    private static ?self $site = null;

    final public static function get(): self
    {
        return self::$site ??= is_file(BASE_PATH . '/local/extension.php')
            ? require BASE_PATH . '/local/extension.php'
            : new self();
    }

    /**
     * Extra routes and middleware. Called after the core routes, before ErrorHandler is added.
     *
     * @param App<ContainerInterface|null> $app
     */
    public function http(App $app): void
    {
    }

    /**
     * What one user is billed for in one report, before the node rate; not rounded, no side effects: the transaction may run again.
     */
    public function billedTraffic(Node $node, TrafficDelta $delta): TrafficDelta
    {
        return $delta;
    }

    /**
     * Inside the transaction that billed a report, once per report.
     *
     * @param list<TrafficDelta> $billed as returned by billedTraffic(), before the rate
     */
    public function trafficRecorded(Node $node, array $billed, float $rate, int $now): void
    {
    }

    /**
     * After the online addresses of a report were stored. Of a node that is connected to the push, all that are online
     * once a minute, and in between those that are new.
     *
     * @param list<AliveIp> $ips
     */
    public function aliveIpsRecorded(Node $node, array $ips, int $now): void
    {
    }

    /**
     * After a node request passed authentication.
     */
    public function nodeRequest(Node $node, ServerRequestInterface $request): void
    {
    }

    /**
     * Whether the register page asks for a captcha where the setting does not. registration() is then the one to check
     * it: a visitor who cannot pass it still gets an account.
     */
    public function showRegistrationCaptcha(string $invite_code): bool
    {
        return false;
    }

    /**
     * A registration that passed every core check, before the invite code is used.
     *
     * @throws RegistrationRefused to refuse it
     */
    public function registration(ServerRequestInterface $request): ?Registration
    {
        return null;
    }

    /**
     * How much traffic a check-in gives, from what the core drew. Outside any transaction, so it may ask another service.
     */
    public function checkinReward(User $user, int $megabytes): int
    {
        return $megabytes;
    }

    /**
     * What the pages and mails call giving up days of the class for traffic.
     */
    public function dayTradeName(): string
    {
        return '换流量';
    }

    /**
     * The same, done by the panel when the traffic runs low.
     */
    public function autoDayTradeName(): string
    {
        return '自动换流量';
    }

    /**
     * Subscription formats beyond the core ones.
     *
     * @return array<string, class-string<Base>> by name
     */
    public function subscribeFormats(): array
    {
        return [];
    }

    /**
     * Clash_Group_Config, or Stash_Group_Config, for one user, before {nodes} become the nodes that the client can use.
     *
     * @param array<string, mixed> $config
     * @param Collection<int, Node> $nodes
     *
     * @return array<string, mixed>
     */
    public function clashGroups(array $config, User $user, Collection $nodes): array
    {
        return $config;
    }

    /**
     * Telegram commands beyond the core ones.
     *
     * @return list<Command>
     */
    public function telegramCommands(): array
    {
        return [];
    }

    /**
     * Commands of xcat beyond the core ones.
     *
     * @return array<string, class-string<ConsoleCommand>> by name
     */
    public function consoleCommands(): array
    {
        return [];
    }

    /**
     * Run on the same schedule as the core jobs, after them.
     *
     * @return list<Job>
     */
    public function jobs(): array
    {
        return [];
    }
}
