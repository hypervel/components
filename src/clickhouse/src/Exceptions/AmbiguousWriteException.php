<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Exceptions;

/**
 * The server may have accepted a write whose completion could not be confirmed.
 */
class AmbiguousWriteException extends ConnectionException
{
}
