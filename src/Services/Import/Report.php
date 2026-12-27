<?php

declare(strict_types=1);

namespace App\Services\Import;

final class Report
{
    /**
     * @var array<string, int> what came over => how many
     */
    public array $counts = [];

    /**
     * @var list<string> what the administrator has to know or do
     */
    public array $notes = [];
}
