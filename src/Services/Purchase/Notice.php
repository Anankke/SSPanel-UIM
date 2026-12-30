<?php

declare(strict_types=1);

namespace App\Services\Purchase;

use App\Services\NoticeLink;

/**
 * What to tell the user once the transaction is committed
 */
final readonly class Notice
{
    public function __construct(
        public int $user_id,
        public string $title,
        public string $text,
        public ?NoticeLink $link = null
    ) {
    }
}
