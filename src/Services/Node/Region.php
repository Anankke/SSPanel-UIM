<?php

declare(strict_types=1);

namespace App\Services\Node;

use function array_keys;
use function array_map;
use function chr;
use function implode;
use function in_array;
use function mb_ord;
use function mb_str_split;
use function ord;
use function preg_match;
use function strlen;
use function strpos;
use function substr;

final class Region
{
    public const UNKNOWN = 'ZZ';

    private const FLAG_A = 0x1F1E6;

    // What it is called, what a name says in Chinese for it, the codes for it, and what a name says in English.
    private const REGIONS = [
        'HK' => ['香港', '香港', 'HKG?', 'Hong ?Kong'],
        'MO' => ['澳门', '澳门|澳門', 'MO|MAC', 'Maca[ou]'],
        'TW' => ['台湾', '台湾|台灣|臺灣|台北|臺北|高雄|彰化', 'TWN?|TPE', 'Taiwan|Taipei'],
        'JP' => ['日本', '日本|东京|東京|大阪|埼玉|名古屋|福冈', 'JPN?|TYO|NRT|HND|OSA|KIX', 'Japan|Tokyo|Osaka'],
        'SG' => ['新加坡', '新加坡|狮城|獅城', 'SGP?|SIN', 'Singapore'],
        'KR' => ['韩国', '韩国|韓國|首尔|首爾|春川|釜山', 'KR|KOR|ICN', 'Korea|Seoul'],
        'US' => [
            '美国',
            '美国|美國|洛杉矶|洛杉磯|圣何塞|圣荷西|硅谷|西雅图|旧金山|纽约|紐約|芝加哥|达拉斯|凤凰城|波特兰|迈阿密|亚特兰大|拉斯维加斯|弗吉尼亚|俄勒冈',
            'USA?|LAX|SJC|SEA|SFO|NYC|JFK|DFW|ORD|IAD',
            'United States|America|Los Angeles|San Jose|Silicon Valley|Seattle|San Francisco|New York|Chicago|Dallas|Phoenix|Portland|Miami|Atlanta|Las Vegas',
        ],
        'DE' => ['德国', '德国|德國|法兰克福|法蘭克福|柏林|慕尼黑', 'DEU?|GER', 'Germany|Frankfurt|Berlin|Munich'],
        'GB' => ['英国', '英国|英國|伦敦|倫敦|曼彻斯特', 'UK|(?<![0-9])(?<![0-9] )GB|GBR|LHR|LON', 'United Kingdom|Britain|England|London|Manchester'],
        'NL' => ['荷兰', '荷兰|荷蘭|阿姆斯特丹', 'NLD?|AMS', 'Netherlands|Amsterdam'],
        'FI' => ['芬兰', '芬兰|芬蘭|赫尔辛基', 'FIN?', 'Finland|Helsinki'],
        'FR' => ['法国', '法国|法國|巴黎|马赛', 'FR|CDG', 'France|Paris|Marseille'],
        'CA' => ['加拿大', '加拿大|多伦多|温哥华|蒙特利尔', 'CA|CAN|YYZ|YVR', 'Canada|Toronto|Vancouver|Montreal'],
        'AU' => ['澳大利亚', '澳大利亚|澳洲|悉尼|墨尔本', 'AUS?|SYD', 'Australia|Sydney|Melbourne'],
        'NZ' => ['新西兰', '新西兰|紐西蘭|奥克兰', 'NZL?', 'New Zealand|Auckland'],
        'RU' => ['俄罗斯', '(?<!白)俄罗斯|(?<!白)俄羅斯|莫斯科|圣彼得堡|伯力|海参崴', 'RUS?', 'Russia|Moscow|Saint Petersburg|Khabarovsk|Vladivostok'],
        'MY' => ['马来西亚', '马来西亚|馬來西亞|吉隆坡|柔佛', 'MYS?|KUL', 'Malaysia|Kuala Lumpur|Johor'],
        'TH' => ['泰国', '泰国|泰國|曼谷', 'THA?|BKK', 'Thailand|Bangkok'],
        'VN' => ['越南', '越南|胡志明|河内', 'VNM?|SGN', 'Vietnam|Ho Chi Minh|Hanoi'],
        'PH' => ['菲律宾', '菲律宾|菲律賓|马尼拉', 'PHL?|MNL', 'Philippines|Manila'],
        'ID' => ['印度尼西亚', '印度尼西亚|印度尼西亞|印尼|雅加达', 'ID(?! ?[:：])|IDN|CGK', 'Indonesia|Jakarta'],
        'IN' => ['印度', '印度(?!尼)|孟买|新德里', 'IN(?! ?[0-9]+ ?(?i:hour|day|week|month|year|天))|IND', 'India|Mumbai|New Delhi'],
        'KH' => ['柬埔寨', '柬埔寨|金边', 'KHM?', 'Cambodia|Phnom Penh'],
        'MM' => ['缅甸', '缅甸|仰光', 'MMR', 'Myanmar|Yangon'],
        'PK' => ['巴基斯坦', '巴基斯坦|卡拉奇', 'PAK', 'Pakistan|Karachi'],
        'BD' => ['孟加拉国', '孟加拉|达卡', 'BGD', 'Bangladesh|Dhaka'],
        'NP' => ['尼泊尔', '尼泊尔|加德满都', 'NPL', 'Nepal|Kathmandu'],
        'MN' => ['蒙古', '(?<!内)蒙古|乌兰巴托', 'MNG', 'Mongolia|Ulaanbaatar'],
        'KZ' => ['哈萨克斯坦', '哈萨克斯坦|阿拉木图', 'KZ|KAZ', 'Kazakhstan|Almaty'],
        'TR' => ['土耳其', '土耳其|伊斯坦布尔', 'TR|TUR|IST', 'Turkey|Türkiye|Istanbul'],
        'AE' => ['阿联酋', '阿联酋|阿拉伯联合酋长国|迪拜|阿布扎比', 'AE|UAE|DXB', 'United Arab Emirates|Dubai|Abu Dhabi'],
        'SA' => ['沙特阿拉伯', '沙特|利雅得', 'SAU', 'Saudi Arabia|Riyadh'],
        'IL' => ['以色列', '以色列|特拉维夫', 'IL|ISR', 'Israel|Tel Aviv'],
        'IT' => ['意大利', '意大利|義大利|米兰|罗马(?!尼)', 'IT|ITA', 'Italy|Milan|Rome'],
        'ES' => ['西班牙', '西班牙|马德里|巴塞罗那', 'ES|ESP', 'Spain|Madrid|Barcelona'],
        'PT' => ['葡萄牙', '葡萄牙|里斯本', 'PRT', 'Portugal|Lisbon'],
        'CH' => ['瑞士', '瑞士|苏黎世|日内瓦', 'CHE?', 'Switzerland|Zurich|Geneva'],
        'AT' => ['奥地利', '奥地利|维也纳|維也納', 'AUT', 'Austria|Vienna'],
        'BE' => ['比利时', '比利时|布鲁塞尔', 'BEL', 'Belgium|Brussels'],
        'IE' => ['爱尔兰', '(?<!北)爱尔兰|都柏林', 'IE|IRL', '(?<!Northern )Ireland|Dublin'],
        'SE' => ['瑞典', '瑞典|斯德哥尔摩', 'SE|SWE', 'Sweden|Stockholm'],
        'NO' => ['挪威', '挪威|奥斯陆', 'NOR', 'Norway|Oslo'],
        'DK' => ['丹麦', '丹麦|哥本哈根', 'DK|DNK', 'Denmark|Copenhagen'],
        'IS' => ['冰岛', '冰岛|雷克雅未克', 'ISL', 'Iceland|Reykjavik'],
        'PL' => ['波兰', '波兰|波蘭|华沙', 'PL|POL', 'Poland|Warsaw'],
        'CZ' => ['捷克', '捷克|布拉格', 'CZE?', 'Czech|Czechia|Prague'],
        'HU' => ['匈牙利', '匈牙利|布达佩斯', 'HUN?', 'Hungary|Budapest'],
        'RO' => ['罗马尼亚', '罗马尼亚|布加勒斯特', 'RO|ROU', 'Romania|Bucharest'],
        'BG' => ['保加利亚', '保加利亚|索非亚', 'BGR?', 'Bulgaria|Sofia'],
        'UA' => ['乌克兰', '乌克兰|烏克蘭|基辅', 'UA|UKR', 'Ukraine|Kyiv|Kiev'],
        'GR' => ['希腊', '希腊|雅典', 'GRC?', 'Greece|Athens'],
        'LU' => ['卢森堡', '卢森堡', 'LUX?', 'Luxembourg'],
        'LV' => ['拉脱维亚', '拉脱维亚', 'LVA', 'Latvia'],
        'LT' => ['立陶宛', '立陶宛', 'LTU', 'Lithuania'],
        'EE' => ['爱沙尼亚', '爱沙尼亚', 'EST', 'Estonia'],
        'MD' => ['摩尔多瓦', '摩尔多瓦', 'MDA', 'Moldova'],
        'ZA' => ['南非', '南非|约翰内斯堡|开普敦', 'ZAF?', 'South Africa|Johannesburg|Cape Town'],
        'EG' => ['埃及', '埃及|开罗', 'EGY?', 'Egypt|Cairo'],
        'NG' => ['尼日利亚', '尼日利亚|拉各斯', 'NGA', 'Nigeria|Lagos'],
        'BR' => ['巴西', '巴西|圣保罗', 'BRA?', 'Brazil|Sao Paulo|São Paulo'],
        'AR' => ['阿根廷', '阿根廷|布宜诺斯艾利斯', 'ARG?', 'Argentina|Buenos Aires'],
        'CL' => ['智利', '智利|圣地亚哥', 'CHL', 'Chile|Santiago'],
        'CO' => ['哥伦比亚', '哥伦比亚|波哥大', 'COL', 'Colombia|Bogota'],
        'PE' => ['秘鲁', '秘鲁', 'PER', 'Peru|Lima'],
        'MX' => ['墨西哥', '墨西哥', 'MX|MEX', '(?<!New )Mexico'],
        // CN2 is a network, and names of nodes elsewhere have their carrier or their entry in them.
        'CN' => ['中国大陆', '中国大陆|中國大陸|回国|回國', 'CN(?!2(?![0-9]))|CHN', 'Mainland China'],
    ];

    private static ?string $pattern = null;

    public static function of(string $name): string
    {
        self::$pattern ??= '~' . implode('|', array_map(
            static fn (string $code, array $region): string => "(?:{$region[1]}|(?<![A-Za-z])(?:{$region[2]}|(?<![0-9])(?!(?:LV|NO)[0-9]){$code}(?=[-_][0-9]|[0-9]{2})(?![-_]?[0-9]+ ?(?:天|个月|(?i:day|month)))|(?i:{$region[3]}))(?![A-Za-z]))(*MARK:{$code})",
            array_keys(self::REGIONS),
            self::REGIONS
        )) . '|[\x{1F1E6}-\x{1F1FF}]{2}~u';

        if (preg_match(self::$pattern, $name, $match) !== 1) {
            return self::UNKNOWN;
        }

        // Names have these of China for where a relay starts, and the flag also for Taiwan.
        $behind = in_array($match[0], ['CN', 'CHN', '🇨🇳'], true)
            ? self::of(substr($name, strpos($name, $match[0]) + strlen($match[0])))
            : self::UNKNOWN;

        return $behind === self::UNKNOWN ? $match['MARK'] ?? self::ofFlag($match[0]) : $behind;
    }

    public static function name(string $code): string
    {
        return $code === self::UNKNOWN ? '其他地区' : self::REGIONS[$code][0] ?? $code;
    }

    private static function ofFlag(string $flag): string
    {
        $code = implode(array_map(
            static fn (string $letter): string => chr(mb_ord($letter, 'UTF-8') - self::FLAG_A + ord('A')),
            mb_str_split($flag, 1, 'UTF-8')
        ));

        return $code === 'UM' ? 'US' : $code;
    }
}
