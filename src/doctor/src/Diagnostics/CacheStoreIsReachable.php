<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Console\CacheTableCommand;
use Hypervel\Cache\DatabaseStore;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Console\Kernel as ConsoleKernel;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\DatabaseManager;
use Hypervel\Doctor\Contracts\Fixable;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\FixResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\Configured;
use Hypervel\Doctor\Support\EnvironmentConfiguration;
use Hypervel\Foundation\Application;
use Hypervel\Support\Env;
use Hypervel\Support\Str;
use RuntimeException;
use Throwable;

use function is_file;
use function is_writable;
use function sprintf;
use function str_replace;
use function trim;
use function uniqid;

final class CacheStoreIsReachable extends Diagnostic implements Fixable
{
    public string $name = 'Cache connects';

    public string $group = 'cache';

    public function __construct(
        private readonly Application $app,
        private readonly Repository $config,
        private readonly Configured $configured,
        private readonly EnvironmentConfiguration $environmentConfiguration,
        private readonly ConsoleKernel $artisan,
        private readonly CacheManager $cache,
        private readonly DatabaseManager $database,
        private readonly EnvironmentMode $mode,
    ) {
        parent::__construct();
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'not-configured' => 'The application does not have a default cache store configured.',
            'unreachable' => Message::make(
                summary: 'The application cannot reach the default cache store [{store}].',
                remediation: 'Check CACHE_STORE and the backing cache service configuration.',
                confirmation: 'Which cache store should the application use?',
            )->link(Link::docs('cache', 'configuration')),
            'reachable' => 'The application can reach the default cache store.',
            'disabled' => 'The null cache store intentionally does not retain values.',
            'switched' => 'The default cache store was switched to [{store}].',
            'switch-failed' => 'The default cache store could not be switched.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        $store = $this->configured->string('cache.default');

        if ($store === null) {
            return $this->skip('not-configured');
        }

        if ($store === 'null' || $this->configured->string("cache.stores.{$store}.driver") === 'null') {
            return $this->skip('disabled');
        }

        try {
            $this->probe($store);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            $result = $this->fail('unreachable', ['store' => $store])->withDetails($exception->getMessage());

            // Building the option list probes candidate stores, so production
            // failures skip the work the fixable(Local) scope would discard.
            if (! $this->mode->isProduction() && ($options = $this->fixOptions($store)) !== []) {
                $result->fixable(EnvironmentMode::Local)->fixOptions(
                    $options,
                    decline: sprintf('Keep %s (repair it manually)', Str::headline($store)),
                );
            }

            return $result;
        }

        return $this->pass('reachable');
    }

    /**
     * Fix the diagnostic by switching the application to the chosen store.
     */
    public function fix(DiagnosticResult $result, ?string $option = null): FixResult
    {
        /** @var string $option */
        $path = $this->app->environmentFilePath();

        if (! is_file($path) || ! is_writable($path)) {
            return $this->fixFailed('switch-failed')
                ->withDetails(sprintf('The application environment file [%s] could not be updated.', $path));
        }

        if ($option === 'database' && $this->cacheTableIsMissing()) {
            $failure = $this->createCacheTable();

            if ($failure !== null) {
                return $failure;
            }
        }

        try {
            $this->ensureDatabaseTablesExist($option);

            $this->probe($option);
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            return $this->fixFailed('switch-failed')
                ->withDetails($e->getMessage());
        }

        Env::writeVariable('CACHE_STORE', $option, $path, overwrite: true);

        if (($failure = $this->environmentConfiguration->refresh('cache.default', $option)) !== null) {
            return $this->fixFailed('switch-failed')->withDetails($failure);
        }

        return $this->fixed('switched', ['store' => $option]);
    }

    /**
     * Get the viable alternative stores for the fix, keyed by store name.
     *
     * A candidate must be configured, use a different driver than the failing
     * store, and survive a probe. The database store is also offered when its
     * connection works but both default tables are missing, since the fix
     * creates the tables before switching.
     *
     * @return array<string, string>
     */
    private function fixOptions(string $failing): array
    {
        $failingDriver = $this->configured->string(sprintf('cache.stores.%s.driver', $failing));

        $options = [];

        foreach (['file' => 'File', 'database' => 'Database', 'redis' => 'Redis'] as $store => $label) {
            $driver = $this->configured->string(sprintf('cache.stores.%s.driver', $store));

            if ($driver === null || $driver === $failingDriver) {
                continue;
            }

            $needsTables = $store === 'database' && $this->cacheTableIsMissing();

            try {
                $this->ensureDatabaseTablesExist($store);

                $this->probe($store);
            } catch (Throwable $exception) {
                if (Coroutine::causedByCancellation($exception)) {
                    throw $exception;
                }

                if (! $needsTables) {
                    continue;
                }
            }

            $options[$store] = $needsTables
                ? 'Database (creates cache tables and runs all pending migrations)'
                : $label;
        }

        return $options;
    }

    /**
     * Determine whether both tables in the default database cache layout are missing.
     */
    private function cacheTableIsMissing(): bool
    {
        try {
            $configuration = $this->configured->array('cache.stores.database');
            $defaultConnection = $this->database->getDefaultConnection();

            if ($configuration === null
                || ($configuration['driver'] ?? null) !== 'database'
                || ($configuration['table'] ?? null) !== CacheTableCommand::TABLE
                || ($configuration['lock_table'] ?? DatabaseStore::DEFAULT_LOCK_TABLE) !== DatabaseStore::DEFAULT_LOCK_TABLE
                || ($configuration['connection'] ?? $defaultConnection) !== $defaultConnection
                || (($configuration['lock_connection'] ?? null) ?: $defaultConnection) !== $defaultConnection) {
                return false;
            }

            $schema = $this->database->connection($defaultConnection)->getSchemaBuilder();

            return ! $schema->hasTable(CacheTableCommand::TABLE)
                && ! $schema->hasTable(DatabaseStore::DEFAULT_LOCK_TABLE);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return false;
        }
    }

    /**
     * Ensure a database candidate has both its data and lock tables.
     */
    private function ensureDatabaseTablesExist(string $store): void
    {
        $configuration = $this->config->array("cache.stores.{$store}");

        if ($configuration['driver'] !== 'database') {
            return;
        }

        $connection = $configuration['connection'] ?? null;
        $lockConnection = ($configuration['lock_connection'] ?? null) ?: $connection;
        $lockTable = $configuration['lock_table'] ?? DatabaseStore::DEFAULT_LOCK_TABLE;

        if (! $this->database->connection($connection)->getSchemaBuilder()->hasTable($configuration['table'])
            || ! $this->database->connection($lockConnection)->getSchemaBuilder()->hasTable($lockTable)) {
            throw new RuntimeException('The database cache requires both its data and lock tables. Repair the missing tables before selecting this store.');
        }
    }

    /**
     * Create the database store's cache and lock tables.
     */
    private function createCacheTable(): ?FixResult
    {
        foreach (['make:cache-table' => [], 'migrate' => ['--force' => true]] as $command => $parameters) {
            if ($this->artisan->call($command, $parameters) !== 0) {
                return $this->fixFailed('switch-failed')
                    ->withDetails(trim($this->artisan->output()));
            }
        }

        return null;
    }

    /**
     * Probe a cache store with a short-lived key.
     */
    private function probe(string $store): void
    {
        $repository = $this->cache->store($store);
        $key = $this->key();
        $failure = null;

        try {
            $repository->put($key, true, 10);

            if ($repository->get($key) !== true) {
                throw new RuntimeException('The cache store did not return the probe value.');
            }
        } catch (Throwable $exception) {
            $failure = $exception;
        } finally {
            try {
                $repository->forget($key);
            } catch (Throwable $exception) {
                $failure = Coroutine::preferCancellation($failure, $exception);
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Get a temporary cache key.
     */
    private function key(): string
    {
        return 'hypervel-doctor:' . str_replace('.', '', uniqid('', true));
    }
}
