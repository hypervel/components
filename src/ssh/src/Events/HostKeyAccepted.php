<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Events;

use Hypervel\Ssh\Algorithms\HostKeyType;
use Hypervel\Ssh\HostKey\HostKeyFingerprint;
use Hypervel\Ssh\Support\TargetIdentity;

class HostKeyAccepted
{
    public function __construct(
        public readonly string $operationId,
        public readonly TargetIdentity $target,
        public readonly HostKeyFingerprint $fingerprint,
        public readonly ?HostKeyType $keyType = null,
        public readonly ?string $correlationId = null,
    ) {
    }
}
