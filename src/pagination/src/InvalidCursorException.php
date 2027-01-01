<?php

declare(strict_types=1);

namespace Hypervel\Pagination;

use RuntimeException;

/**
 * A cursor supplied by a client cannot be used for the page it was sent to.
 */
final class InvalidCursorException extends RuntimeException
{
}
