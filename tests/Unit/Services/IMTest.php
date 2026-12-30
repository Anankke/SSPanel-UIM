<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\User;
use App\Services\DB;
use App\Services\IM;
use App\Services\IM\Discord;
use App\Services\IM\Slack;
use App\Services\IM\Telegram;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Ramsey\Uuid\Uuid;
use Tests\Fixtures\TelegramApiSpy;

require_once __DIR__ . '/../../../app/predefine.php';

beforeEach(function () {
    TelegramApiSpy::install();
    DB::init();
    DB::connection()->beginTransaction();

    imSetting('discord_bot_token', 'test-discord-token');
    imSetting('slack_token', 'test-slack-token');
    imSetting('telegram_token', '123456:test-telegram-token');
});

afterEach(function () {
    DB::connection()->rollBack();
});

function imSetting(string $item, string $value): void
{
    (new Config())->where('item', $item)->delete();
    (new Config())->insert(['item' => $item, 'value' => $value, 'type' => 'string']);
}

function imUser(int $type, string $value): User
{
    $user = new User();
    $user->email = 'im-' . bin2hex(random_bytes(6)) . '@example.com';
    $user->pass = '';
    $user->passwd = '';
    $user->uuid = Uuid::uuid4()->toString();
    $user->port = random_int(10000, 60000);
    $user->im_type = $type;
    $user->im_value = $value;
    $user->save();

    return $user;
}

function imMockClient(array $responses, array &$history): Client
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    return new Client(['handler' => $stack]);
}

it('routes the stored im_type to the matching client', function (int $type, string $client) {
    expect(IM::getClient($type))->toBeInstanceOf($client);
})->with([
    'slack' => [1, Slack::class],
    'discord' => [2, Discord::class],
    'telegram' => [4, Telegram::class],
    'unbound' => [0, Telegram::class],
    'unknown' => [3, Telegram::class],
]);

it('sends a Discord-bound user\'s notification to Discord', function () {
    $user = imUser(2, '123456789012345678');
    $history = [];
    $http = imMockClient([
        new Response(404, [], '{"message":"Unknown Channel","code":10003}'),
        new Response(200, [], '{"id":"987654321"}'),
        new Response(200, [], '{}'),
    ], $history);

    expect(IM::getClient($user->im_type))->toBeInstanceOf(Discord::class);

    (new Discord($http))->send($user->im_value, 'hello');

    expect($history)->toHaveCount(3);

    foreach ($history as $transaction) {
        expect($transaction['request']->getUri()->getHost())->toBe('discord.com');
    }

    $dm = $history[1]['request'];
    $message = $history[2]['request'];

    expect($history[0]['request']->getMethod())->toBe('GET')
        ->and(json_decode((string) $dm->getBody(), true)['recipient_id'])->toBe('123456789012345678')
        ->and($message->getUri()->getPath())->toBe('/api/v10/channels/987654321/messages')
        ->and(json_decode((string) $message->getBody(), true)['content'])->toBe('hello');
});

it('reports a message that Slack refuses', function () {
    $history = [];
    $http = imMockClient([new Response(200, [], '{"ok":false,"error":"invalid_auth"}')], $history);

    (new Slack($http))->send('U0123ABCD', 'hello');
})->throws(TransferException::class, 'invalid_auth');

it('sends a Slack-bound user\'s notification to Slack', function () {
    $user = imUser(1, 'U0123ABCD');
    $history = [];
    $http = imMockClient([new Response(200, [], '{"ok":true}')], $history);

    expect(IM::getClient($user->im_type))->toBeInstanceOf(Slack::class);

    (new Slack($http))->send($user->im_value, 'hello');

    $request = $history[0]['request'];
    $body = json_decode((string) $request->getBody(), true);

    expect($history)->toHaveCount(1)
        ->and($request->getMethod())->toBe('POST')
        ->and($request->getUri()->getHost())->toBe('slack.com')
        ->and($request->getUri()->getPath())->toBe('/api/chat.postMessage')
        ->and($body['channel'])->toBe('U0123ABCD')
        ->and($body['text'])->toBe('hello');
});

it('writes for Discord so that it shows the same', function (string $method, string $message, string $content) {
    $history = [];
    (new Discord(imMockClient([new Response(200), new Response(200, [], '{}')], $history)))->$method('1', $message);

    expect(json_decode((string) $history[1]['request']->getBody(), true)['content'])->toBe($content);
})->with([
    'a notice' => ['send', "HK_01 *IPv6* <b> [x](y) #1 \\\n- a-b https://a_b.example/_c_ 好_", "HK\\_01 \\*IPv6\\* \\<b\\> \\[x\\](y) \\#1 \\\\\n\\- a-b https://a_b.example/_c_ 好\\_"],
    'signs' => ['sendHtml', '<p>价格 * 0.8（_限时_）[活动] 5 &gt; 3 &amp; ~~x~~ `y`</p>', '价格 \* 0.8（\_限时\_）\[活动\] 5 \> 3 & \~\~x\~\~ \`y\`'],
    'formats' => ['sendHtml', '<p>今晚<strong> 23:00 </strong><strong><em>起</em></strong><em>维护</em>，<a href="https://example.com/a_(b)">说 *明*</a></p>', '今晚 **23:00** ***起***' . "\u{200B}" . '*维护*，[说 \*明\*](https://example.com/a_%28b%29)'],
    'addresses' => ['sendHtml', '<a href="https://example.com/a_b">https://example.com/a_b</a> <a href="https://example.com/c">https://example.com</a> <a href="https://example.com/d">[1</a>', '<https://example.com/a_b> https://example.com (https://example.com/c ) \[1 (https://example.com/d )'],
    'an address before other words' => ['sendHtml', '<p>官网<a href="https://a.example">https://a.example</a>，备用</p>', '官网<https://a.example>，备用'],
    'indented code' => ['sendHtml', "<pre>  - a\n  - b\n</pre><p>x</p><pre>  c</pre>", "```\n  - a\n  - b\n```\n\nx\n\n`  c`"],
    'code with marks' => ['sendHtml', "<pre>a <b> b</b>\n  c</pre>", "`a` **` b`**\n`  c`"],
    'code' => ['sendHtml', '<p><code>a_b</code> <code>a`b</code></p><pre>*c*' . "\n" . 'd</pre>', "`a_b` `` a`b ``\n\n```\n*c*\nd\n```"],
]);

it('gives up on Discord and Slack when they do not answer', function () {
    $history = [];
    (new Discord(imMockClient([new Response(404), new Response(200, [], '{"id":"1"}'), new Response(200)], $history)))->send('1', 'hello');
    (new Slack(imMockClient([new Response(200, [], '{"ok":true}')], $history)))->send('1', 'hello');

    expect(array_map(static fn (array $sent): array => [$sent['options']['connect_timeout'] ?? null, $sent['options']['timeout'] ?? null], $history))
        ->toBe(array_fill(0, 4, [10, 30]));
});

it('sends Slack a long message without blocks', function (int $length, bool $isLong) {
    $history = [];
    $address = 'https://example.com/?a=1&b=%7C';
    $text = str_repeat('字', $length - mb_strlen('a>b' . $address));
    (new Slack(imMockClient([new Response(200, [], '{"ok":true}')], $history)))->sendHtml('C1', $text . '<a href="' . htmlspecialchars($address) . '">a>b</a>');
    $body = json_decode((string) $history[0]['request']->getBody(), true);

    expect(isset($body['blocks']))->toBe(! $isLong)
        ->and($body['text'])->toBe($text . ($isLong ? '<https://example.com/?a=1&amp;b=%7C|a&gt;b>' : 'a&gt;b'));
})->with([
    'fits' => [12000, false],
    'too long' => [12001, true],
]);

it('gives Slack the formats next to the text', function () {
    $history = [];
    $http = imMockClient([new Response(200, [], '{"ok":true}'), new Response(200, [], '{"ok":true}')], $history);
    (new Slack($http))->sendHtml('C1', '<p>价格 * 0.8 &lt;<strong>今_晚</strong>&gt; <a href="https://example.com/?a=1&amp;b=2"><em>说明</em></a></p>');
    (new Slack($http))->send('C1', 'HK_01 *a* <b> & c');
    [$html, $plain] = array_map(static fn (array $sent): array => json_decode((string) $sent['request']->getBody(), true), $history);

    expect($html['text'])->toBe('价格 * 0.8 &lt;今_晚&gt; 说明')
        ->and($html['blocks'])->toBe([['type' => 'rich_text', 'elements' => [['type' => 'rich_text_section', 'elements' => [
            ['type' => 'text', 'text' => '价格 * 0.8 <'],
            ['type' => 'text', 'text' => '今_晚', 'style' => ['bold' => true]],
            ['type' => 'text', 'text' => '> '],
            ['type' => 'link', 'text' => '说明', 'url' => 'https://example.com/?a=1&b=2', 'style' => ['italic' => true]],
        ]]]]])
        ->and($plain['text'])->toBe('HK_01 *a* &lt;b&gt; &amp; c')
        ->and($plain['blocks'][0]['elements'][0]['elements'])->toBe([['type' => 'text', 'text' => 'HK_01 *a* <b> & c']]);
});

it('sends as much as a chat takes', function (string $client, int $limit, string $text) {
    $history = [];
    $http = imMockClient([new Response(200, [], '{"ok":true}'), new Response(200, [], '{"ok":true}')], $history);
    $end = '<p>更多：<br><a href="https://example.com/a_b">https://example.com/a_b</a></p>';
    (new $client($http))->sendHtml('1', '<p><b>题_目</b></p><p>' . $text . '</p>', $end, '……');
    $body = json_decode((string) end($history)['request']->getBody(), true);
    $sent = $body['content'] ?? $body['text'];

    expect(intdiv(strlen(mb_convert_encoding($sent, 'UTF-16LE', 'UTF-8')), 2))->toBeLessThanOrEqual($limit)->toBeGreaterThan($limit - 10)
        ->and($sent)->toContain('题')->toContain("……\n\n更多：\n")
        ->and(str_ends_with($sent, 'https://example.com/a_b>'))->toBeTrue();
})->with([
    'Discord' => [Discord::class, 2000],
    'Slack' => [Slack::class, 40000],
])->with([
    'plain' => [str_repeat('字', 50000)],
    'signs' => [str_repeat('*_&amp;🎉', 20000)],
    'bold' => ['<b>' . str_repeat('ab', 30000) . '</b>'],
]);

it('counts the lines that a chat does not take', function (int $rows) {
    $history = [];
    $html = '共 ' . $rows . ' 笔<br><br><table><tr><td>金额</td><td>用户</td></tr>'
        . implode('', array_map(static fn (int $row): string => "<tr><td>{$row}</td><td>a_{$row}</td></tr>", range(1, $rows))) . '</table>';
    (new Discord(imMockClient([new Response(200), new Response(200, [], '{}')], $history)))->sendHtml('1', $html, '<p>更多</p>', '还有 {count} 笔没列');
    $lines = explode("\n", json_decode((string) $history[1]['request']->getBody(), true)['content']);
    $shown = count(preg_grep('/^\d+ \\\\\| a\\\\_\d+$/', $lines));

    expect($lines[0])->toBe("共 {$rows} 笔")
        ->and($shown)->toBeGreaterThan(50)
        ->and(end($lines))->toBe('更多')
        ->and(array_slice($lines, 3 + $shown))->toBe($shown === $rows ? ['', '更多'] : ['还有 ' . ($rows - $shown) . ' 笔没列', '', '更多']);
})->with(['fits' => [100], 'too long' => [1000]]);

it('sends a link in full or not at all', function (int $before, int $after, bool $has_link) {
    $history = [];
    $address = 'https://example.com/' . str_repeat('a', 80);
    $html = str_repeat('字', $before) . '<a href="' . $address . '">' . $address . '</a>' . str_repeat('文', $after);
    (new Discord(imMockClient([new Response(200), new Response(200, [], '{}')], $history)))->sendHtml('1', $html);
    $sent = json_decode((string) $history[1]['request']->getBody(), true)['content'];

    expect(mb_strlen($sent))->toBe($has_link ? 2000 : $before + 2)
        ->and($sent)->toStartWith(str_repeat('字', $before) . ($has_link ? '<' . $address . '>文' : '……'));
})->with(['fits' => [1830, 1870, true], 'does not fit' => [1950, 1870, false]]);

it('cuts a message of any length', function () {
    $history = [];
    (new Discord(imMockClient([new Response(200), new Response(200, [], '{}')], $history)))->sendHtml('1', str_repeat('字 ', 600000));

    expect(json_decode((string) $history[1]['request']->getBody(), true)['content'])->toEndWith('……');
});
