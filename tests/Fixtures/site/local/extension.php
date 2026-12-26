<?php

declare(strict_types=1);

use App\Command\Command as ConsoleCommand;
use App\Models\Node;
use App\Models\User;
use App\Services\AccountStanding;
use App\Services\Extension;
use App\Services\Node\TrafficDelta;
use App\Services\Registration;
use App\Services\RegistrationRefused;
use App\Services\Schedule\Job;
use App\Services\Subscribe;
use App\Services\Subscribe\Base;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\App;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Telegram\Bot\Commands\Command;

final class SiteFormat extends Base
{
    public function getContent($user): string
    {
        return 'user ' . $user->id;
    }
}

final class SiteCommand extends Command
{
    protected string $name = 'site';
    protected string $description = 'A command of the site';

    public function handle(): void
    {
        file_put_contents(BASE_PATH . '/command.txt', $this->update->message->from->id);
    }
}

final class SiteConsoleCommand extends ConsoleCommand
{
    public string $description = '├─=: php xcat Greet';

    public function boot(): void
    {
        echo 'hello ' . $this->argv[2];
    }
}

final readonly class SiteRegistration implements Registration
{
    public function __construct(private bool $banned)
    {
    }

    public function apply(User $user): void
    {
        if ($this->banned) {
            AccountStanding::banNew($user, 'Not welcome');
            $user->remark = 'banned by the site';
        }
    }

    public function saved(User $user): void
    {
        file_put_contents(BASE_PATH . '/registered.txt', $user->id . ' ', FILE_APPEND);
    }
}

return new class() extends Extension {
    public function http(App $app): void
    {
        $app->get('/hello', static fn (ServerRequest $request, Response $response): Response => $response->write('hello'));
        $app->get('/link/{token}', static fn (
            ServerRequest $request,
            Response $response,
            array $args
        ): ResponseInterface => Subscribe::respond($request, $response, $args['token'], $request->getQueryParam('type')));
        $app->add(static fn (
            ServerRequestInterface $request,
            RequestHandlerInterface $handler
        ): ResponseInterface => $handler->handle($request)->withHeader('X-Site', 'seen'));
    }

    public function billedTraffic(Node $node, TrafficDelta $delta): TrafficDelta
    {
        return new TrafficDelta($delta->user_id, $delta->up * 1.15, $delta->down * 1.15);
    }

    public function trafficRecorded(Node $node, array $billed, float $rate, int $now): void
    {
        $this->note('traffic', $node, [$rate, $billed]);
    }

    public function aliveIpsRecorded(Node $node, array $ips, int $now): void
    {
        $this->note('alive', $node, $ips);
    }

    public function nodeRequest(Node $node, ServerRequestInterface $request): void
    {
        $this->note('request', $node, [$request->getUri()->getPath()]);
    }

    public function showRegistrationCaptcha(string $invite_code): bool
    {
        return $invite_code === 'trial';
    }

    public function registration(ServerRequestInterface $request): Registration
    {
        $email = $request->getParsedBody()['email'];

        if (str_starts_with($email, 'refused')) {
            throw new RegistrationRefused('Not from here');
        }

        return new SiteRegistration(str_starts_with($email, 'banned'));
    }

    public function subscribeFormats(): array
    {
        return ['site' => SiteFormat::class, 'json' => SiteFormat::class];
    }

    public function telegramCommands(): array
    {
        return [new SiteCommand()];
    }

    public function consoleCommands(): array
    {
        return ['Greet' => SiteConsoleCommand::class, 'Tool' => SiteConsoleCommand::class];
    }

    public function jobs(): array
    {
        return [
            Job::everyRun('site_fail', static fn () => throw new RuntimeException('no room')),
            Job::everyRun('site_note', fn () => file_put_contents(BASE_PATH . '/job.txt', 'ran')),
        ];
    }

    private function note(string $what, Node $node, array $rows): void
    {
        file_put_contents(BASE_PATH . '/notes', json_encode([$what, $node->id, $rows]) . PHP_EOL, FILE_APPEND);
    }
};
