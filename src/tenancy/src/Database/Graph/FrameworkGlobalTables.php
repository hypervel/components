<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Graph;

use Hypervel\Contracts\Config\Repository;

use function array_fill_keys;
use function in_array;
use function is_array;
use function is_string;

class FrameworkGlobalTables
{
    /**
     * Stock framework infrastructure tables from the application skeleton.
     *
     * @var list<string>
     */
    protected const array STOCK_TABLES = [
        'cache',
        'cache_locks',
        'failed_jobs',
        'job_batch_deletions',
        'job_batch_results',
        'job_batches',
        'job_outbox',
        'jobs',
        'migrations',
        'password_reset_tokens',
        'rate_limits',
        'sessions',
    ];

    /**
     * Create the framework global-table resolver.
     */
    public function __construct(
        protected Repository $config,
    ) {
    }

    /**
     * Return default framework infrastructure tables for the default database connection.
     *
     * These are weak defaults: a matching table with a tenant_id column is still
     * classified as tenant-owned without error.
     *
     * @return array<string, true>
     */
    public function tables(): array
    {
        $tables = array_fill_keys(self::STOCK_TABLES, true);
        $default = $this->config->nullableString('database.default', null);

        $this->addTable($tables, $this->config->nullableString('database.migrations.table', null));

        foreach ($this->config->array('queue.connections', []) as $queue) {
            if (
                is_array($queue)
                && ($queue['driver'] ?? null) === 'database'
                && $this->matchesDefaultConnection($queue['connection'] ?? null, $default)
            ) {
                $this->addTable($tables, $queue['table'] ?? null);
            }
        }

        $failed = $this->config->nullableArray('queue.failed', null);
        if (
            is_array($failed)
            && in_array($failed['driver'] ?? null, ['database', 'database-uuids'], true)
            && $this->matchesDefaultConnection($failed['database'] ?? null, $default)
        ) {
            $this->addTable($tables, $failed['table'] ?? null);
        }

        $batching = $this->config->nullableArray('queue.batching', null);
        if (
            is_array($batching)
            && $this->matchesDefaultConnection($batching['database'] ?? null, $default)
        ) {
            $this->addTable($tables, $batching['table'] ?? null);
            $this->addTable($tables, $batching['results_table'] ?? null);
            $this->addTable($tables, $batching['deletions_table'] ?? null);
        }

        $outbox = $this->config->nullableArray('queue.outbox', null);
        if (
            is_array($outbox)
            && is_array($outbox['databases'] ?? null)
            && $default !== null
            && in_array($default, $outbox['databases'], true)
        ) {
            $this->addTable($tables, $outbox['table'] ?? null);
        }

        foreach ($this->config->array('cache.stores', []) as $store) {
            if (! is_array($store) || ($store['driver'] ?? null) !== 'database') {
                continue;
            }

            if ($this->matchesDefaultConnection($store['connection'] ?? null, $default)) {
                $this->addTable($tables, $store['table'] ?? null);
            }

            $lockConnection = is_string($store['lock_connection'] ?? null) && $store['lock_connection'] !== ''
                ? $store['lock_connection']
                : ($store['connection'] ?? null);

            if ($this->matchesDefaultConnection($lockConnection, $default)) {
                $this->addTable($tables, $store['lock_table'] ?? null);
            }
        }

        $session = $this->config->nullableArray('session', null);
        if (
            is_array($session)
            && ($session['driver'] ?? null) === 'database'
            && $this->matchesDefaultConnection($session['connection'] ?? null, $default)
        ) {
            $this->addTable($tables, $session['table'] ?? null);
        }

        foreach ($this->config->array('auth.passwords', []) as $broker) {
            if (
                is_array($broker)
                && ($broker['driver'] ?? null) === 'database'
                && $this->matchesDefaultConnection($broker['connection'] ?? null, $default)
            ) {
                $this->addTable($tables, $broker['table'] ?? null);
            }
        }

        foreach ($this->config->array('rate-limiter.stores', []) as $store) {
            if (
                is_array($store)
                && ($store['driver'] ?? null) === 'database'
                && $this->matchesDefaultConnection($store['connection'] ?? null, $default)
            ) {
                $this->addTable($tables, $store['table'] ?? null);
            }
        }

        return $tables;
    }

    /**
     * Add a non-empty configured table name to the result set.
     *
     * @param array<string, true> $tables
     */
    protected function addTable(array &$tables, mixed $table): void
    {
        if (is_string($table) && $table !== '') {
            $tables[$table] = true;
        }
    }

    /**
     * Determine whether a configured connection targets the default database connection.
     */
    protected function matchesDefaultConnection(
        mixed $configured,
        ?string $default,
    ): bool {
        if ($configured === null || $configured === '') {
            return true;
        }

        return $default !== null && $configured === $default;
    }
}
