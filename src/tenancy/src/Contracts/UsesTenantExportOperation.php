<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

interface UsesTenantExportOperation extends TenantTableTransformer
{
    /**
     * Return a copy bound to the same export as its related datasets.
     */
    public function forExport(string $operationUuid): static;
}
