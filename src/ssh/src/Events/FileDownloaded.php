<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Events;

use Hypervel\Ssh\Support\TargetIdentity;

class FileDownloaded
{
    public function __construct(
        public readonly string $operationId,
        public readonly TargetIdentity $target,
        public readonly string $remotePath,
        public readonly string $localPath,
        public readonly int $bytes,
        public readonly float $durationMs,
        public readonly ?string $correlationId = null,
    ) {
    }
}
