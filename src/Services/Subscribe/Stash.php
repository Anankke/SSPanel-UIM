<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

/**
 * For a site with a template for Stash of its own, else Stash gets what Clash does.
 */
final class Stash extends Base
{
    public function getContent($user): string
    {
        return (new Clash($this->nodes($user), $this->askedByLink()))->fill('Stash', $user);
    }
}
