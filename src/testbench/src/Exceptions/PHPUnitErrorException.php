<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Exceptions;

use Exception;

class PHPUnitErrorException extends \PHPUnit\Framework\Exception
{
    /**
     * Create a new PHPUnit error exception.
     */
    public function __construct(string $message, int $code, string $file, int $line, ?Exception $previous = null)
    {
        parent::__construct($message, $code, $previous);

        $this->file = $file;
        $this->line = $line;
    }

    /**
     * Get serializable trace for PHPUnit.
     *
     * @codeCoverageIgnore
     *
     * @return list<array{function: string, line?: int, file?: string, class?: class-string, type?: '->'|'::', args?: list<mixed>, object?: object}>
     */
    public function getPHPUnitExceptionTrace(): array
    {
        return $this->serializableTrace;
    }
}
