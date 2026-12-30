<?php

declare(strict_types=1);

namespace App\Services;

enum TicketNotice: string
{
    case Link = 'link';
    case Content = 'content';
}
