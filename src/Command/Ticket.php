<?php

declare(strict_types=1);

namespace App\Command;

use App\Services\TicketNotice;
use App\Services\TicketRefused;
use App\Services\Tickets;
use App\Services\TicketSupport;
use InvalidArgumentException;
use RuntimeException;
use function array_key_exists;
use function array_shift;
use function array_slice;
use function count;
use function fwrite;
use function mb_strlen;
use function preg_match;
use function rtrim;
use function str_starts_with;
use function stream_get_contents;
use function trim;
use const PHP_EOL;
use const STDERR;
use const STDIN;
use const STDOUT;

final class Ticket extends Command
{
    private const int TITLE_LENGTH = 255;
    private const array OPTIONS = [
        'check' => [],
        'open' => ['--type' => 'other', '--notice' => TicketNotice::Link->value],
        'reply' => ['--notice' => TicketNotice::Link->value, '--close' => ''],
    ];

    public string $description = <<<EOL
├─=: php xcat Ticket [选项]
│ ├─ check <用户编号或邮箱> - 只看能不能给这个用户开工单，什么都不写；能就退出 0，不能就写明原因、退出 1
│ ├─ open <用户编号或邮箱> <主题> [--type howto|billing|account|other] [--notice link|content] - 给用户开一张工单，正文从标准输入读；通知默认只带链接，content 连正文一起发
│ └─ reply <工单号> [--notice link|content] [--close] - 回复一张工单，正文和通知同上；已经关闭的会重新打开，--close 回复完就关闭，回复了却没关上的退出 3

EOL;

    public function boot(): void
    {
        exit($this->run(array_slice($this->argv ?? [], 2), STDIN, STDOUT, STDERR));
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
            [$action, $words, $options] = self::parse($args);
        } catch (InvalidArgumentException $e) {
            fwrite($stderr, $e->getMessage() . PHP_EOL . $this->description);

            return 2;
        }

        $notice = TicketNotice::tryFrom($options['--notice'] ?? TicketNotice::Link->value);

        if ($notice === null) {
            fwrite($stderr, '--notice 只认 link 和 content，这次按 link 发' . PHP_EOL);
        }

        try {
            if ($action === 'check') {
                TicketSupport::assertReadableBy(TicketSupport::user($words[0]));

                return 0;
            }

            $comment = rtrim((string) stream_get_contents($stdin), "\r\n");
            $notice ??= TicketNotice::Link;
            $ticket = $action === 'open'
                ? TicketSupport::open(TicketSupport::user($words[0]), $words[1], $options['--type'] ?? '', $comment, $notice)
                : TicketSupport::reply((int) $words[0], trim($comment) === '' ? '' : $comment, $notice);
        } catch (TicketRefused $e) {
            fwrite($stderr, $e->getMessage() . PHP_EOL);

            return 1;
        }

        fwrite($stdout, $ticket->id . ' ' . $_ENV['baseUrl'] . '/admin/ticket/' . $ticket->id . '/view' . PHP_EOL);

        if (! $ticket->isUserTold) {
            fwrite($stderr, TicketSupport::UNTOLD . PHP_EOL);
        }

        if (($options['--close'] ?? '') !== '') {
            try {
                Tickets::close($ticket->id);
            } catch (RuntimeException $e) {
                fwrite($stderr, '已经回复，但没有关闭：' . $e->getMessage() . PHP_EOL);

                return 3;
            }
        }

        return 0;
    }

    /**
     * @param array<int, string> $args
     *
     * @return array{string, array<int, string>, array<string, string>}
     */
    private static function parse(array $args): array
    {
        $action = array_shift($args) ?? '';
        $options = self::OPTIONS[$action] ?? throw new InvalidArgumentException('第一个词要是 check、open 或 reply');
        $words = [];

        while ($args !== []) {
            $word = array_shift($args);

            if (! str_starts_with($word, '--')) {
                $words[] = $word;
            } elseif ($word === '--close' && array_key_exists($word, $options)) {
                $options[$word] = $word;
            } elseif (array_key_exists($word, $options) && $args !== [] && ! str_starts_with($args[0], '--')) {
                $options[$word] = array_shift($args);
            } else {
                throw new InvalidArgumentException($word . ' 不是这里能用的选项，或者后面没有写值；主题不能以 -- 开头');
            }
        }

        $wrong = self::wrong($action, $words);

        return $wrong === null ? [$action, $words, $options] : throw new InvalidArgumentException($wrong);
    }

    /**
     * @param array<int, string> $words
     */
    private static function wrong(string $action, array $words): ?string
    {
        return match (true) {
            $action === 'open' && count($words) !== 2 => '要写用户和主题，主题有空格的加引号，不能以 -- 开头',
            $action === 'open' && mb_strlen($words[1]) > self::TITLE_LENGTH => '主题最多 ' . self::TITLE_LENGTH . ' 字，这个有 ' . mb_strlen($words[1]) . ' 字',
            $action === 'reply' && (count($words) !== 1 || preg_match('/^[1-9]\d*$/D', $words[0]) !== 1) => '要写一个工单号，是正整数',
            $action === 'check' && count($words) !== 1 => '要写一个用户编号或邮箱',
            default => null,
        };
    }
}
