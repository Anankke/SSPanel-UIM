<?php

declare(strict_types=1);

namespace App\Services\Node;

use RuntimeException;

/**
 * 消息会回给节点，不说明是哪一项不对
 */
final class NodeRefused extends RuntimeException
{
}
