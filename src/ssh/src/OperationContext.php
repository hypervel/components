<?php

declare(strict_types=1);

namespace Hypervel\Ssh;

use InvalidArgumentException;

final readonly class OperationContext
{
    public function __construct(
        public string $operationId,
        public ?string $correlationId,
        public int $commandTimeout,
        public int $readTimeout,
    ) {
        if ($this->operationId === '') {
            throw new InvalidArgumentException('The SSH operation ID must not be empty.');
        }

        if ($this->commandTimeout <= 0) {
            throw new InvalidArgumentException('The SSH command timeout must be positive.');
        }

        if ($this->readTimeout <= 0) {
            throw new InvalidArgumentException('The SSH read timeout must be positive.');
        }
    }
}
