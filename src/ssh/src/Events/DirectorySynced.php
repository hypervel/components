<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Events;

use Hypervel\Ssh\Support\TargetIdentity;

class DirectorySynced
{
    public function __construct(
        public readonly string $operationId,
        public readonly TargetIdentity $target,
        public readonly string $localDirectory,
        public readonly string $remoteDirectory,
        public readonly int $uploaded,
        public readonly int $skipped,
        public readonly int $deleted,
        public readonly float $durationMs,
        public readonly ?string $correlationId = null,
    ) {
    }
}
