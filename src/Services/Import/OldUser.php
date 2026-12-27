<?php

declare(strict_types=1);

namespace App\Services\Import;

/**
 * An account of the old site. Traffic in bytes, money in yuan, times in Unix seconds.
 */
final readonly class OldUser
{
    /**
     * @param numeric-string $balance
     * @param numeric-string $commission what the user may withdraw
     * @param int|null $group_id null for a user who may use no node
     * @param int|null $expires_at null for a plan without end
     * @param int|null $next_reset_at null when the traffic does not start over
     * @param int $discount per cent off all that the user buys
     * @param numeric-string $commission_rate per cent of what those he invited pay, 0 for what the site gives
     * @param int $commission_type how often: 0 for what the site does, 1 for every order, 2 for the first one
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
        public int $discount = 0,
        public string $commission_rate = '0.00',
        public int $commission_type = 0,
        public bool $wants_expiry_reminders = true,
        public bool $wants_traffic_reminders = true,
    ) {
    }

    /**
     * Whether the old site lets him use nodes. The administrator may have put him in a group without a plan.
     */
    public function hasAccess(int $now): bool
    {
        return $this->group_id !== null && ($this->expires_at === null || $this->expires_at >= $now);
    }
}
