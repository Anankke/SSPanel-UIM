<?php

declare(strict_types=1);

namespace App\Utils;

use function array_pop;
use function base64_decode;
use function count;
use function end;
use function max;
use function mb_strlen;
use function mb_substr;
use function preg_match;
use function preg_replace;
use function restore_error_handler;
use function set_error_handler;
use function sprintf;
use function strlen;
use function substr;
use function trim;
use const PREG_UNMATCHED_AS_NULL;

/**
 * 审计规则的正则由节点用 Go 的 regexp（RE2）编译，去匹配每条新连接的第一段数据，命中就断开。这里只收 Go 和 PCRE 都认的
 * 写法，语法和会不会命中正常连接再借 PCRE 判断；\v 两边意思不同，不收。节点一侧加了新写法时，这里要跟着放开。
 */
final class DetectRegex
{
    private const TOKEN = <<<'REGEX'
~(?(DEFINE)
    (?<char> \\ (?: [afnrt\ -/:-@\[-`{-\~] | x[0-9A-Fa-f]{2} | x\{[0-9A-Fa-f]{1,6}\} ) )
    (?<in_class> (?&char) | \[ (?![:.=]) | [^\\\[\]\x00-\x08\x0A-\x1F\x7F] )
)
\G(?:
    (?<open> \( (?: \? (?: P<[A-Za-z_][A-Za-z0-9_]*> | (?: [imsU]+ (?:-[imsU]+)? | -[imsU]+ )? : ) | (?![?*]) ) )
    | (?<close> \) )
    | (?<repeat> (?: [*+?] | \{ (?<min>0|[1-9][0-9]{0,3}) (?: , (?<max>0|[1-9][0-9]{0,3})? )? \} ) \?? )
    | (?<gap> [|^$] | \\[bBAz] | \(\? (?: [imsU]+ (?:-[imsU]+)? | -[imsU]+ ) \) )
    | (?<one>
        (?&char)
        | \\[dswDSW]
        | \[ \^? (?:
            \[: \^? (?:alnum|alpha|ascii|blank|cntrl|digit|graph|lower|print|punct|space|upper|word|xdigit) :\]
            | \\[dswDSW]
            | (?&in_class) (?: - (?&in_class) | (?!-) | (?=-\]) )
        )+ \]
        | \{ (?![0-9,\s])
        | [^\\()\[|*+?{^$\x00-\x08\x0A-\x1F\x7F]
    )
)~xu
REGEX;
    /** Go 的上限，嵌套的重复按相乘算 */
    private const MAX_REPEAT = 1000;
    private const HTTP_REQUEST = "GET / HTTP/1.1\r\nHost: example.com\r\nUser-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36\r\nAccept: */*\r\nAccept-Language: zh-CN,zh;q=0.9\r\nAccept-Encoding: gzip, deflate\r\nConnection: keep-alive\r\n\r\n";
    /** OpenSSL 连 example.com 发出的 ClientHello。不成 UTF-8 的字节已各换成一个 U+FFFD，Go 的 regexp 就是这样读的。 */
    private const CLIENT_HELLO = <<<'BASE64'
FgMBARcBAAETAwPvv73vv73vv71p77+977+9Ke+/vUkH77+9OO+/ve+/vTdQ77+9Qu+/vSsJIu+/vWrvv73vv702IE7vv73vv70EICJ1VO+/vSwAHO+/
ve+/ve+/ve+/ve+/ve+/ve+/ve+/ve+/ve+/ve+/vRxS77+977+9Bi9S77+977+9U++/vUt1UQAGEwETAhMDAQAA77+9AAoABAACAB0AIwAAABYAAAAX
AAAADQBEAEIJBQkGCQQEAwUDBgMIBwgICBoIGwgcCAkICggLCAQIBQgGBAEFAQYBCREJEgkTCRQJFQkWCRcJGAkZCRoJGwkcBwgAKwADAgMEAC0AAgEB
ADMAJgAkAB0AID7vv710aFpJKBE5IC/vv70WXBRPU++/ve+/ve+/ve+/ve+/vVoxTj4Q77+977+9PCJEABsABwYAAgABAAMAAAAQAA4AAAtleGFtcGxl
LmNvbQAQAA4ADAJoMghodHRwLzEuMQ==
BASE64;

    /**
     * 这条正则为什么不能存；能存时是 null
     */
    public static function problem(string $regex): ?string
    {
        if (trim($regex) === '') {
            return '正则表达式不能为空：空的规则会让节点断开所有新连接';
        }

        if (preg_match('//u', $regex) !== 1) {
            return '正则表达式不是合法的 UTF-8 文本';
        }

        $problem = self::unsupported($regex);

        if ($problem !== null) {
            return $problem;
        }

        // D：Go 的 $ 只认结尾，不认结尾换行之前
        $pattern = "\x01{$regex}\x01uD";
        $reason = '';
        set_error_handler(static function (int $level, string $message) use (&$reason): bool {
            $reason = preg_replace('/^.*Compilation failed: /', '', $message);

            return true;
        });
        $matched = preg_match($pattern, '');
        restore_error_handler();

        if ($matched === false) {
            return '正则表达式编译不过：' . $reason;
        }

        if ($matched === 1) {
            return '正则表达式能匹配空串，会让节点断开所有新连接：检查有没有多余的 |，或者整条都可有可无（如 .*）';
        }

        foreach (['HTTP 请求' => self::HTTP_REQUEST, 'TLS 握手' => base64_decode(self::CLIENT_HELLO)] as $traffic => $data) {
            $matched = preg_match($pattern, $data);

            if ($matched === 1) {
                return '正则表达式会命中普通的 ' . $traffic . '，让节点断开正常连接：写得更具体些';
            }

            if ($matched === false) {
                return '正则表达式匹配起来太费时，看不出会不会断开正常连接：少用嵌套的 * 和 +';
            }
        }

        return null;
    }

    private static function unsupported(string $regex): ?string
    {
        // 每层括号里最大的重复次数；$last 是刚读完的那一项的，null 表示后面不能接量词
        $groups = [1];
        $last = null;
        $length = strlen($regex);

        for ($offset = 0; $offset < $length; $offset += strlen($token[0])) {
            $known = preg_match(self::TOKEN, $regex, $token, PREG_UNMATCHED_AS_NULL, $offset) === 1;

            if (! $known || ($token['repeat'] !== null && $last === null)) {
                return sprintf(
                    '正则表达式从第 %d 个字符起的「%s」不能用：这里没写完整，或者用了面板和节点不都支持的写法（如环视、反向引用、占有量词）',
                    mb_strlen(substr($regex, 0, $offset), 'UTF-8') + 1,
                    mb_substr(substr($regex, $offset), 0, 10, 'UTF-8')
                );
            }

            if ($token['open'] !== null) {
                $groups[] = 1;
                $last = null;
            } elseif ($token['close'] !== null) {
                $last = count($groups) > 1 ? array_pop($groups) : 1;
            } elseif ($token['repeat'] !== null) {
                $last *= max(1, (int) ($token['max'] ?? $token['min']));

                if ($last > self::MAX_REPEAT) {
                    return '正则表达式的重复次数太多：节点最多收 ' . self::MAX_REPEAT . ' 次，嵌套的按相乘算';
                }
            } else {
                $last = $token['one'] !== null ? 1 : null;
            }

            $groups[count($groups) - 1] = max(end($groups), $last ?? 1);

            if ($token['repeat'] !== null) {
                $last = null;
            }
        }

        return null;
    }
}
