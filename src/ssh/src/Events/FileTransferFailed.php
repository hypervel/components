<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Events;

use Hypervel\Ssh\Support\TargetIdentity;
use Throwable;

class FileTransferFailed
{
    public function __construct(
        public readonly string $operationId,
        public readonly TargetIdentity $target,
        public readonly string $sourcePath,
        public readonly string $destinationPath,
        public readonly Throwable $exception,
        public readonly float $durationMs,
        public readonly ?string $correlationId = null,
    ) {
    }
}
