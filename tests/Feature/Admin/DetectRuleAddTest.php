<?php

declare(strict_types=1);

use App\Models\DetectRule;
use App\Models\User;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

function detectRuleAdd(?string $regex): array
{
    return json_decode((string) test()->post('/admin/detect/add', [
        'name' => 'rule',
        'text' => 'text',
        'regex' => $regex,
        'type' => '1',
    ])->getBody(), true);
}

it('refuses a rule that nodes cannot use or that cuts everyone', function (?string $regex, string $reason) {
    $before = (new DetectRule())->count();
    $answer = detectRuleAdd($regex);

    expect($answer['ret'])->toBe(0)
        ->and($answer['msg'])->toContain($reason)
        ->and((new DetectRule())->count())->toBe($before);
})->with([
    'none' => [null, '不能为空'],
    'empty' => ['', '不能为空'],
    'only spaces' => ['  ', '不能为空'],
    'a trailing |' => ['xunlei|', '能匹配空串'],
    'everything optional' => ['(xunlei)?.*', '能匹配空串'],
    'only an anchor' => ['^', '能匹配空串'],
    'no closing parenthesis' => ['(xunlei', '编译不过'],
    'ends in a backslash' => ['xunlei\\', '从第 7 个字符起的「\\」'],
    'any text' => ['.+', '命中普通的 HTTP 请求'],
    'a header every request has' => ['(?i)\nhost:', '命中普通的 HTTP 请求'],
    'the start of every TLS connection' => ['^\x16\x03\x01', '命中普通的 TLS 握手'],
    'bytes outside ASCII' => ['[^\x00-\x7F]', '命中普通的 TLS 握手'],
    // PCRE takes the rest, Go's regexp does not or reads it otherwise
    'lookahead' => ['迅雷(?!a)', '从第 3 个字符起的「(?!a)」'],
    'backreference' => ['(a)\1', '从第 4 个字符起的「\1」'],
    'possessive quantifier' => ['a++', '从第 3 个字符起的「+」'],
    'range that ends in a class' => ['[a-\d]', '从第 1 个字符起的「[a-\d]」'],
    'too many repeats' => ['(?:a{500}){3}', '重复次数太多'],
    'vertical tab, any line break to PCRE' => ['a\v', '从第 2 个字符起的「\v」'],
]);

it('stores a rule that nodes can use as it was sent', function (string $regex) {
    expect(detectRuleAdd($regex)['ret'])->toBe(1)
        ->and((new DetectRule())->orderBy('id', 'desc')->first()->regex)->toBe($regex);
})->with([
    'an empty alternative inside' => '(.*\.||)(guanjia\.qq\.com|qqpcmgr)',
    'an anchor as an alternative' => '(.+\.|^)(360|so)\.(cn|com)',
    'bytes, classes and flags' => '\x00\x00\x11api\.map\.baidu\.com|(?i:\nhost:)[ \t]*(?:ps\.map\.baidu\.com)(?:[\r\n \t:]|$)',
    'the most repeats' => '(?P<x>[^a-z\]\x{4e2d}-]{10,}?a{2,50}){20}',
    'one host, not every host' => '(?i)\nhost: *([a-z0-9-]+\.)*xunlei\.com',
    'the end is the end, not before the last line break' => '\r$',
    'braces that are no quantifier' => '{"id":"迅雷"}',
]);

it('says in the list which rules most nodes do not get', function () {
    foreach (['(?!a)x', 'xunlei'] as $regex) {
        $rule = new DetectRule();
        $rule->name = $rule->text = 'rule';
        $rule->regex = $regex;
        $rule->type = 1;
        $rule->save();
    }

    [$good, $bad] = json_decode((string) test()->post('/admin/detect/ajax')->getBody(), true)['rules'];

    expect($good['type'])->toBe('数据包明文匹配')
        ->and($bad['type'])->toContain('只有走 SSPanel 接口的节点会收到');
});
