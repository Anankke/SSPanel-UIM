<?php

declare(strict_types=1);

use App\Services\Node\Region;

it('finds the region in the name of a node', function (string $name, string $code) {
    expect(Region::of($name))->toBe($code);
})->with([
    'Chinese' => ['香港 01', 'HK'],
    'traditional Chinese' => ['臺灣 01', 'TW'],
    'a city' => ['高速 东京 01', 'JP'],
    'a code of three letters' => ['JPN-012', 'JP'],
    'a code before a number' => ['HK77', 'HK'],
    'a code beside Chinese' => ['高速SG节点', 'SG'],
    'English' => ['Premium Hong Kong 1', 'HK'],
    'English in small letters' => ['premium los angeles', 'US'],
    'the first of several' => ['USA-1 | 香港 | Japan', 'US'],
    'the first of several, a code last' => ['新加坡 via HK', 'SG'],
    'a code inside a word' => ['BONUS PLUSH', 'ZZ'],
    'a code in small letters' => ['us and hk', 'ZZ'],
    'an amount of traffic' => ['剩余 100GB', 'ZZ'],
    'an amount of traffic after a space' => ['剩余 100 GB', 'ZZ'],
    'a code that is an amount elsewhere' => ['GB-01', 'GB'],
    'a code with a number that is an amount elsewhere' => ['V1 GB-01', 'GB'],
    'an amount before a number' => ['100GB-30天', 'ZZ'],
    'an amount after a space, before a number' => ['100 GB-30天', 'ZZ'],
    'a code with a number that is a word elsewhere' => ['AT-01', 'AT'],
    'the same without a hyphen' => ['BE01', 'BE'],
    'a number that is no code' => ['NO1 日本', 'JP'],
    'a code of a city' => ['TYO1', 'JP'],
    'a level' => ['[LV1] 香港', 'HK'],
    'a level of two digits' => ['LV10 香港', 'HK'],
    'a code that is a level elsewhere' => ['LV-01', 'LV'],
    'a number of an account' => ['ID: 123', 'ZZ'],
    'a time that is left' => ['EXPIRES IN 3 DAYS', 'ZZ'],
    'a code that is a word elsewhere' => ['IN 03', 'IN'],
    'China with a number' => ['CN201', 'CN'],
    'a network' => ['CN2 GIA 韩国', 'KR'],
    'a country that starts like another' => ['印度尼西亚 1', 'ID'],
    'that other' => ['印度 1', 'IN'],
    'a country that ends like another' => ['白俄罗斯 1', 'ZZ'],
    'a country with a city at its start' => ['罗马尼亚 1', 'RO'],
    'a part of a country' => ['中国香港 1', 'HK'],
    'a flag' => ['🇭🇰 01', 'HK'],
    'a flag before other words' => ['🇯🇵 高速 02', 'JP'],
    'a flag of a country that has no name here' => ['🇫🇯 01', 'FJ'],
    'a flag before another region' => ['🇸🇬 via 香港', 'SG'],
    'a flag behind another region' => ['香港 🇸🇬', 'HK'],
    'the flag of China on Taiwan' => ['🇨🇳 台湾 01', 'TW'],
    'the flag of China' => ['🇨🇳 01', 'CN'],
    'the flag that many put on the United States' => ['🇺🇲 37', 'US'],
    'the flag and the code of China before another region' => ['🇨🇳_CN_中国->🇮🇹', 'IT'],
    'the code of China before another region' => ['CN-HK-01', 'HK'],
    'a node to China' => ['回国 | 香港入口', 'CN'],
    'a code of both a city and another country' => ['FRA-01', 'ZZ'],
    'that code with the flag' => ['🇫🇷 FRA', 'FR'],
    'a level after a dot' => ['LV. 2 | 日本 02', 'JP'],
    'a code that is a word elsewhere too' => ['PT 荷兰 01', 'NL'],
    'the same with a number' => ['PT-01', 'PT'],
    'half a flag' => ['🇭 01', 'ZZ'],
    'none' => ['测试', 'ZZ'],
    'nothing' => ['', 'ZZ'],
    'no text' => ["\xff HK", 'ZZ'],
]);

it('says what a region is called', function () {
    expect(Region::name('HK'))->toBe('香港')
        ->and(Region::name('ZZ'))->toBe('其他地区')
        ->and(Region::name('XX'))->toBe('XX');
});
