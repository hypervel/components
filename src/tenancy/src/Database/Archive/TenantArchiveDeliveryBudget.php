<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Transient;

/** @internal */
class TenantArchiveDeliveryBudget implements Transient
{
    private int $objects;

    private int $bytes;

    /**
     * Allocate one budget shared by all groups in this delivery.
     */
    public function __construct(Repository $config)
    {
        $this->objects = $config->integer('tenancy.data_operations.chunks_per_delivery');
        $this->bytes = $this->objects * $config->integer('tenancy.data_operations.chunk_bytes');
    }

    /**
     * Charge a completed object, including one that crosses the byte target.
     */
    public function consume(int $bytes): void
    {
        --$this->objects;
        $this->bytes -= $bytes;
    }

    /**
     * Determine whether the next object needs another delivery.
     */
    public function exhausted(): bool
    {
        return $this->objects <= 0 || $this->bytes <= 0;
    }
}
