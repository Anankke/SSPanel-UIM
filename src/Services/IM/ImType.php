<?php

declare(strict_types=1);

namespace App\Services\IM;

use App\Models\Config;
use function array_filter;
use function array_values;

// The values are stored in user.im_type and must never be renumbered.
enum ImType: int
{
    case None = 0;
    case Slack = 1;
    case Discord = 2;
    case Telegram = 4;

    public static function map(): array
    {
        $map = [];

        foreach (self::cases() as $case) {
            $map[$case->name] = $case->value;
        }

        return $map;
    }

    /**
     * @return list<self> the services users can bind an account of
     */
    public static function configured(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $type): bool => match ($type) {
            self::None => false,
            self::Slack => Config::obtain('slack_client_id') && Config::obtain('slack_client_secret'),
            self::Discord => Config::obtain('discord_client_id') && Config::obtain('discord_client_secret'),
            self::Telegram => Config::obtain('telegram_token') && Config::obtain('telegram_webhook_token'),
        }));
    }
}
