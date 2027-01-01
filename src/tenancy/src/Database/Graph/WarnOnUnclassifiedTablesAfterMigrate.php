<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Graph;

use Hypervel\Console\View\Components\Warn;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Events\MigrationEnded;
use Hypervel\Database\Events\MigrationsEnded;
use Hypervel\Database\Events\MigrationsStarted;
use Hypervel\Database\Migrations\MigrationTarget;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Tenancy\Models\Tenant;

use function implode;

class WarnOnUnclassifiedTablesAfterMigrate
{
    protected const string RAN_UP_CONTEXT_KEY = '__tenancy.migrations.ran_up';

    /**
     * Create the post-migrate unclassified-table warning listener.
     */
    public function __construct(
        protected TenantTableGraph $graph,
        protected Repository $config,
        protected Migrator $migrator,
        private readonly MigrationTarget $migrationTarget,
    ) {
    }

    /**
     * Reset the batch state when an upward migration batch starts.
     */
    public function handleMigrationsStarted(MigrationsStarted $event): void
    {
        if ($event->method === 'up') {
            CoroutineContext::set(self::RAN_UP_CONTEXT_KEY, false);
        }
    }

    /**
     * Record that at least one upward migration actually executed in the batch.
     */
    public function handleMigrationEnded(MigrationEnded $event): void
    {
        if ($event->method === 'up') {
            CoroutineContext::set(self::RAN_UP_CONTEXT_KEY, true);
        }
    }

    /**
     * Warn when an upward migration batch on the tenant database leaves unclassified tables.
     */
    public function handleMigrationsEnded(MigrationsEnded $event): void
    {
        $ranUp = CoroutineContext::get(self::RAN_UP_CONTEXT_KEY, false);
        CoroutineContext::forget(self::RAN_UP_CONTEXT_KEY);

        if (
            $event->method !== 'up'
            || ($event->options['pretend'] ?? false)
            || ! $ranUp
        ) {
            return;
        }

        $output = $this->migrator->getOutput();

        if ($output === null || ! $this->migratingTenantConnection()) {
            return;
        }

        $unclassified = $this->graph->unclassifiedTables();

        if ($unclassified === []) {
            return;
        }

        $tables = implode(', ', $unclassified);

        (new Warn($output))->render(
            "Unclassified tables found: {$tables}. Add a tenant_id column (\$table->tenantUuid()) to each table or list it under schema.global_tables in config/tenancy.php, then run `php artisan tenancy:schema:check`.",
        );
    }

    /**
     * Determine whether the active migration batch targets the tenant database.
     */
    protected function migratingTenantConnection(): bool
    {
        /** @var class-string<Tenant> $tenantClass */
        $tenantClass = $this->config->string('tenancy.tenant_model');
        $tenant = new $tenantClass;

        $rawTenantConnection = $tenant->getConnectionName() ?? $this->config->string('database.default');
        $tenantConnection = $this->migrationTarget->resolve($rawTenantConnection);
        $batchConnection = $this->migrationTarget->resolve(
            $this->migrator->getConnection(),
        );
        $normalizedBatch = ConnectionName::withoutWriteType($batchConnection);

        return $normalizedBatch === ConnectionName::withoutWriteType($tenantConnection)
            || $normalizedBatch === ConnectionName::withoutWriteType($rawTenantConnection);
    }
}
