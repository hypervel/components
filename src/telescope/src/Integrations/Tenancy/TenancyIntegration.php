<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Integrations\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Migrations\MigrationTarget;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\TenancyManager;

class TenancyIntegration
{
    /**
     * Create the Telescope tenancy integration.
     */
    public function __construct(
        protected Application $app,
        protected Repository $config,
        protected TenancyManager $tenancy,
        protected TenantTablePolicyRegistrar $tablePolicies,
        private readonly MigrationTarget $migrationTarget,
    ) {
    }

    /**
     * Register Telescope's global tables and optional tenant entry tagging.
     */
    #[BootOnly]
    public function boot(): void
    {
        $this->app->booted(function (): void {
            $this->registerGlobalTables();
        });

        if (! $this->config->boolean('telescope.tenancy.tag_entries')) {
            return;
        }

        Telescope::tag(function (IncomingEntry $entry): array {
            $tenantKey = $this->tenancy->tenantKey();

            return $tenantKey === null ? [] : ['tenant:' . $tenantKey];
        });
    }

    /**
     * Register Telescope's monitoring tables as global when stored on the tenant database.
     */
    protected function registerGlobalTables(): void
    {
        if ($this->config->string('telescope.driver') !== 'database') {
            return;
        }

        $tenantConnection = ConnectionName::parse(
            $this->config->string('database.default'),
        )->base;
        $tenantMigrationBase = ConnectionName::parse(
            $this->migrationTarget->resolve($tenantConnection),
        )->base;
        $targetConnection = $this->config->nullableString('telescope.storage.database.connection', null);
        $effectiveTarget = ($targetConnection === null || $targetConnection === '')
            ? $tenantConnection
            : $targetConnection;
        $targetBase = ConnectionName::parse($effectiveTarget)->base;

        if ($targetBase !== $tenantConnection && $targetBase !== $tenantMigrationBase) {
            return;
        }

        $this->tablePolicies->registerGlobal(self::class, 'telescope_entries');
        $this->tablePolicies->registerGlobal(self::class, 'telescope_entries_tags');
        $this->tablePolicies->registerGlobal(self::class, 'telescope_monitoring');
    }
}
