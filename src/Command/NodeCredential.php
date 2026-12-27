<?php

declare(strict_types=1);

namespace App\Command;

use App\Services\Node\NodeCredential as Credential;
use App\Services\Node\NodeCredentialException;
use Throwable;
use function array_diff;
use function array_key_exists;
use function array_keys;
use function array_shift;
use function array_slice;
use function fwrite;
use function implode;
use function in_array;
use function is_string;
use function json_encode;
use function preg_match;
use function str_starts_with;
use function stream_get_contents;
use function substr;
use function time;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_EOL;
use const STDERR;
use const STDIN;
use const STDOUT;

final class NodeCredential extends Command
{
    private const FLAGS = ['include-revoked', 'same-key'];
    private const OPTIONS = [
        'issue' => ['node-id', 'deployment', 'purpose', 'same-key'],
        'revoke' => ['credential-id', 'deployment', 'node-id', 'purpose'],
        'list' => ['node-id', 'deployment', 'deployment-prefix', 'purpose', 'include-revoked'],
        'legacy-close' => ['node-id'],
        'legacy-list' => [],
    ];

    public string $description = <<<EOL
├─=: php xcat NodeCredential [选项] - 节点专用密钥，结果是一行 JSON
│ ├─ issue --node-id <id> --deployment <主机>/<实例> --purpose node|test_heartbeat - 签发，从 stdin 读密钥的 SHA-256
│ ├─ issue --node-id <id> --deployment <主机>/<实例> --same-key - 让这份部署在用的密钥也管这个节点
│ ├─ revoke --credential-id <id> [--deployment <部署>] - 撤销一个
│ ├─ revoke --deployment <部署> [--node-id <id>] [--purpose <用途>] - 撤销一份部署的
│ ├─ list [--node-id <id>] [--deployment <部署> | --deployment-prefix <主机>/] [--purpose <用途>] [--include-revoked]
│ ├─ legacy-close --node-id <id> - 这个节点不再接受全站 muKey，不能再打开
│ └─ legacy-list - 仍接受全站 muKey 的节点

EOL;

    public function boot(): void
    {
        $args = array_slice($this->argv, 2);

        if ($args === []) {
            echo $this->description;

            return;
        }

        exit($this->run($args, STDIN, STDOUT, STDERR));
    }

    /**
     * @param array<int, string> $args
     * @param resource $stdin
     * @param resource $stdout
     * @param resource $stderr
     */
    public function run(array $args, $stdin, $stdout, $stderr): int
    {
        try {
            fwrite($stdout, self::json($this->dispatch($args, $stdin)));

            return 0;
        } catch (NodeCredentialException $e) {
            fwrite($stderr, self::json(['error' => $e->error, 'message' => $e->getMessage()]));

            return $e->exit_code;
        } catch (Throwable $e) {
            // 数据库异常的消息里带着绑定值，其中有校验值
            fwrite($stderr, self::json(['error' => 'internal', 'message' => $e::class]));

            return 1;
        }
    }

    /**
     * @param array<int, string> $args
     * @param resource $stdin
     *
     * @return array<string, mixed>
     */
    private function dispatch(array $args, $stdin): array
    {
        $action = array_shift($args);

        if (! array_key_exists($action, self::OPTIONS)) {
            throw self::usage('actions: ' . implode(', ', array_keys(self::OPTIONS)));
        }

        $options = self::options($args, self::OPTIONS[$action]);

        return match ($action) {
            'issue' => $this->issue($options, $stdin),
            'revoke' => $this->revoke($options),
            'list' => $this->list($options),
            'legacy-close' => $this->legacyClose($options),
            'legacy-list' => ['result' => 'legacy', 'nodes' => Credential::legacyList()],
        };
    }

    private function issue(array $options, $stdin): array
    {
        if (isset($options['same-key'])) {
            self::need($options, 'issue --same-key', ['node-id', 'deployment']);

            if (isset($options['purpose'])) {
                throw self::usage('--same-key and --purpose exclude each other');
            }

            return Credential::issueSameKey(self::id($options['node-id'], 'node'), $options['deployment'], time());
        }

        self::need($options, 'issue', ['node-id', 'deployment', 'purpose']);

        if (preg_match('/\A([0-9a-f]{64})\n?\z/', (string) stream_get_contents($stdin), $matches) !== 1) {
            throw new NodeCredentialException(
                'invalid_verifier',
                2,
                'stdin must hold one line of 64 lowercase hex digits (SHA-256 of the key)'
            );
        }

        return Credential::issue(
            self::id($options['node-id'], 'node'),
            $options['deployment'],
            $options['purpose'],
            $matches[1],
            time()
        );
    }

    private function revoke(array $options): array
    {
        if (! isset($options['credential-id'])) {
            self::need($options, 'revoke', ['deployment']);

            return Credential::revokeByDeployment(
                $options['deployment'],
                self::id($options['node-id'] ?? null, 'node'),
                $options['purpose'] ?? null,
                time()
            );
        }

        if (isset($options['node-id']) || isset($options['purpose'])) {
            throw self::usage('--node-id and --purpose go with --deployment, not --credential-id');
        }

        return Credential::revokeById(
            self::id($options['credential-id'], 'credential'),
            $options['deployment'] ?? null,
            time()
        );
    }

    private function list(array $options): array
    {
        if (isset($options['deployment'], $options['deployment-prefix'])) {
            throw self::usage('--deployment and --deployment-prefix exclude each other');
        }

        $credentials = Credential::list(
            self::id($options['node-id'] ?? null, 'node'),
            $options['deployment'] ?? null,
            $options['deployment-prefix'] ?? null,
            $options['purpose'] ?? null,
            isset($options['include-revoked'])
        );

        return ['result' => 'list', 'credentials' => $credentials];
    }

    private function legacyClose(array $options): array
    {
        self::need($options, 'legacy-close', ['node-id']);
        $node_id = self::id($options['node-id'], 'node');

        return ['result' => Credential::legacyClose($node_id), 'node_id' => $node_id];
    }

    /**
     * @param array<int, string> $args
     * @param array<int, string> $allowed
     *
     * @return array<string, string>
     */
    private static function options(array $args, array $allowed): array
    {
        $options = [];

        while ($args !== []) {
            $word = array_shift($args);
            $name = substr($word, 2);

            if (! str_starts_with($word, '--') || array_diff([$name], $allowed) !== []) {
                // 不回显这个词：误贴的密钥不能进输出
                throw self::usage('unexpected argument; options are --' . implode(' --', $allowed));
            }

            if (isset($options[$name])) {
                throw self::usage("--{$name} given twice");
            }

            $value = in_array($name, self::FLAGS, true) ? '' : array_shift($args);

            if (! is_string($value) || str_starts_with($value, '--')) {
                throw self::usage("--{$name} needs a value");
            }

            $options[$name] = $value;
        }

        return $options;
    }

    private static function need(array $options, string $action, array $names): void
    {
        foreach ($names as $name) {
            if (! isset($options[$name])) {
                throw self::usage("{$action} needs --{$name}");
            }
        }
    }

    private static function id(?string $value, string $what): ?int
    {
        if ($value === null) {
            return null;
        }

        if (preg_match('/\A[1-9][0-9]{0,17}\z/', $value) !== 1) {
            throw new NodeCredentialException(
                $what === 'node' ? 'invalid_node' : 'usage',
                2,
                "a {$what} id is a positive integer"
            );
        }

        return (int) $value;
    }

    private static function usage(string $message): NodeCredentialException
    {
        return new NodeCredentialException('usage', 2, $message);
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
    }
}
