<?php

declare(strict_types=1);

namespace App\Services\Import;

// Traffic in bytes, money in yuan, times in Unix seconds.
final readonly class OldUser
{
    /**
     * @param numeric-string $balance
     * @param numeric-string $commission
     * @param numeric-string $commission_rate per cent, 0 for what the site gives
     */
    public function __construct(
        public int $id,
        public string $email,
        public string $password_hash,
        public string $uuid,
        public string $subscribe_token,
        public string $balance,
        public string $commission,
        public int $up,
        public int $down,
        public int $traffic,
        public ?int $plan_id,
        public ?int $group_id,
        public ?int $expires_at,
        public ?int $next_reset_at,
        public int $speed_limit,
        public int $device_limit,
        public bool $renews,
        public bool $is_banned,
        public bool $is_admin,
        public bool $is_staff,
        public ?int $invited_by,
        public ?string $telegram_id,
        public string $remark,
        public int $registered_at,
        public int $last_login_at,
        public int $last_used_at,
        // Per cent off.
        public int $discount = 0,
        public string $commission_rate = '0.00',
        // 0 for what the site does, 1 for every order, 2 for the first one.
        public int $commission_type = 0,
        public bool $wants_expiry_reminders = true,
        public bool $wants_traffic_reminders = true,
    ) {
    }

    // The administrator may have put him in a group without a plan.
    public function hasAccess(int $now): bool
    {
        return $this->group_id !== null && ($this->expires_at === null || $this->expires_at >= $now);
    }
}
