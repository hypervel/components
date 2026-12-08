<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Exceptions;

use RuntimeException;
use Throwable;

class ConversionException extends RuntimeException
{
    /**
     * Create a conversion exception with its available source range.
     *
     * @param null|array{int, int} $range UTF-8 byte offsets with an exclusive end
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?array $range = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
