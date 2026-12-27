<?php

declare(strict_types=1);

use App\Models\Order;
use App\Services\DB;
use App\Services\View;
use App\Utils\Tools;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    View::$beginTime = microtime(true);
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->home = function (string $theme, int $class, string $expires, array $orders = []): string {
        $user = paymentUser('0');
        $user->class = $class;
        $user->class_expire = $expires;
        $user->save();

        foreach ($orders as [$status, $of_class]) {
            $order = new Order();
            $order->user_id = $user->id;
            $order->product_type = 'tabp';
            $order->product_content = json_encode(['time' => 30, 'class' => $of_class, 'class_time' => 30]);
            $order->status = $status;
            $order->save();
        }

        $user = $user->refresh();
        $user->isLogin = true;
        $user->theme = $theme;
        $GLOBALS['user'] = $user;

        return (string) $this->get('/user')->getBody();
    };
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('counts the days of a class only while it ends within ten years', function (string $theme, int $days, string $shown, string $hidden) {
    expect(($this->home)($theme, 2, Tools::toDateTime(time() + $days * 86400)))->toContain($shown)->not->toContain($hidden);
})->with(['tabler', 'material'])->with([
    'a month' => [30, '30 天后到期', '长期有效'],
    'for good' => [4000, '长期有效', '天后到期'],
]);

it('says on the last day that the class ends today', function (string $theme) {
    expect(($this->home)($theme, 2, date('Y-m-d 23:59:59')))->toContain('今天到期')->not->toContain('天后到期')
        ->and(($this->home)($theme, 2, date('Y-m-d 00:00:00', strtotime('tomorrow'))))->toContain('1 天后到期')->not->toContain('今天到期')
        ->and(($this->home)($theme, 2, Tools::toDateTime(time() - 60)))->toContain('套餐已到期')->not->toContain('今天到期');
})->with(['tabler', 'material']);

it('tells a plan that is over from none', function (string $theme, array $orders, bool $over) {
    $home = ($this->home)($theme, 0, Tools::toDateTime(time() - 86400), $orders);

    expect(str_contains($home, '套餐已到期'))->toBe($over)
        ->and(str_contains($home, $theme === 'material' ? '尚未购买套餐' : '购买套餐'))->toBe(! $over);
})->with(['tabler', 'material'])->with([
    'never bought' => [[], false],
    'never paid' => [[['cancelled', 2], ['pending_payment', 2]], false],
    'over' => [[['expired', 2]], true],
    'class over before the order' => [[['activated', 2]], true],
    'running without a class' => [[['expired', 2], ['activated', 0]], false],
]);
