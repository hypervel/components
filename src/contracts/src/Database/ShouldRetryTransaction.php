<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Database;

/**
 * Mark an exception that a fresh attempt of the outer transaction can resolve.
 */
interface ShouldRetryTransaction
{
}
