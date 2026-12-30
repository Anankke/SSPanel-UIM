<?php

declare(strict_types=1);

namespace App\Services\Import;

final class Report
{
    /** @var array<string, int> */
    public array $counts = [];

    /** @var list<string> */
    public array $notes = [];
}
