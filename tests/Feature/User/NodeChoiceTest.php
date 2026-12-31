<?php

declare(strict_types=1);

use App\Services\DB;
use App\Services\Subscribe;
use App\Services\View;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    View::$beginTime = microtime(true);
    DB::table('node')->delete();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->user = $GLOBALS['user'] = nodeApiUser();
    $this->user->isLogin = true;
    $this->link = Subscribe::getUniversalSubLink($this->user);
    $this->addNodes = function (int $count, float $rate = 1): void {
        for ($i = 1; $i <= $count; $i++) {
            nodeApiNode(14, [], ['name' => sprintf('%s %02d%s', ['HK', 'JP', 'Place'][$i % 3], $i, $i % 2 === 0 ? ' Native' : ''), 'traffic_rate' => $rate]);
        }
    };
    $this->page = function (string $query = ''): string {
        return (string) $this->get('/user' . $query)->getBody();
    };
    $this->links = static function (string $page): array {
        preg_match_all('/data-clipboard-text="([^"]*)"/', $page, $match);

        return array_values(array_unique(array_map(html_entity_decode(...), $match[1])));
    };
    $this->text = static fn (string $page): string => (string) preg_replace('/\s+/', ' ', strip_tags(
        preg_match('~<div class="node-choice.*?(?=<div class="mb-4">|<nav |</div>\s*</div>)~s', $page, $match) === 1 ? $match[0] : ''
    ));
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('leaves the page as it was where there is nothing to choose', function (string $theme, string $daily) {
    $this->user->theme = $theme;
    siteSetting('subscribe_daily_rate', $daily);
    ($this->addNodes)(20);
    $page = ($this->page)();

    expect($page)->not->toContain('id="node-choice"')->not->toContain('only=')
        ->and(($this->links)($page))->toContain($this->link, $this->link . '/surge');
})->with(['tabler', 'material'])->with(['', '3', '0', 'three', '0.5', '-1', 'HK-3', '1.5x-3']);

it('offers the low rates to whoever has nodes above them', function (string $theme) {
    $this->user->theme = $theme;
    siteSetting('subscribe_daily_rate', '3');
    ($this->addNodes)(2, 3);
    ($this->addNodes)(1, 9);
    $all = ($this->page)();
    $daily = ($this->page)('?only=3x');
    $hint = 'Shadowrocket、Loon、Quantumult X、v2rayN 没有分组，自动挑的时候高倍节点也在里面，建议用「日常」。';

    expect(($this->text)($all))->toContain('全部（3 个）', '日常，3 倍以内（2 个）', $hint)
        ->not->toContain('自己选')->not->toContain('按这个来')
        ->and($all)->toContain('href="/user?only=3x#node-choice"')
        ->and(($this->text)($daily))->toContain('下面的复制和一键导入都按这个来：3 倍以内，共 2 个。节点有增减，更新订阅会跟着变。只有 2 个，都坏了就没得换，建议放宽一点。')
        ->not->toContain($hint)
        ->and(($this->links)($all))->toContain($this->link . '/surge')
        ->and(($this->links)($daily))->toContain($this->link . '/surge?only=3x');
})->with(['tabler', 'material']);

it('lets a user with many nodes pick, and has every link of the page follow', function (string $theme) {
    $this->user->theme = $theme;
    siteSetting('subscribe_tags', 'native=Native,none=Nowhere');
    ($this->addNodes)(21);
    ($this->addNodes)(3, 9);
    $page = ($this->page)('?only%5B%5D=JP&only%5B%5D=HK&only%5B%5D=1x&only%5B%5D=native');
    $query = '?only=HK-JP-1x-native';
    preg_match_all('/name="only\[\]" value="([^"]*)"( checked)?/', $page, $boxes, PREG_SET_ORDER);
    preg_match_all('/<option value="([^"]*)"( selected)?>/', $page, $rates, PREG_SET_ORDER);
    $chosen = static fn (array $inputs): array => array_map(static fn (array $input): bool => isset($input[2]), array_column($inputs, null, 1));
    preg_match_all('~(?:href="|"importUrl":")([a-z-]+:[^"]*(?:only|b25seT)[^"]*)~', html_entity_decode($page), $imports);

    expect($chosen($boxes))->toBe(['HK' => true, 'JP' => true, 'ZZ' => false, 'native' => true])
        ->and($chosen($rates))->toBe(['' => false, '1x' => true])
        ->and(($this->text)($page))->toContain('全部（24 个）', '香港、日本，1 倍以内，Native，共 6 个。', '其他地区 8')->not->toContain('只有 6 个')->not->toContain('日常')
        ->and(($this->links)($page))->toContain($this->link . $query, $this->link . '/surge' . $query)
        ->and(array_filter(($this->links)($page), static fn (string $link): bool => ! str_ends_with($link, $query)))->toBe([])
        ->and($imports[1])->not->toBe([]);

    if ($theme === 'tabler') {
        preg_match('/window\.APP_CONFIG = \{.*?\bonly: ("[^\n]*"),\n/s', $page, $match);

        expect(json_decode($match[1] ?? ''))->toBe($query)
            ->and($page)->toContain("config.universalSubUrl + '/' + client.format + config.only");
    }
})->with(['tabler', 'material']);

it('offers rates that the link gives the same nodes for', function () {
    $this->user->theme = 'tabler';
    ($this->addNodes)(21);

    foreach ([0.3333, 0.12345678] as $peak) {
        nodeApiNode(14, [], ['name' => 'HK ' . $peak, 'is_dynamic_rate' => 1, 'dynamic_rate_type' => 1, 'dynamic_rate_config' => json_encode(
            ['max_rate' => $peak, 'max_rate_time' => 22, 'min_rate' => 0.1, 'min_rate_time' => 3]
        )]);
    }

    preg_match_all('/<option value="([^"]+)">([^（]+)（(\d+) 个）/', ($this->page)(), $match);

    expect(array_combine($match[1], $match[3]))->toBe(['0.123457x' => '1', '0.3333x' => '2'])
        ->and($match[2])->toBe(['0.123457 倍以内', '0.3333 倍以内'])
        ->and(($this->text)(($this->page)('?only=0.123457x')))->toContain('0.123457 倍以内，共 1 个。')
        ->and(($this->text)(($this->page)('?only=0.3333x')))->toContain('0.3333 倍以内，共 2 个。');
});

it('gives no link when no node is what the user picked', function (string $theme, string $query) {
    $this->user->theme = $theme;
    ($this->addNodes)(21);
    $page = ($this->page)($query);

    expect(($this->text)($page))->toContain('没有符合的节点，放宽一点再试。改回全部')->not->toContain('按这个来')
        ->and(($this->links)($page))->toBe([])
        ->and($page)->not->toContain('<script>"');
})->with(['tabler', 'material'])->with(['?only=KR', '?only%5B%5D%5B%5D=HK', '?only=%22%3E%3Cscript%3E%22']);
