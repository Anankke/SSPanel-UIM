<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

final class Stash extends Base
{
    public function getContent($user): string
    {
        return (new Clash($this->nodes($user), $this->askedByLink()))->fill('Stash', $user);
    }
}
