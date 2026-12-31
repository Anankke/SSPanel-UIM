<?php

declare(strict_types=1);

use App\Models\Ann;
use App\Models\Config;
use App\Models\User;
use App\Services\DB;
use Tests\Fixtures\TelegramApiSpy;

beforeEach(function () {
    TelegramApiSpy::install();
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->env = $_ENV;
    unset($_ENV['mailUrl']);

    foreach ([
        'im_bot_group_notify_ann_create' => 1, 'im_bot_group_notify_ann_update' => 1, 'enable_telegram_group_notify' => 1,
        'telegram_token' => TelegramApiSpy::TOKEN, 'telegram_chatid' => '-5',
    ] as $item => $value) {
        Config::set($item, $value);
    }

    $this->previousUser = $GLOBALS['user'] ?? null;
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;
    $this->publish = function (string $html): array {
        TelegramApiSpy::$messages = [];
        $added = $this->post('/admin/announcement', ['status' => 1, 'sort' => 0, 'email_notify' => 'false', 'email_notify_class' => 0, 'content' => $html]);
        $changed = $this->put('/admin/announcement/' . Ann::query()->max('id'), ['status' => 1, 'sort' => 0, 'content' => $html]);

        expect(json_decode((string) $added->getBody(), true))->toBe(['ret' => 1, 'msg' => '公告添加成功'])
            ->and(json_decode((string) $changed->getBody(), true))->toBe(['ret' => 1, 'msg' => '公告更新成功']);
        [$new, $edited] = TelegramApiSpy::shown();
        expect($new[0])->toStartWith("新公告：\n\n")
            ->and($edited[0])->toBe('公告更新：' . mb_substr($new[0], 4))
            ->and(array_column($edited[1], 1))->toBe(array_column($new[1], 1));

        return [mb_substr($new[0], 6), $new[1]];
    };
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    $_ENV = $this->env;
    DB::connection()->rollBack();
});

it('shows an announcement in the group the way it is written', function (string $html, string $text, array $formats = []) {
    expect(($this->publish)($html))->toBe([$text, $formats]);
})->with([
    'signs' => ['<p>1. 价格 * 0.8（_限时_）#1 [活动] a_b_c 5 &gt; 3 &lt; 4 &amp; ~~x~~ `y` \*</p>', '1. 价格 * 0.8（_限时_）#1 [活动] a_b_c 5 > 3 < 4 & ~~x~~ `y` \*'],
    'formats' => [
        '<p>🎉今晚 <strong>23:00 *起*</strong><em>维护</em>，<strong>约 <em>10_分钟</em></strong>。<br>见 <a href="https://example.com/a_b?x=1&amp;y=2">说明 <b>[1]</b></a></p>',
        "🎉今晚 23:00 *起*维护，约 10_分钟。\n见 说明 [1]",
        [
            ['bold', '23:00 *起*'], ['italic', '维护'], ['bold', '约 '], ['bold', '10_分钟'], ['italic', '10_分钟'],
            ['text_link https://example.com/a_b?x=1&y=2', '说明 '], ['bold', '[1]'], ['text_link https://example.com/a_b?x=1&y=2', '[1]'],
        ],
    ],
    'paragraphs' => ["<h2>节点</h2>\n<p>第一段</p>\n<p>&nbsp;</p>\n<div>第二段</div><div>第三段</div>\n<hr>\n<pre><code>a  b\n  *c*\n</code></pre>\n<p>完</p>", "节点\n\n第一段\n\n第二段\n第三段\n——————————\n\na  b\n  *c*\n\n完", [['bold', '节点'], ['code', "a  b\n  *c*"]]],
    'lists' => [
        "<p>线路</p>\n<ul>\n<li>香港\n<ol start=\"3\">\n<li>IPv6</li>\n<li>IPv4</li>\n</ol>\n</li>\n<li></li>\n<li>\n<p>日本</p>\n</li>\n</ul>\n<p>完</p>",
        "线路\n\n• 香港\n    3. IPv6\n    4. IPv4\n• \n• 日本\n\n完",
    ],
    'a table' => [
        "<table>\n<tbody>\n<tr>\n<th>套餐</th>\n<th>价格</th>\n</tr>\n<tr>\n<td></td>\n<td><p>10 元</p></td>\n<td>a</td>\n</tr>\n</tbody>\n</table>",
        "套餐 | 价格\n | 10 元 | a",
        [['bold', '套餐'], ['bold', '价格']],
    ],
    'links of the editor' => [
        '<p><a href="../../user/product">商店</a> <a href="javascript:alert(1)">x</a> <a href="mailto:a@example.com">邮箱</a> <a href="https://[">y</a></p><p><img src="/local/a.png" alt=""><img src="data:image/png;base64,AAAA" alt="图"></p>',
        "商店 x 邮箱（a@example.com） y（https://[ ）\n\n图片图（见站内公告）",
        [['text_link https://test.example.com/user/product', '商店'], ['text_link https://test.example.com/local/a.png', '图片'], ['text_link https://test.example.com/user/announcement', '图（见站内公告）']],
    ],
    'links that are not of the web' => [
        '<p>进<a href="tg://resolve?domain=a_b">群</a>，<a href="itms-services://?action=download-manifest&amp;url=https://a.example/x">安装</a> <a href="tel:+100">+100</a><a href="tg://join?invite=x"> tg://join?invite=x</a> <a href="mailto:?subject=x">信</a> <a href="data:text/html,x">y</a></p>',
        '进群（tg://resolve?domain=a_b ），安装（itms-services://?action=download-manifest&url=https://a.example/x ） +100（tel:+100 ） tg://join?invite=x 信 y',
    ],
    'links that Telegram refuses' => [
        '<p><a href="http://localhost:9090/ui">面板</a>，<a href="https://https://t.me/xx">群</a>，<a href="http://nas/">http://nas/</a> <a href="http://[::1]/">六</a> <a href="http://127.0.0.1/">四</a> <img src="http://nas/a.png"></p>',
        '面板（http://localhost:9090/ui ），群（https://https://t.me/xx ），http://nas/ 六 四 图片（http://nas/a.png ）',
        [['text_link http://[::1]/', '六'], ['text_link http://127.0.0.1/', '四']],
    ],
    'pictures and links that are only on the computer of the admin' => [
        '<p><img src="file:///C:/Users/Tom/a.png"> <img src="cid:a@b" alt="图"> <img src="C:\Users\Tom\a.png"> <a href="file:///C:/Users/Tom/a.doc">说明</a></p>',
        '图片（见站内公告） 图（见站内公告） 图片（见站内公告） 说明',
        [
            ['text_link https://test.example.com/user/announcement', '图片（见站内公告）'],
            ['text_link https://test.example.com/user/announcement', '图（见站内公告）'],
            ['text_link https://test.example.com/user/announcement', '图片（见站内公告）'],
        ],
    ],
    'pictures that link to such a place' => [
        '<p><a href="C:\Users\Tom\a.png"><img src="https://example.com/a.png"></a> <a href="d:/a.png"><img src="file:///D:/a.png" alt="图"></a> <a href="cid:a@b">说明</a></p>',
        '图片 图（见站内公告） 说明',
        [['text_link https://example.com/a.png', '图片'], ['text_link https://test.example.com/user/announcement', '图（见站内公告）']],
    ],
    'a picture in the text' => [
        '<p><img src="data:image/png;base64,AAAA"> <a href="https://example.com/buy"><img src="data:image/png;base64,AAAA"></a></p>',
        '图片（见站内公告） 图片（见站内公告）',
        [['text_link https://test.example.com/user/announcement', '图片（见站内公告）'], ['text_link https://example.com/buy', '图片（见站内公告）']],
    ],
    'marks of the editor' => [
        '<p><span style="text-decoration: underline;">a</span><s>b</s><span style="color: red;">c</span><script>d</script></p>',
        'abc',
        [['underline', 'a'], ['strikethrough', 'b']],
    ],
    'formats that cross' => ['<b>a<i>b</b>c</i><a href="https://example.com"><code>d</code></a><code>e<b>f</b></code>', 'abcdef', [
        ['bold', 'a'], ['bold', 'b'], ['italic', 'b'], ['italic', 'c'], ['text_link https://example.com', 'd'], ['code', 'e'], ['code', 'f'],
    ]],
    'no tags' => ['5 < 6 & *7*', '5 < 6 & *7*'],
]);

it('shows the start of a long announcement and where the rest is', function () {
    $this->post('/admin/announcement', ['status' => 1, 'sort' => 0, 'email_notify' => 'false', 'email_notify_class' => 0, 'content' => '<p>' . str_repeat('公告🎉', 3000) . '</p>']);
    [[$text, $formats]] = TelegramApiSpy::shown();
    $address = 'https://test.example.com/user/announcement';

    expect($text)->toMatch('/^新公告：\n\n(公告🎉){900,}.{0,2}……\n\n查看全文：\n' . preg_quote($address, '/') . '$/u')
        ->and($formats)->toBe([['text_link ' . $address, $address]]);
});

it('keeps an announcement that is not published to itself', function () {
    foreach ([0, 1, 2] as $status) {
        $this->post('/admin/announcement', ['status' => $status, 'sort' => 0, 'email_notify' => 'false', 'email_notify_class' => 0, 'content' => 'added ' . $status]);
        $this->put('/admin/announcement/' . Ann::query()->max('id'), ['status' => $status, 'sort' => 0, 'content' => 'changed ' . $status]);
    }

    expect(array_column(TelegramApiSpy::shown(), 0))->toBe(["新公告：\n\nadded 1", "公告更新：\n\nchanged 1", "新公告：\n\nadded 2", "公告更新：\n\nchanged 2"]);
});

it('gets every text through', function (int $seed) {
    mt_srand($seed);
    $signs = [...str_split('\\*_[]()~`>#+-=|{}.!<&"\'@/:'), '&lt;', '&amp;', '<b>', '</b>', '<i>', '</i>', '<code>', '</code>', '<a href="https://example.com/_*)">', '</a>', '<p>', '<li>', '<td>', '好', '🎉', ' ', "\n", 'x'];

    for ($i = 0; $i < 40; $i++) {
        ($this->publish)('<p>x' . implode('', array_map(static fn (): string => $signs[array_rand($signs)], range(1, 60))));
    }

    $text = implode('', array_map(static fn (): string => chr(mt_rand(33, 126)), range(1, 300)));
    expect(($this->publish)('<p>' . htmlspecialchars($text) . '</p>'))->toBe([$text, []]);
})->with([1, 2, 3]);

it('shows other notices as they are', function (string $text) {
    App\Services\Notification::notifyUserGroup($text);

    expect(TelegramApiSpy::shown())->toBe([[$text, []]]);
})->with(['HK_01 *IPv6* [x](y) 被墙了', "今日签到人数：3\n今日使用总流量：1.5GB", '<b>a</b> & \_b\ `c', "cURL error 7: https://a_b.example/_c_"]);
