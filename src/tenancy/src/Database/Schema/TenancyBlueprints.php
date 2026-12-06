<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Schema;

use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\ForeignKeyDefinition;
use Hypervel\Database\Schema\IndexDefinition;

class TenancyBlueprints
{
    /**
     * Register tenancy schema macros.
     *
     * Keep column changes in sync with TenancyBlueprintMacros for PHPStan.
     */
    public static function register(): void
    {
        // Tenant lookups need an explicit index where foreign keys do not add one.
        // Restrict root deletion so removal runs through bounded purge batches.
        Blueprint::macro(
            'tenantUuid',
            function (bool $indexed = true): ForeignKeyDefinition {
                /** @var Blueprint $this */
                $this->foreignUuid('tenant_id');

                if ($indexed) {
                    $this->index('tenant_id');
                }

                return $this->foreign('tenant_id')
                    ->references('id')
                    ->on('tenants')
                    ->restrictOnDelete();
            },
        );

        Blueprint::macro(
            'tenantUnique',
            function (array|string $columns, ?string $name = null): IndexDefinition {
                /** @var Blueprint $this */
                return $this->unique(
                    ['tenant_id', ...(array) $columns],
                    $name,
                );
            },
        );

        // Referenced columns need a unique or primary index over exactly the same set.
        Blueprint::macro(
            'sameTenantForeign',
            function (
                string $table,
                string $localKey,
                string $referencedKey = 'id',
                ?string $name = null,
            ): ForeignKeyDefinition {
                /** @var Blueprint $this */
                $hasLocalKey = false;

                foreach ($this->getColumns() as $column) {
                    if ($column->get('name') === $localKey) {
                        $hasLocalKey = true;
                        break;
                    }
                }

                if (! $hasLocalKey && $this->creating()) {
                    $this->uuid($localKey);
                }

                return $this->foreign(
                    ['tenant_id', $localKey],
                    $name,
                )->references(['tenant_id', $referencedKey])
                    ->on($table);
            },
        );
    }
}
