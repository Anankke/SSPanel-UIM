<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Services\Import\OldSite;
use App\Services\Import\OldTemplates;
use App\Services\Import\OldTrial;

/**
 * An old site that has what a test puts in it.
 */
final class OldShop implements OldSite
{
    public array $users = [];
    public array $plans = [];
    public array $orders = [];
    public array $nodes = [];
    public array $coupons = [];
    public array $giftCards = [];
    public array $inviteCodes = [];
    public array $tickets = [];
    public array $notices = [];
    public array $articles = [];
    public array $commissions = [];
    public array $obstacles = [];
    public array $settings = [];
    public array $leftBehind = [];
    public ?OldTrial $trial = null;

    public function users(): iterable
    {
        return $this->users;
    }

    public function plans(): array
    {
        return $this->plans;
    }

    public function settings(): array
    {
        return $this->settings;
    }

    public function orders(): iterable
    {
        return $this->orders;
    }

    public function nodes(): array
    {
        return $this->nodes;
    }

    public function coupons(): array
    {
        return $this->coupons;
    }

    public function giftCards(): array
    {
        return $this->giftCards;
    }

    public function inviteCodes(): array
    {
        return $this->inviteCodes;
    }

    public function tickets(): iterable
    {
        return $this->tickets;
    }

    public function notices(): array
    {
        return $this->notices;
    }

    public function articles(): array
    {
        return $this->articles;
    }

    public function commissions(): iterable
    {
        return $this->commissions;
    }

    public function templates(): OldTemplates
    {
        return new OldTemplates();
    }

    public function obstacles(): array
    {
        return $this->obstacles;
    }

    public function leftBehind(): array
    {
        return $this->leftBehind;
    }

    public function warnings(): array
    {
        return [];
    }

    public function serverToken(): string
    {
        return 'token';
    }

    public function trial(): ?OldTrial
    {
        return $this->trial;
    }

    public function addresses(): array
    {
        return [];
    }

    public function lostNodes(): array
    {
        return [];
    }

    public function subscribePath(): string
    {
        return '/api/v1/client/subscribe';
    }
}
