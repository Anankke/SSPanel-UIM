<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\User;
use App\Services\DB;
use App\Services\View;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    View::$beginTime = microtime(true);
    $this->previousUser = $GLOBALS['user'] ?? null;
    $user = new User();
    $user->isLogin = true;
    $user->is_admin = 1;
    $user->theme = 'tabler';
    $user->email = 'admin@example.com';
    $GLOBALS['user'] = $user;
    $this->form = function (): array {
        $form = [];

        foreach (['site', 'account', 'node', 'limit', 'template', 'download'] as $class) {
            foreach (Config::getClass($class) as $item => $value) {
                $form[$item] = is_array($value) ? implode("\n", $value) : (string) (is_bool($value) ? (int) $value : $value);
            }
        }

        return $form;
    };
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('has a field with the current value for every setting', function () {
    siteSetting('appName', 'A "quoted" <name>');
    siteSetting('mail_filter_list', ['a.example', 'b.example']);
    siteSetting('site_logo', '/images/uim-logo_200x200.png');
    $html = (string) $this->get('/admin/setting/site')->getBody();
    $page = Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $shown = [];

    foreach ($page->querySelectorAll('#setting [name]') as $field) {
        $shown[$field->getAttribute('name')] = match ($field->localName) {
            'select' => $field->querySelector('option[selected]')?->getAttribute('value'),
            'textarea' => $field->textContent,
            default => $field->getAttribute('value'),
        };
    }

    expect($shown)->toEqualCanonicalizing(($this->form)())->toHaveKeys(['appName', 'mail_filter_list']);
});

it('saves the settings', function () {
    $response = $this->post('/admin/setting/site', [
        ...($this->form)(),
        'appName' => ' My Panel ',
        'enable_kill' => '1',
        'class_expire_reset_traffic' => '-1',
        'mail_filter_list' => "a.example\r\n\r\n b.example \r\n",
        'notify_limit_mode' => 'per',
    ]);

    expect(json_decode((string) $response->getBody(), true))->toBe(['ret' => 1, 'msg' => '保存成功'])
        ->and(Config::obtain('appName'))->toBe('My Panel')
        ->and(Config::obtain('enable_kill'))->toBeTrue()
        ->and(Config::obtain('class_expire_reset_traffic'))->toBe(-1)
        ->and(Config::obtain('mail_filter_list'))->toBe(['a.example', 'b.example'])
        ->and(Config::obtain('notify_limit_mode'))->toBe('per')
        ->and(Config::obtain('rate_limit_webapi_ip'))->toBe(120);
});

it('saves nothing when one value will not do', function (string $item, string $value) {
    $response = $this->post('/admin/setting/site', [...($this->form)(), 'appName' => 'New', $item => $value]);

    expect(json_decode((string) $response->getBody(), true)['ret'])->toBe(0)
        ->and(Config::obtain('appName'))->not->toBe('New');
})->with([
    'not a number' => ['jump_delay', '1s'],
    'empty number' => ['rate_limit_sub', ''],
    'unknown theme' => ['theme', '../secret'],
    'unknown choice' => ['dns_select', 'nope'],
    'logo without a place' => ['site_logo', 'logo.png'],
    'logo of another scheme' => ['site_logo', 'javascript:alert(1)'],
    'icon in two words' => ['site_icon', '/local/my icon.png'],
    'icon without a scheme' => ['site_icon', '//cdn.example.com/icon.png'],
]);

it('shows the logo and the icon of the site', function (string $theme, string $logo, string $icon) {
    $saved = $this->post('/admin/setting/site', [...($this->form)(), 'theme' => $theme, 'site_logo' => $logo, 'site_icon' => $icon]);
    $GLOBALS['user']->theme = $theme;
    $admin = Dom\HTMLDocument::createFromString((string) $this->get('/admin/setting/site')->getBody(), LIBXML_NOERROR);
    $GLOBALS['user'] = null;
    $page = Dom\HTMLDocument::createFromString((string) $this->get('/auth/login')->getBody(), LIBXML_NOERROR);
    $redirect = $this->get('/favicon.ico');
    $logo = $logo === '' ? '/images/uim-logo-round_' : $logo;
    $icon = $icon === '' ? '/images/favicon.ico?v=' : $icon;

    expect(json_decode((string) $saved->getBody(), true)['ret'])->toBe(1)
        ->and($page->querySelector('img')->getAttribute('src'))->toStartWith($logo)
        ->and($page->querySelector('link[rel="icon"]')->getAttribute('href'))->toStartWith($icon)
        ->and($admin->querySelector('link[rel="icon"]')->getAttribute('href'))->toStartWith($icon)
        ->and($redirect->getStatusCode())->toBe(302)
        ->and($redirect->getHeaderLine('Location'))->toStartWith($icon)
        ->and($redirect->getHeaderLine('Cache-Control'))->toBe('public, max-age=86400');
})->with(['tabler', 'material'])->with([
    'none' => ['', ''],
    'files of the site' => ['/local/logo.jpg', '/local/icon.png'],
    'other hosts' => ['https://cdn.example.com/logo?a=1&b="2"', 'http://cdn.example.com/icon.png'],
]);

it('does not send browsers from /favicon.ico to itself', function (string $icon) {
    $_ENV['baseUrl'] = 'https://panel.example:8443';
    siteSetting('site_icon', $icon);

    expect($this->get('https://alias.example/favicon.ico')->getHeaderLine('Location'))->toStartWith('/images/favicon.ico?v=');
})->with([
    '/favicon.ico',
    '/favicon.ico?v=2',
    'https://panel.example:8443/favicon.ico',
    'http://Panel.Example/favicon.ico?v=2#a',
    'https://alias.example/favicon.ico',
]);

it('sends browsers from /favicon.ico to an icon elsewhere', function (string $icon) {
    siteSetting('site_icon', $icon);

    expect($this->get('/favicon.ico')->getHeaderLine('Location'))->toBe($icon);
})->with([
    'https://cdn.example.com/favicon.ico',
    'https://test.example.com/local/favicon.ico',
    '/local/elsewhere/favicon.ico',
]);
