<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Rules;

use Hypervel\Tenancy\TenancyManager;
use Hypervel\Validation\Rules\Exists;

class ExistsForTenant extends TenantPresenceRule
{
    /**
     * Create a new tenant-aware exists rule.
     */
    public function __construct(
        TenancyManager $tenancy,
        string $table,
        string $column = 'NULL',
    ) {
        parent::__construct(
            $tenancy,
            new Exists($table, $column),
        );
    }

    /**
     * Get the validation message used when no tenant can be resolved.
     */
    protected function validationMessage(): string
    {
        return 'validation.exists';
    }
}
