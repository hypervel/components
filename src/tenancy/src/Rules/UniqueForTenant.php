<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Rules;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Validation\Rules\Unique;

class UniqueForTenant extends TenantPresenceRule
{
    /**
     * The underlying unique rule.
     */
    protected Unique $uniqueRule;

    /**
     * Create a new tenant-aware unique rule.
     */
    public function __construct(
        TenancyManager $tenancy,
        string $table,
        string $column = 'NULL',
        Tenant|string|null $tenant = null,
    ) {
        $this->uniqueRule = new Unique($table, $column);

        parent::__construct(
            $tenancy,
            $this->uniqueRule,
            $tenant,
        );
    }

    /**
     * Ignore the given ID during the unique check.
     */
    public function ignore(mixed $id, ?string $idColumn = null): static
    {
        $this->uniqueRule->ignore($id, $idColumn);

        return $this;
    }

    /**
     * Ignore the given model during the unique check.
     */
    public function ignoreModel(Model $model, ?string $idColumn = null): static
    {
        $this->uniqueRule->ignoreModel($model, $idColumn);

        return $this;
    }

    /**
     * Get the validation message used when no tenant can be resolved.
     */
    protected function validationMessage(): string
    {
        return 'validation.unique';
    }
}
