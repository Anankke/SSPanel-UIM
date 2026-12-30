<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\DB;
use App\Services\View;

beforeEach(function () {
    DB::connection()->beginTransaction();

    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->previousBeginTime = View::$beginTime ?? 0.0;
    View::$beginTime = microtime(true);
    $user = new User();
    $user->isLogin = true;
    $user->is_admin = 1;
    $user->theme = 'tabler';
    $user->email = 'route@example.com';
    $GLOBALS['user'] = $user;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    View::$beginTime = $this->previousBeginTime;
    DB::connection()->rollBack();
});

it('points every route at an existing controller method', function () {
    $missing = [];

    foreach ($this->app->getRouteCollector()->getRoutes() as $route) {
        [$class, $method] = explode(':', $route->getCallable());

        if (! method_exists($class, $method)) {
            $missing[] = $route->getPattern();
        }
    }

    expect($missing)->toBe([]);
});

it('goes back to the list when the record does not exist', function (string $path, string $list) {
    $response = $this->get($path);

    expect($response->getStatusCode())->toBeIn([301, 302])
        ->and($response->getHeaderLine('Location'))->toBe($list);
})->with([
    ['/admin/node/999999999/edit', '/admin/node'],
    ['/admin/announcement/999999999/edit', '/admin/announcement'],
    ['/admin/docs/999999999/edit', '/admin/docs'],
    ['/admin/user/999999999/edit', '/admin/user'],
    ['/admin/product/999999999/edit', '/admin/product'],
    ['/admin/order/999999999/view', '/admin/order'],
    ['/admin/invoice/999999999/view', '/admin/invoice'],
    ['/admin/ticket/999999999/view', '/admin/ticket'],
    ['/admin/syslog/999999999/view', '/admin/syslog'],
    ['/user/order/create?product_id=999999999', '/user/product'],
    ['/user/order/999999999/view', '/user/order'],
    ['/user/invoice/999999999/view', '/user/invoice'],
]);

it('answers 404 for a payment gateway that does not exist', function (string $method, string $path) {
    expect($this->json($method, $path)->getStatusCode())->toBe(404);
})->with([
    ['GET', '/payment/notify/nothing'],
    ['POST', '/payment/notify/nothing'],
    ['GET', '/user/payment/purchase/nothing'],
    ['GET', '/user/payment/return/nothing'],
]);
