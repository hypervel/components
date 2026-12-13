<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Exceptions;

use Hypervel\Yaml\Diagnostic;
use RuntimeException;
use Throwable;

class ParseException extends RuntimeException
{
    /**
     * Create a new parse exception.
     */
    public function __construct(public readonly Diagnostic $diagnostic, ?Throwable $previous = null)
    {
        parent::__construct($diagnostic->describe(), 0, $previous);
    }
}
