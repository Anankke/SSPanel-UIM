<?php

declare(strict_types=1);

use App\Models\Product;
use App\Services\DB;
use App\Services\View;

beforeEach(function () {
    DB::connection()->beginTransaction();
    $this->user = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = paymentUser('0');
    $GLOBALS['user']->isLogin = true;
    $GLOBALS['user']->is_admin = 1;
    $this->form = [
        'type' => 'tabp',
        'name' => 'Plan',
        'price' => '10',
        'stock' => '5',
        'time' => '365',
        'bandwidth' => '0.5',
        'reset_days' => '30',
        'auto_renew' => '1',
        'class' => '1',
        'class_time' => '365',
        'node_group' => '',
        'speed_limit' => '0',
        'ip_limit' => '3',
    ];
});

afterEach(function () {
    $GLOBALS['user'] = $this->user;
    DB::connection()->rollBack();
});

it('stores the content of a product by its type and leaves an empty group out', function (string $type, string $content) {
    $this->post('/admin/product', ['type' => $type, 'name' => 'stored'] + $this->form);

    expect((new Product())->where('name', 'stored')->sole()->content)->toBe($content);
})->with([
    ['tabp', '{"time":365,"class":1,"class_time":365,"bandwidth":0.5,"reset_days":30,"speed_limit":0,"ip_limit":3}'],
    ['time', '{"time":365,"class":1,"class_time":365,"speed_limit":0,"ip_limit":3}'],
    ['bandwidth', '{"bandwidth":0.5}'],
]);

it('stores the other periods of a product and shows them again', function () {
    View::$beginTime = microtime(true);
    $GLOBALS['user']->theme = 'tabler';
    $this->post('/admin/product', ['name' => 'periods', 'periods' => "30 5\r\n90  12.5\n"] + $this->form);
    $product = (new Product())->where('name', 'periods')->sole();
    $page = (string) $this->get('/admin/product/' . $product->id . '/edit')->getBody();

    expect(json_decode($product->content, true)['periods'])
        ->toBe([['days' => 30, 'price' => '5.00'], ['days' => 90, 'price' => '12.50']])
        ->and($page)->toContain(">30 5.00\n90 12.50</textarea>");
});

it('keeps the text of a product as lines and out of its orders', function () {
    View::$beginTime = microtime(true);
    $GLOBALS['user']->theme = 'tabler';
    $this->post('/admin/product', ['name' => 'text', 'description' => " 流媒体 <b>解锁</b>\r\n\r\n 按量不限速 \n"] + $this->form);
    $product = (new Product())->where('name', 'text')->sole();
    $content = $product->content();
    $page = (string) $this->get('/admin/product/' . $product->id . '/edit')->getBody();

    expect($content->highlights())->toBe(['流媒体 <b>解锁</b>', '按量不限速'])
        ->and($content->lasting($product->periods()[0])->toJson('tabp'))->not->toContain('description')
        ->and($page)->toContain("流媒体 &lt;b&gt;解锁&lt;/b&gt;\n按量不限速</textarea>");
});

it('keeps whether a plan can renew when its form is saved as it was opened', function (string $theme, string $can_renew) {
    View::$beginTime = microtime(true);
    $GLOBALS['user']->theme = $theme;
    $this->post('/admin/product', ['name' => 'renewal', 'auto_renew' => $can_renew] + $this->form);
    $product = (new Product())->where('name', 'renewal')->sole();
    $page = (string) $this->get('/admin/product/' . $product->id . '/edit')->getBody();
    $form = Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR);
    $shown = $form->querySelector('#auto_renew option[selected]') ?? $form->querySelector('#auto_renew option');

    $this->put('/admin/product/' . $product->id, ['name' => 'renewal', 'auto_renew' => $shown->getAttribute('value')] + $this->form);

    expect($page)->toContain('auto_renew: ')
        ->and($product->fresh()->content)->toBe($product->content)
        ->and(json_decode($product->content, true)['auto_renew'] ?? 1)->toBe((int) $can_renew);
})->with(['tabler', 'material'])->with(['0', '1']);

it('refuses a product that cannot be sold', function (array $change) {
    $response = $this->post('/admin/product', $change + ['name' => 'refused'] + $this->form);

    expect(json_decode((string) $response->getBody())->ret)->toBe(0)
        ->and((new Product())->where('name', 'refused')->exists())->toBeFalse();
})->with([[['price' => 'x']], [['price' => '-1']], [['stock' => 'x']], [['time' => '30 天']], [['bandwidth' => '0']], [['type' => 'topup']],
    [['periods' => '90 天 55']], [['periods' => "90 55\n90 60"]], [['periods' => '365 55']], [['periods' => '0 55']]]);

it('keeps what was sold while the edit page was open', function () {
    $this->post('/admin/product', ['name' => 'edited'] + $this->form);
    $product = (new Product())->where('name', 'edited')->sole();
    (new Product())->where('id', $product->id)->update(['stock' => 4]);
    unset($this->form['stock']);

    $this->put('/admin/product/' . $product->id, ['name' => 'edited', 'price' => '12'] + $this->form);

    expect($product->fresh()->only(['stock', 'price']))->toBe(['stock' => 4, 'price' => '12.00']);
});
