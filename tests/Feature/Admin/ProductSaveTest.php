<?php

declare(strict_types=1);

use App\Models\Product;
use App\Models\User;
use App\Services\DB;

const PRODUCT_SAVE_FORM = [
    'type' => 'tabp', 'name' => 'plan', 'price' => '10', 'status' => '1', 'stock' => '5', 'time' => '30', 'bandwidth' => '100',
    'class' => '1', 'class_time' => '30', 'node_group' => '0', 'speed_limit' => '0', 'ip_limit' => '0',
    'class_required' => '', 'node_group_required' => '', 'new_user_required' => 'false',
];

beforeEach(function () {
    DB::connection()->beginTransaction();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = new User();
    $GLOBALS['user']->isLogin = true;
    $GLOBALS['user']->is_admin = 1;
    $this->save = fn (string $method, string $path, array $form): int => json_decode((string) $this->$method($path, $form)->getBody(), true)['ret'];
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('refuses a number field that is not a number', function (string $field) {
    $form = [$field => 'abc'] + PRODUCT_SAVE_FORM;
    $count = Product::count();

    expect(($this->save)('post', '/admin/product', PRODUCT_SAVE_FORM))->toBe(1);

    $product = Product::orderBy('id', 'desc')->first();
    $before = $product->getAttributes();

    expect(($this->save)('post', '/admin/product', $form))->toBe(0)
        ->and(Product::count())->toBe($count + 1)
        ->and(($this->save)('put', '/admin/product/' . $product->id, $form))->toBe(0)
        ->and($product->fresh()->getAttributes())->toBe($before);
})->with(['price', 'stock', 'time', 'bandwidth', 'class', 'class_time', 'node_group', 'speed_limit', 'ip_limit', 'display_order']);

it('saves the place in the shop', function () {
    ($this->save)('post', '/admin/product', ['display_order' => '7'] + PRODUCT_SAVE_FORM);
    $product = Product::orderBy('id', 'desc')->first();

    expect($product->display_order)->toBe(7)
        ->and(($this->save)('put', '/admin/product/' . $product->id, ['display_order' => ''] + PRODUCT_SAVE_FORM))->toBe(1)
        ->and($product->fresh()->display_order)->toBe(0);
});

it('keeps the stock when the form does not send one', function () {
    ($this->save)('post', '/admin/product', PRODUCT_SAVE_FORM);
    $product = Product::orderBy('id', 'desc')->first();
    Product::where('id', $product->id)->update(['stock' => 2]);
    $form = array_diff_key(PRODUCT_SAVE_FORM, ['stock' => null]);

    expect(($this->save)('put', '/admin/product/' . $product->id, ['name' => 'new name'] + $form))->toBe(1)
        ->and($product->fresh()->stock)->toBe(2)
        ->and($product->fresh()->name)->toBe('new name')
        ->and(($this->save)('put', '/admin/product/' . $product->id, ['stock' => '9'] + $form))->toBe(1)
        ->and($product->fresh()->stock)->toBe(9);
});
