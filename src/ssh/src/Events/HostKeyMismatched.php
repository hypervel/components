<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Events;

use Hypervel\Ssh\Algorithms\HostKeyType;
use Hypervel\Ssh\HostKey\HostKeyFingerprint;
use Hypervel\Ssh\Support\TargetIdentity;

class HostKeyMismatched
{
    public function __construct(
        public readonly string $operationId,
        public readonly TargetIdentity $target,
        public readonly ?HostKeyFingerprint $expected,
        public readonly HostKeyFingerprint $actual,
        public readonly ?HostKeyType $keyType = null,
        public readonly ?string $correlationId = null,
    ) {
    }
}
