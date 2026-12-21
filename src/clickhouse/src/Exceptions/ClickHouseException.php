<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Exceptions;

use Hypervel\ClickHouse\Client\Request;
use RuntimeException;
use Throwable;

class ClickHouseException extends RuntimeException
{
    /**
     * Capture a server failure without retaining its connection or upload source.
     */
    public function __construct(
        string $message,
        public readonly string $endpoint,
        public readonly ?string $queryId = null,
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?Request $request = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
