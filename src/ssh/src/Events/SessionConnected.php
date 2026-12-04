<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Events;

use Hypervel\Ssh\HostKey\HostKeyPolicy;
use Hypervel\Ssh\Support\TargetIdentity;

class SessionConnected
{
    public function __construct(
        public readonly string $operationId,
        public readonly TargetIdentity $target,
        public readonly HostKeyPolicy $hostKeyPolicy,
        public readonly bool $reused,
        public readonly ?string $correlationId = null,
    ) {
    }
}
