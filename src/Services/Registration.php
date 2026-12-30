<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;

interface Registration
{
    // Before the row is saved: a ban goes through AccountStanding::banNew().
    public function apply(User $user): void;

    public function saved(User $user): void;
}
