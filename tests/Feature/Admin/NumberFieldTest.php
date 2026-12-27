<?php

declare(strict_types=1);

use App\Models\Node;
use App\Models\User;
use App\Services\DB;
use App\Services\DynamicRate;

const NUMBER_FIELD_FORMS = [
    '/admin/node' => [
        'name' => 'number field', 'node_group' => '0', 'server' => '192.0.2.1', 'traffic_rate' => '1', 'node_speedlimit' => '0',
        'type' => 'true', 'sort' => '14', 'node_class' => '0', 'node_bandwidth_limit' => '', 'bandwidthlimit_resetday' => '0',
        'display_order' => '', 'max_rate' => '', 'max_rate_time' => '', 'min_rate' => '', 'min_rate_time' => '', 'custom_config' => '{}',
    ],
    '/admin/coupon' => [
        'code' => 'number-field', 'type' => 'fixed', 'value' => '10', 'product_id' => '', 'use_time' => '', 'total_use_time' => '',
        'new_user' => '0', 'generate_method' => 'char', 'expire_time' => '',
    ],
    '/admin/announcement' => ['status' => '1', 'sort' => '', 'email_notify' => 'false', 'email_notify_class' => '', 'content' => 'news'],
    '/admin/docs' => ['status' => '1', 'sort' => '', 'title' => 'doc', 'content' => 'doc'],
    '/admin/user/create' => ['email' => 'number-field@example.com', 'password' => '', 'ref_by' => '', 'balance' => ''],
];

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->previousServer = $_SERVER;
    $_SERVER = ['REMOTE_ADDR' => '127.0.0.1'] + $_SERVER;
    $GLOBALS['user'] = new User();
    $GLOBALS['user']->isLogin = true;
    $GLOBALS['user']->is_admin = 1;
    $this->send = fn (string $path, array $fields): array => json_decode(
        (string) $this->post($path, $fields + NUMBER_FIELD_FORMS[$path])->getBody(),
        true
    );
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    $_SERVER = $this->previousServer;
    DB::connection()->rollBack();
});

it('takes the numbers that may be left out', function (string $path) {
    expect(($this->send)($path, [])['ret'])->toBe(1);
})->with(array_keys(NUMBER_FIELD_FORMS));

it('tells which number of a form is wrong', function (string $path, array $fields, string $message) {
    expect(($this->send)($path, $fields))->toBe(['ret' => 0, 'msg' => $message]);
})->with([
    ['/admin/node', ['node_class' => ''], '等级要填整数'],
    ['/admin/node', ['traffic_rate' => '1000'], '流量倍率要在 0 到 999.99 之间'],
    ['/admin/node', ['node_bandwidth_limit' => '100GB'], '可用流量要填数字'],
    ['/admin/node', ['bandwidthlimit_resetday' => '1st'], '流量重置日要填整数'],
    ['/admin/node', ['is_dynamic_rate' => 'true', 'max_rate' => '2', 'max_rate_time' => '22:00'], '最大倍率时间要填整数'],
    ['/admin/coupon', ['value' => ''], '优惠码额度要填数字'],
    ['/admin/coupon', ['value' => '10%'], '优惠码额度要填数字'],
    ['/admin/coupon', ['use_time' => 'once'], '每个用户可使用次数要填整数'],
    ['/admin/coupon', ['expire_time' => '1000000000'], '过期时间要晚于现在'],
    ['/admin/coupon', ['expire_time' => 'tomorrow'], '过期时间要晚于现在'],
    ['/admin/announcement', ['sort' => '500'], '排序要在 0 到 255 之间'],
    ['/admin/announcement', ['email_notify_class' => 'vip'], '邮件通知的用户等级要填整数'],
    ['/admin/docs', ['sort' => 'first'], '排序要填整数'],
    ['/admin/user/create', ['ref_by' => 'someone'], '邀请人要填整数'],
    ['/admin/user/create', ['balance' => '10 yuan'], '账户余额要填数字'],
]);

it('takes the time of the highest rate from that of the lowest on', function (string $max_rate_time, string $min_rate_time, string $message) {
    $rates = ['max_rate' => '2', 'max_rate_time' => $max_rate_time, 'min_rate' => '1', 'min_rate_time' => $min_rate_time];
    $id = ($this->send)('/admin/node', $rates)['node_id'];
    $rates['is_dynamic_rate'] = 'true';
    $changed = $this->put('/admin/node/' . $id, $rates + NUMBER_FIELD_FORMS['/admin/node']);

    expect(($this->send)('/admin/node', ['name' => 'dynamic'] + $rates)['msg'])->toBe($message ?: '添加成功')
        ->and(json_decode((string) $changed->getBody(), true)['msg'])->toBe($message ?: '修改成功');
})->with([
    ['22', '3', ''],
    ['3', '3', ''],
    ['3', '22', '最大倍率时间不能早于最小倍率时间'],
]);

it('keeps the rates by time of day', function () {
    $form = ['is_dynamic_rate' => 'true', 'dynamic_rate_type' => '2'] + NUMBER_FIELD_FORMS['/admin/node'];
    $id = ($this->send)('/admin/node', ['rate_ranges' => "00:00-07:59 0.5\n19:00-23:59 2"] + $form)['node_id'];
    $save = fn (array $fields): string => json_decode((string) $this->put('/admin/node/' . $id, $fields + $form)->getBody(), true)['msg'];

    // As a page that was open before there were ranges
    expect($save([]))->toBe('修改成功')
        ->and(DynamicRate::ranges(Node::find($id))->text())->toBe("00:00-07:59 0.5\n19:00-23:59 2")
        ->and($save(['rate_ranges' => '']))->toBe('动态倍率选了按时段，至少要写一个时段')
        ->and($save(['rate_ranges' => '22:00-02:00 2']))->toContain('跨零点')
        ->and($save(['rate_ranges' => '22:00-23:00 2']))->toBe('修改成功')
        ->and(json_decode(Node::find($id)->dynamic_rate_config, true)['ranges'])->toBe([['start' => '22:00', 'end' => '23:00', 'rate' => 2]]);
});

it('keeps the node as it was when a number is wrong', function () {
    $id = ($this->send)('/admin/node', ['node_speedlimit' => '300'])['node_id'];
    $answer = $this->put('/admin/node/' . $id, ['node_speedlimit' => 'fast'] + NUMBER_FIELD_FORMS['/admin/node']);

    expect(json_decode((string) $answer->getBody(), true))->toBe(['ret' => 0, 'msg' => '速率限制要填整数'])
        ->and(Node::find($id)->node_speedlimit)->toBe(300);
});
