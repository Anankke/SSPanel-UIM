<?php

declare(strict_types=1);

namespace App\Services\Node;

use RuntimeException;

/**
 * $error 是命令行输出的固定代码；$exit_code：2 输入不对，3 与现状冲突，4 对象不存在；消息里不带密钥和校验值
 */
final class NodeCredentialException extends RuntimeException
{
    public function __construct(public readonly string $error, public readonly int $exit_code, string $message)
    {
        parent::__construct($message);
    }
}
