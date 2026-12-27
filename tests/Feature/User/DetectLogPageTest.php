<?php

declare(strict_types=1);

use App\Models\DetectLog;
use App\Models\DetectRule;
use App\Services\DB;
use App\Services\View;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    View::$beginTime = microtime(true);
    $this->previousUser = $GLOBALS['user'] ?? null;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('still lists the audit hits of a rule that was deleted', function (string $theme) {
    $GLOBALS['user'] = paymentUser('0');
    $GLOBALS['user']->isLogin = true;
    $GLOBALS['user']->theme = $theme;

    $rule = new DetectRule();
    $rule->name = 'kept rule';
    $rule->text = 'why';
    $rule->regex = 'kept-regex';
    $rule->type = 1;
    $rule->save();

    foreach ([$rule->id, $rule->id + 1] as $id) {
        $log = new DetectLog();
        $log->user_id = $GLOBALS['user']->id;
        $log->list_id = $id;
        $log->datetime = time();
        $log->node_id = 1;
        $log->status = 0;
        $log->save();
    }

    expect((string) $this->get('/user/detect/log')->getBody())
        ->toContain('kept rule')->toContain('数据包明文匹配')->toContain('规则不存在');
})->with(['tabler', 'material']);
