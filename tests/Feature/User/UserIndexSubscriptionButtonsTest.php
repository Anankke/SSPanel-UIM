<?php

declare(strict_types=1);

use App\Models\Config;
use App\Services\DB;
use App\Services\Subscribe;
use App\Services\View;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    View::$beginTime = microtime(true);
    DB::table('node')->delete();

    foreach ([0, 11, 14] as $sort) {
        nodeApiNode($sort, [], ['name' => 'HK ' . $sort]);
    }

    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->user = $GLOBALS['user'] = nodeApiUser();
    $this->user->isLogin = true;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('always offers links for one format, and each of them works', function (string $theme, ?bool $display) {
    $this->user->theme = $theme;

    foreach (['enable_ss_sub', 'enable_v2_sub', 'enable_trojan_sub'] as $item) {
        siteSetting($item, true);
    }

    if ($display === null) {
        DB::table('config')->where('item', 'display_clients')->delete();
        Config::reload();
    } else {
        siteSetting('display_clients', $display);
    }

    $page = Dom\HTMLDocument::createFromString((string) $this->get('/user?only=HK')->getBody(), LIBXML_NOERROR);
    $link = Subscribe::getUniversalSubLink($this->user);
    $area = $theme === 'tabler' ? '#all-platforms' : '#sub_center_general';
    $buttons = [];

    foreach ($page->querySelectorAll($area . ' [data-clipboard-text^="' . $link . '/"]') as $button) {
        $buttons[substr($button->getAttribute('data-clipboard-text'), strlen($link) + 1)] = strtolower(trim($button->lastChild->textContent));
    }

    expect($buttons)->toEqual([
        'clash?only=HK' => 'clash', 'singbox?only=HK' => 'sing-box', 'surge?only=HK' => 'surge', 'surfboard?only=HK' => 'surfboard',
        'quantumultx?only=HK' => 'quantumult x', 'loon?only=HK' => 'loon', 'sip008?only=HK' => 'sip008', 'ss?only=HK' => 'shadowsocks',
        'v2ray?only=HK' => 'v2ray', 'trojan?only=HK' => 'trojan',
    ])
        ->and(array_map(
            static fn (string $selector): bool => $page->querySelector($selector) !== null,
            $theme === 'tabler' ? ['#recommended-clients', '#platform-accordion'] : ['[href="#sub_center_Windows"]', '#sub_center_Windows']
        ))->toBe([$display ?? true, $display ?? true]);

    if ($theme === 'tabler') {
        expect($page->querySelector($area)->classList->contains('collapse'))->toBe($display ?? true);
    }

    foreach (array_keys($buttons) as $format) {
        $response = $this->get('/sub/' . basename($link) . '/' . $format);

        expect($response->getStatusCode())->toBe(200, $format)
            ->and($response->hasHeader('Subscription-Userinfo'))->toBeTrue($format);
    }
})->with(['tabler', 'material'])->with(['shown' => [true], 'hidden' => [false], 'not imported yet' => [null]]);
