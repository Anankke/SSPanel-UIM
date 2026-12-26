<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * There is no answer. The message is shown to the admin.
 */
final class LLMFailed extends RuntimeException
{
}
