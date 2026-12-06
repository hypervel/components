<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Testing;

use Hypervel\Ssh\Support\TargetIdentity;

class RecordedCommand
{
    public function __construct(
        public readonly TargetIdentity $target,
        public readonly string $command,
    ) {
    }

    /**
     * Get the target host.
     */
    public function host(): string
    {
        return $this->target->host;
    }
}
