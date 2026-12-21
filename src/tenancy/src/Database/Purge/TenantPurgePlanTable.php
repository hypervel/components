<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Purge;

use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Enums\PurgeStrategy;

final readonly class TenantPurgePlanTable
{
    /**
     * Create a reviewed tenant-table purge fact.
     *
     * @param list<string> $deferredColumns
     */
    public function __construct(
        public string $table,
        public PurgeStrategy $strategy,
        public array $deferredColumns,
        public int $estimatedRows,
        public ?string $purgeModel = null,
    ) {
    }

    /**
     * Build the operator-visible description of a table.
     */
    public static function fromNode(TenantTableNode $node, int $estimatedRows = 0): self
    {
        return new self($node->table, $node->purge, $node->deferredColumns(), $estimatedRows, $node->purgeModel);
    }

    /**
     * Return the deletion instructions independently of the current row count.
     *
     * @return array{string, string, null|string, list<string>}
     */
    public function definition(): array
    {
        return [$this->table, $this->strategy->value, $this->purgeModel, $this->deferredColumns];
    }
}
