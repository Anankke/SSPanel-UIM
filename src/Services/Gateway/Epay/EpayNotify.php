<?php

declare(strict_types=1);

namespace App\Services\Gateway\Epay;

use function is_string;
use function strpbrk;

final class EpayNotify
{
    private array $epay_config;

    public function __construct($epay_config)
    {
        $this->epay_config = $epay_config;
    }

    public function verifyNotify(): bool
    {
        // 网关的通知不带这两个参数
        if (isset($_GET['notify_url']) || isset($_GET['return_url'])) {
            return false;
        }

        // 网关的通知里，参数名和参数值都是不含 &、= 和反斜杠的文字
        foreach ($_GET as $name => $value) {
            if (! is_string($value) || strpbrk($name . $value, '&=\\') !== false) {
                return false;
            }
        }

        return $this->getSignVeryfy($_GET, $_GET['sign'] ?? '');
    }

    public function getSignVeryfy($para_temp, $sign): bool
    {
        //除去待签名参数数组中的空值和签名参数
        $para_filter = EpayTool::paraFilter($para_temp);
        //对待签名参数数组排序
        $para_sort = EpayTool::argSort($para_filter);
        //把数组所有元素，按照“参数=参数值”的模式用“&”字符拼接成字符串
        $prestr = EpayTool::createLinkstring($para_sort);

        return EpayTool::verify($prestr, $sign, $this->epay_config['key']);
    }
}
