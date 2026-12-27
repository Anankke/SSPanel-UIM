<?php

declare(strict_types=1);

namespace App\Services\Import;

/**
 * What a site of another panel has, whatever its tables look like.
 */
interface OldSite
{
    /**
     * @return iterable<OldUser>
     */
    public function users(): iterable;

    /**
     * @return list<OldPlan> in the order the site lists them
     */
    public function plans(): array;

    /**
     * @return iterable<OldOrder> oldest first, only paid ones
     */
    public function orders(): iterable;

    /**
     * @return list<OldNode>
     */
    public function nodes(): array;

    /**
     * @return list<OldCoupon>
     */
    public function coupons(): array;

    /**
     * @return list<OldGiftCard> only unused ones
     */
    public function giftCards(): array;

    /**
     * @return array<int, non-empty-list<string>> user id => the codes that still work, the one to show first
     */
    public function inviteCodes(): array;

    /**
     * @return iterable<OldTicket>
     */
    public function tickets(): iterable;

    /**
     * @return list<OldText> newest first
     */
    public function notices(): array;

    /**
     * @return list<OldText>
     */
    public function articles(): array;

    /**
     * @return iterable<OldCommission>
     */
    public function commissions(): iterable;

    public function templates(): OldTemplates;

    /**
     * Why this site cannot be brought over as it is, one reason each. Empty when it can.
     *
     * @return list<string>
     */
    public function obstacles(): array;

    /**
     * @return array<string, int> what is not brought over => how many of it there are
     */
    public function leftBehind(): array;

    /**
     * @return list<string> what the administrator has to know about this site
     */
    public function warnings(): array;

    /**
     * @return array<string, string> settings here that say what the old site did
     */
    public function settings(): array;

    public function trial(): ?OldTrial;

    /**
     * The path that subscribe links of the site have, with {token} where the token is a part of it.
     */
    public function subscribePath(): string;

    /**
     * The key that the back ends of the site show.
     */
    public function serverToken(): string;

    /**
     * @return array<string, string> webAPIUrl, where its back ends go, and subUrl, where its clients go, if it says so
     */
    public function addresses(): array;

    /**
     * @return array<string, string> name of a node that is not brought over => why
     */
    public function lostNodes(): array;
}
