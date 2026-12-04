<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Throwable;

final readonly class TenantBatchResult
{
    /**
     * @param array<string, Throwable> $failures
     */
    public function __construct(
        public int $attempted,
        public int $succeeded,
        public array $failures,
    ) {
    }

    /**
     * Determine whether every tenant completed successfully.
     */
    public function successful(): bool
    {
        return $this->failures === [];
    }
}
