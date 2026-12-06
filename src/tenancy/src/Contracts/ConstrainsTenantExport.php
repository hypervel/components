<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

use Hypervel\Database\Query\Builder;
use Hypervel\Support\CarbonImmutable;

interface ConstrainsTenantExport
{
    /**
     * Limit a table's export to the rows the source still keeps.
     *
     * The exporter applies the constraint to the tenant's rows before its
     * cursor, order and limit, using the same instant for every delivery.
     */
    public function exportable(Builder $query, CarbonImmutable $asOf): Builder;
}
