<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GiftCard;
use App\Models\User;
use App\Utils\Tools;
use RuntimeException;
use function strtolower;
use function time;
use function trim;

/**
 * The only writer of the status of gift cards. A card locks before its user, and both before anything else is read.
 */
final class GiftCards
{
    private const UNUSED = 0;
    private const USED = 1;

    /**
     * @return list<string> the codes of the new cards
     */
    public static function issue(int $count, int $balance, int $length): array
    {
        return DB::connection()->transaction(static function () use ($count, $balance, $length): array {
            $codes = [];

            for ($i = 0; $i < $count; $i++) {
                $code = Tools::genRandomChar($length) ?: throw new RuntimeException('No random code for a gift card');
                GiftCard::query()->create([
                    'card' => $code,
                    'balance' => $balance,
                    'create_time' => time(),
                    'status' => self::UNUSED,
                    'use_time' => 0,
                    'use_user' => 0,
                ]);
                $codes[] = $code;
            }

            return $codes;
        }, 3);
    }

    /**
     * @throws GiftCardRefused
     */
    public static function redeem(string $code, int $user_id): GiftCard
    {
        // The column has no index: a locking read by code would lock every card.
        $id = GiftCard::query()->where('card', strtolower(trim($code)))->value('id');

        return DB::connection()->transaction(static function () use ($id, $user_id): GiftCard {
            $card = GiftCard::findLocked($id);
            $user = User::findLocked($user_id);

            if ($card?->status !== self::UNUSED || $user === null || $user->is_shadow_banned) {
                throw new GiftCardRefused('礼品卡无效');
            }

            $card->status = self::USED;
            $card->use_time = time();
            $card->use_user = $user->id;
            $card->save();

            Wallet::credit($user->id, $card->balance, '礼品卡充值 ' . $card->card);

            return $card;
        }, 3);
    }

    public static function delete(int $id): void
    {
        GiftCard::query()->where('id', $id)->delete();
    }
}
