<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Exceptions;

use Hypervel\ClickHouse\Client\Request;
use RuntimeException;
use Throwable;

class ConnectionException extends RuntimeException
{
    /**
     * Capture a transport failure independently of server-reported query errors.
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
