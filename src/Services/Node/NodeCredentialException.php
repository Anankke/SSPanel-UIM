<?php

declare(strict_types=1);

namespace App\Services\Node;

use RuntimeException;

// $exit_code：2 输入不对，3 与现状冲突，4 找不到或不唯一；消息里不带密钥和校验值
final class NodeCredentialException extends RuntimeException
{
    public function __construct(public readonly string $error, public readonly int $exit_code, string $message)
    {
        parent::__construct($message);
    }
}
