<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Events;

use Hypervel\Ssh\Support\TargetIdentity;

class CommandExecuted
{
    public function __construct(
        public readonly string $operationId,
        public readonly TargetIdentity $target,
        public readonly string $command,
        public readonly int $exitCode,
        public readonly float $durationMs,
        public readonly ?string $stdout = null,
        public readonly ?string $stderr = null,
        public readonly ?string $correlationId = null,
    ) {
    }
}
