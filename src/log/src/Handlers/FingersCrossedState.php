<?php

declare(strict_types=1);

namespace Hypervel\Log\Handlers;

use Monolog\LogRecord;

final class FingersCrossedState
{
    /**
     * @param list<LogRecord> $buffer
     */
    public function __construct(
        public bool $buffering = true,
        public array $buffer = []
    ) {
    }
}
