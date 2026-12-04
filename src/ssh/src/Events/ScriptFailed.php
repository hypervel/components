<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Events;

use Hypervel\Ssh\Support\TargetIdentity;
use Throwable;

class ScriptFailed
{
    public function __construct(
        public readonly string $operationId,
        public readonly TargetIdentity $target,
        public readonly Throwable $exception,
        public readonly float $durationMs,
        public readonly ?string $correlationId = null,
    ) {
    }
}
