<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use Hypervel\Contracts\Container\Transient;

readonly class InsertResult implements Transient
{
    /**
     * Capture the server acknowledgement without retaining the upload source.
     */
    public function __construct(
        protected string $queryId,
        protected Summary $summary,
        protected bool $waited,
        protected bool $retried = false,
    ) {
    }

    /**
     * Get the logical insert's query identifier.
     */
    public function queryId(): string
    {
        return $this->queryId;
    }

    /**
     * Get the server's reported insert counters.
     */
    public function summary(): Summary
    {
        return $this->summary;
    }

    /**
     * Determine whether acknowledgement followed completed insertion.
     */
    public function waited(): bool
    {
        return $this->waited;
    }

    /**
     * Determine whether the exact insert was replayed with its deduplication token.
     */
    public function retried(): bool
    {
        return $this->retried;
    }
}
