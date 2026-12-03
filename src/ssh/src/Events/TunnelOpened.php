<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Events;

use Hypervel\Ssh\Support\TargetIdentity;

class TunnelOpened
{
    public function __construct(
        public readonly string $operationId,
        public readonly TargetIdentity $target,
        public readonly string $remoteHost,
        public readonly int $remotePort,
        public readonly ?string $correlationId = null,
    ) {
    }
}
