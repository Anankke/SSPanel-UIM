<?php

declare(strict_types=1);

namespace App\Services\Import;

final readonly class OldTicket
{
    /**
     * @param list<array{by_user: bool, text: string, at: int}> $messages oldest first
     */
    public function __construct(
        public int $id,
        public int $user_id,
        public string $title,
        public bool $is_closed,
        public bool $waits_for_admin,
        public array $messages,
        public int $created_at,
    ) {
    }
}
