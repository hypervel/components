<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Events;

use Hypervel\Ssh\Support\TargetIdentity;

class TerminalOpened
{
    public function __construct(
        public readonly string $operationId,
        public readonly TargetIdentity $target,
        public readonly string $term,
        public readonly int $width,
        public readonly int $height,
        public readonly ?string $correlationId = null,
    ) {
    }
}
