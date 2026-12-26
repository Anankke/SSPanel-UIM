<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;

interface Registration
{
    /**
     * Before the row is saved: may ban the user with AccountStanding::banNew(), set a remark, grant a trial.
     */
    public function apply(User $user): void;

    /**
     * After the row is saved.
     */
    public function saved(User $user): void;
}
