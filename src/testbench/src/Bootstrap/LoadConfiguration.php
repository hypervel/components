<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Bootstrap;

use Hypervel\Contracts\Config\Repository as RepositoryContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\SQLiteDatabase;
use Hypervel\Foundation\Bootstrap\LoadConfiguration as BaseLoadConfiguration;
use Hypervel\Support\Collection;
use Hypervel\Testbench\Foundation\Env;

use function array_key_exists;
use function is_file;
use function is_string;

/**
 * @internal
 */
class LoadConfiguration extends BaseLoadConfiguration
{
    /**
     * Bootstrap the given application.
     */
    public function bootstrap(Application $app): void
    {
        parent::bootstrap($app);

        $config = $app->make('config');

        if ($config->nullableArray('database.connections.testing', null) === null) {
            $config->set('database.connections.testing', [
                'driver' => 'sqlite',
                'database' => ':memory:',
                // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (this default connection is configuration, set while configuration loads)
                'foreign_key_constraints' => (bool) Env::get('DB_FOREIGN_KEYS', false),
            ]);
        }

        $this->configureDefaultDatabaseConnection($config);
    }

    /**
     * Load the configuration items from all of the files.
     */
    protected function loadConfigurationFiles(Application $app, RepositoryContract $repository): void
    {
        $files = $this->extendsLoadedConfiguration(
            (new Collection($this->getConfigurationFiles($app)))
                ->map(fn (string $path, string $key): string => $this->resolveConfigurationFile($path, $key))
        );

        $base = $app->shouldMergeFrameworkConfiguration()
            ? $this->getBaseConfiguration()
            : [];

        $baseOnly = (new Collection($base))->diffKeys($files)->all();

        foreach ($baseOnly as $name => $config) {
            $repository->set($name, $config);
        }

        foreach ($files as $name => $path) {
            $base = $this->loadConfigurationFile($repository, $name, $path, $base);
        }

        // An unchanged base-only entry is already set; setting it again discards the nested
        // files loaded below it, as the foundation loader explains.
        foreach ($base as $name => $config) {
            if (! array_key_exists($name, $baseOnly) || $baseOnly[$name] !== $config) {
                $repository->set($name, $config);
            }
        }
    }

    /**
     * Resolve the configuration file.
     */
    protected function resolveConfigurationFile(string $path, string $key): string
    {
        return $path;
    }

    /**
     * Extend the loaded configuration.
     *
     * @param Collection<string, string> $configurations
     * @return Collection<string, string>
     */
    protected function extendsLoadedConfiguration(Collection $configurations): Collection
    {
        return $configurations;
    }

    /**
     * Configure the default database connection.
     */
    protected function configureDefaultDatabaseConnection(RepositoryContract $repository): void
    {
        if ($repository->nullableString('database.default', null) !== 'sqlite') {
            return;
        }

        $sqlite = $repository->nullableArray('database.connections.sqlite', null) ?? [];

        // A URL or a read or write record names its own destination, which the connection resolves.
        if (($sqlite['url'] ?? '') !== '' || isset($sqlite['read']) || isset($sqlite['write'])) {
            return;
        }

        $sqliteDatabase = $sqlite['database'] ?? null;

        if (! is_string($sqliteDatabase) || SQLiteDatabase::isInMemory($sqliteDatabase) || SQLiteDatabase::isUri($sqliteDatabase)) {
            return;
        }

        // A relative name would be looked up in the working directory, and a miss there would
        // quietly switch the tests to another connection.
        SQLiteDatabase::ensureAbsoluteFilename($sqliteDatabase, 'sqlite');

        if (! is_file($sqliteDatabase)) {
            $repository->set('database.default', 'testing');
            $this->rewriteQueueDatabaseConnection($repository, 'queue.batching.database');
            $this->rewriteQueueDatabaseConnection($repository, 'queue.failed.database');
        }
    }

    /**
     * Rewrite queue database settings when testbench swaps the default DB connection.
     */
    protected function rewriteQueueDatabaseConnection(RepositoryContract $repository, string $key): void
    {
        if ($repository->nullableString($key, null) === 'sqlite') {
            $repository->set($key, 'testing');
        }
    }
}
