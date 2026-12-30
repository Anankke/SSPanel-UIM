<?php

declare(strict_types=1);

namespace App\Services\Import;

interface OldSite
{
    /** @return iterable<OldUser> */
    public function users(): iterable;

    /** @return list<OldPlan> */
    public function plans(): array;

    /** @return iterable<OldOrder> oldest first, only paid ones */
    public function orders(): iterable;

    /** @return list<OldNode> */
    public function nodes(): array;

    /** @return list<OldCoupon> */
    public function coupons(): array;

    /** @return list<OldGiftCard> only unused ones */
    public function giftCards(): array;

    /** @return array<int, non-empty-list<string>> the one to show first */
    public function inviteCodes(): array;

    /** @return iterable<OldTicket> */
    public function tickets(): iterable;

    /** @return list<OldText> newest first */
    public function notices(): array;

    /** @return list<OldText> */
    public function articles(): array;

    /** @return iterable<OldCommission> */
    public function commissions(): iterable;

    public function templates(): OldTemplates;

    /** @return list<string> */
    public function obstacles(): array;

    /** @return array<string, int> */
    public function leftBehind(): array;

    /** @return list<string> */
    public function warnings(): array;

    /** @return array<string, string> */
    public function settings(): array;

    public function trial(): ?OldTrial;

    public function subscribePath(): string;

    public function serverToken(): string;

    /** @return array<string, string> */
    public function addresses(): array;

    /** @return array<string, string> */
    public function lostNodes(): array;
}
