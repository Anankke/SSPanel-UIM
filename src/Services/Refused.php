<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * The message is shown to the user.
 */
abstract class Refused extends RuntimeException
{
}
