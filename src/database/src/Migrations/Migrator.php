<?php

declare(strict_types=1);

namespace Hypervel\Database\Migrations;

use Closure;
use Hypervel\Console\OutputStyle;
use Hypervel\Console\View\Components\BulletList;
use Hypervel\Console\View\Components\Info;
use Hypervel\Console\View\Components\Task;
use Hypervel\Console\View\Components\TwoColumnDetail;
use Hypervel\Console\View\TaskResult;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Database\Events\MigrationEvent as MigrationEventContract;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\ConnectionResolverInterface as Resolver;
use Hypervel\Database\Events\MigrationEnded;
use Hypervel\Database\Events\MigrationFailed;
use Hypervel\Database\Events\MigrationsEnded;
use Hypervel\Database\Events\MigrationSkipped;
use Hypervel\Database\Events\MigrationsStarted;
use Hypervel\Database\Events\MigrationStarted;
use Hypervel\Database\Events\NoPendingMigrations;
use Hypervel\Database\Schema\Grammars\Grammar as SchemaGrammar;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\FailureReporter;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\Str;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;
use Throwable;
use WeakReference;

use function array_column;
use function array_key_exists;
use function array_map;
use function array_merge;
use function array_reverse;
use function array_slice;
use function array_unique;
use function array_values;
use function basename;
use function call_user_func;
use function class_exists;
use function count;
use function explode;
use function Hypervel\Filesystem\glob_quote;
use function implode;
use function in_array;
use function is_dir;
use function is_int;
use function is_null;
use function is_object;
use function method_exists;
use function microtime;
use function realpath;
use function round;
use function spl_object_id;
use function str_ends_with;
use function str_replace;

class Migrator
{
    use InteractsWithTime;

    protected const string STATE_CONTEXT_KEY_PREFIX = '__database.migrator.';

    /**
     * The custom connection resolver callback.
     *
     * @var null|(Closure(Resolver, ?string): Connection)
     */
    protected static ?Closure $connectionResolverCallback = null;

    /**
     * The name of the default connection.
     */
    protected ?string $connection {
        get => $this->currentState()?->connection;
        set {
            $this->state()->connection = $value;
        }
    }

    /**
     * The paths to all of the migration files.
     *
     * @var string[]
     */
    protected array $paths = [];

    /**
     * The paths that have already been required.
     *
     * @var array<string, null|Migration>
     */
    protected static array $requiredPathCache = [];

    /**
     * The output interface implementation.
     */
    protected ?OutputStyle $output {
        get => $this->currentState()?->output;
        set {
            $this->state()->output = $value;
        }
    }

    private ?MigratorState $nonCoroutineState = null;

    /**
     * The pending migrations to skip.
     *
     * @var list<string>
     */
    protected static array $withoutMigrations = [];

    /**
     * Create a new migrator instance.
     */
    public function __construct(
        protected MigrationRepositoryInterface $repository,
        protected Resolver $resolver,
        protected Filesystem $files,
    ) {
    }

    /**
     * Run the pending migrations at a given path.
     *
     * @param string|string[] $paths
     * @param array<string, mixed> $options
     * @return string[]
     */
    public function run(array|string $paths = [], array $options = []): array
    {
        // Once we grab all of the migration files for the path, we will compare them
        // against the migrations that have already been run for this package then
        // run each of the outstanding migrations against a database connection.
        $files = $this->getMigrationFiles($paths);

        $this->requireFiles($migrations = $this->pendingMigrations(
            $files,
            $this->repository->getRan()
        ));

        // Once we have all these migrations that are outstanding we are ready to run
        // we will go ahead and run them "up". This will execute each migration as
        // an operation against a database. Then we'll return this list of them.
        $this->runPending($migrations, $options);

        return $migrations;
    }

    /**
     * Get the migration files eligible to run, respecting registered exclusions.
     *
     * @param string[] $files
     * @param string[] $ran
     * @return string[]
     */
    public function getPendingMigrations(array $files, array $ran): array
    {
        return $this->pendingMigrations($files, $ran);
    }

    /**
     * Get the migration files that have not yet run.
     *
     * @param string[] $files
     * @param string[] $ran
     * @return string[]
     */
    protected function pendingMigrations(array $files, array $ran): array
    {
        $migrationsToSkip = $this->migrationsToSkip();

        return (new Collection($files))
            ->reject(
                fn ($file) => in_array($migrationName = $this->getMigrationName($file), $ran)
                || in_array($migrationName, $migrationsToSkip)
            )
            ->values()
            ->all();
    }

    /**
     * Get list of pending migrations to skip.
     *
     * @return list<string>
     */
    protected function migrationsToSkip(): array
    {
        return array_map($this->getMigrationName(...), self::$withoutMigrations);
    }

    /**
     * Run an array of migrations.
     *
     * @param string[] $migrations
     * @param array<string, mixed> $options
     */
    public function runPending(array $migrations, array $options = []): void
    {
        // First we will just make sure that there are any migrations to run. If there
        // aren't, we will just make a note of it to the developer so they're aware
        // that all of the migrations have been run against this database system.
        if ($migrations === []) {
            if ($this->hasMigrationEventListeners(NoPendingMigrations::class)) {
                $this->fireMigrationEvent(new NoPendingMigrations('up'));
            }

            $this->writeInfo('Nothing to migrate');

            return;
        }

        // Next, we will get the next batch number for the migrations so we can insert
        // correct batch number in the database migrations repository when we store
        // each migration's execution. We will also extract a few of the options.
        $batch = $this->repository->getNextBatchNumber();

        $pretend = $options['pretend'] ?? false;

        $step = $options['step'] ?? false;

        if ($this->hasMigrationEventListeners(MigrationsStarted::class)) {
            $this->fireMigrationEvent(new MigrationsStarted('up', $options));
        }

        $this->writeInfo('Running migrations.');

        // Once we have the array of migrations, we will spin through them and run the
        // migrations "up" so the changes are made to the databases. We'll then log
        // that the migration was run so we don't repeat it next time we execute.
        foreach ($migrations as $file) {
            $this->runUp($file, $batch, $pretend);

            if ($step) {
                ++$batch;
            }
        }

        if ($this->hasMigrationEventListeners(MigrationsEnded::class)) {
            $this->fireMigrationEvent(new MigrationsEnded('up', $options));
        }

        $this->output?->writeln('');
    }

    /**
     * Run "up" a migration instance.
     */
    protected function runUp(string $file, int $batch, bool $pretend): void
    {
        // First we will resolve a "real" instance of the migration class from this
        // migration file name. Once we have the instances we can run the actual
        // command such as "up" or "down", or we can just simulate the action.
        $migration = $this->resolvePath($file);

        $name = $this->getMigrationName($file);

        // A preview must skip the same migrations as a real run.
        $shouldRunMigration = $migration instanceof Migration
            ? $migration->shouldRun()
            : true;

        if (! $shouldRunMigration) {
            if (! $pretend && $this->hasMigrationEventListeners(MigrationSkipped::class)) {
                $this->fireMigrationEvent(new MigrationSkipped($name));
            }

            if (($output = $this->output) !== null) {
                (new Task($output))->render($name, static fn () => TaskResult::Skipped);
            }

            return;
        }

        if ($pretend) {
            $this->pretendToRun($migration, 'up');

            return;
        }

        $this->writeMigrationTask($name, fn () => $this->runMigration($migration, 'up', $name));

        // Once we have run a migrations class, we will log that it was run in this
        // repository so that we don't try to run it next time we do a migration
        // in the application. A migration repository keeps the migrate order.
        $this->repository->log($name, $batch);
    }

    /**
     * Rollback the last migration operation.
     *
     * The last batch is rolled back unless the options hold a positive integer `step`, for that many
     * migrations, or `batch`, for that batch number.
     *
     * @param string|string[] $paths
     * @param array<string, mixed> $options
     * @return string[]
     *
     * @throws InvalidArgumentException
     */
    public function rollback(array|string $paths = [], array $options = []): array
    {
        // We want to pull in the last batch of migrations that ran on the previous
        // migration operation. We'll then reverse those migrations and run each
        // of them "down" to reverse the last migration "operation" which ran.
        $migrations = $this->getMigrationsForRollback($options);

        if (count($migrations) === 0) {
            if ($this->hasMigrationEventListeners(NoPendingMigrations::class)) {
                $this->fireMigrationEvent(new NoPendingMigrations('down'));
            }

            $this->writeInfo('Nothing to rollback.');

            return [];
        }

        return tap($this->rollbackMigrations($migrations, $paths, $options), function () {
            $this->output?->writeln('');
        });
    }

    /**
     * Get the migrations for a rollback operation.
     *
     * @param array<string, mixed> $options
     * @return object{migration: string, batch: int|numeric-string}[]
     *
     * @throws InvalidArgumentException
     */
    protected function getMigrationsForRollback(array $options): array
    {
        $step = $this->rollbackLimit($options, 'step');
        $batch = $this->rollbackLimit($options, 'batch');

        if ($step !== null && $batch !== null) {
            throw new InvalidArgumentException('A rollback takes a step or a batch limit, not both.');
        }

        return match (true) {
            $step !== null => $this->repository->getMigrations($step),
            $batch !== null => $this->repository->getMigrationsByBatch($batch),
            default => $this->repository->getLast(),
        };
    }

    /**
     * Get a rollback limit when the options hold one.
     *
     * Only a missing key selects the default, so a bad limit can never roll back the last batch instead.
     *
     * @param array<string, mixed> $options
     * @return null|positive-int
     *
     * @throws InvalidArgumentException
     */
    private function rollbackLimit(array $options, string $name): ?int
    {
        if (! array_key_exists($name, $options)) {
            return null;
        }

        $limit = $options[$name];

        if (! is_int($limit) || $limit < 1) {
            throw new InvalidArgumentException("The rollback {$name} must be a positive integer.");
        }

        return $limit;
    }

    /**
     * Rollback the given migrations.
     *
     * @param object{migration: string}[] $migrations
     * @param string|string[] $paths
     * @param array<string, mixed> $options
     * @return list<string>
     */
    protected function rollbackMigrations(array $migrations, array|string $paths, array $options): array
    {
        $rolledBack = [];

        $this->requireFiles($files = $this->getMigrationFiles($paths));

        if ($this->hasMigrationEventListeners(MigrationsStarted::class)) {
            $this->fireMigrationEvent(new MigrationsStarted('down', $options));
        }

        $this->writeInfo('Rolling back migrations.');

        // Next we will run through all of the migrations and call the "down" method
        // which will reverse each migration in order. This getLast method on the
        // repository already returns these migration's names in reverse order.
        foreach ($migrations as $migration) {
            $migration = (object) $migration;

            if (! $file = Arr::get($files, $migration->migration)) {
                if (($output = $this->output) !== null) {
                    (new TwoColumnDetail($output))->render($migration->migration, '<fg=yellow;options=bold>Migration not found</>');
                }

                continue;
            }

            $rolledBack[] = $file;

            $this->runDown(
                $file,
                $migration,
                $options['pretend'] ?? false
            );
        }

        if ($this->hasMigrationEventListeners(MigrationsEnded::class)) {
            $this->fireMigrationEvent(new MigrationsEnded('down', $options));
        }

        return $rolledBack;
    }

    /**
     * Rolls all of the currently applied migrations back.
     *
     * @param string|string[] $paths
     * @return list<string>
     */
    public function reset(array|string $paths = [], bool $pretend = false): array
    {
        // Next, we will reverse the migration list so we can run them back in the
        // correct order for resetting this database. This will allow us to get
        // the database back into its "empty" state ready for the migrations.
        $migrations = array_reverse($this->repository->getRan());

        if ($migrations === []) {
            $this->writeInfo('Nothing to rollback.');

            return [];
        }

        return tap($this->resetMigrations($migrations, Arr::wrap($paths), $pretend), function () {
            $this->output?->writeln('');
        });
    }

    /**
     * Reset the given migrations.
     *
     * @param string[] $migrations
     * @param string[] $paths
     * @return list<string>
     */
    protected function resetMigrations(array $migrations, array $paths, bool $pretend = false): array
    {
        // Since the getRan method that retrieves the migration name just gives us the
        // migration name, we will format the names into objects with the name as a
        // property on the objects so that we can pass it to the rollback method.
        $migrations = (new Collection($migrations))->map(fn ($m) => (object) ['migration' => $m])->all();

        return $this->rollbackMigrations(
            $migrations,
            $paths,
            ['pretend' => $pretend]
        );
    }

    /**
     * Run "down" a migration instance.
     *
     * @param object{migration: string} $migration
     */
    protected function runDown(string $file, object $migration, bool $pretend): void
    {
        // First we will get the file name of the migration so we can resolve out an
        // instance of the migration. Once we get an instance we can either run a
        // pretend execution of the migration or we can run the real migration.
        $instance = $this->resolvePath($file);

        $name = $this->getMigrationName($file);

        if ($pretend) {
            $this->pretendToRun($instance, 'down');

            return;
        }

        $this->writeMigrationTask($name, fn () => $this->runMigration($instance, 'down', $name));

        // Once we have successfully run the migration "down" we will remove it from
        // the migration repository so it will be considered to have not been run
        // by the application then will be able to fire by any later operation.
        $this->repository->delete($migration);
    }

    /**
     * Run a migration inside a transaction if the database supports it.
     *
     * @param Migration $migration
     */
    protected function runMigration(object $migration, string $method, ?string $name = null): void
    {
        $connection = $this->resolveConnection(
            $migration->getConnection()
        );

        $callback = function () use ($connection, $migration, $method, $name) {
            if (method_exists($migration, $method)) {
                if ($this->hasMigrationEventListeners(MigrationStarted::class)) {
                    $this->fireMigrationEvent(new MigrationStarted($migration, $method, $name));
                }

                $startedAt = microtime(true);

                $this->runMethod($connection, $migration, $method);

                if ($this->hasMigrationEventListeners(MigrationEnded::class)) {
                    $duration = round((microtime(true) - $startedAt) * 1000, 2);

                    $this->fireMigrationEvent(new MigrationEnded($migration, $method, $name, $duration));
                }
            }
        };

        try {
            $this->getSchemaGrammar($connection)->supportsSchemaTransactions()
                && $migration->withinTransaction
                    ? $connection->transaction($callback)
                    : $callback();
        } catch (Throwable $exception) {
            if ($this->hasMigrationEventListeners(MigrationFailed::class)) {
                try {
                    $this->fireMigrationEvent(new MigrationFailed($migration, $method, $name, $exception));
                } catch (Throwable $listenerException) {
                    // Only cancellation takes precedence over the migration failure.
                    $exception = FailureReporter::preferCancellation($exception, $listenerException);
                }
            }

            throw $exception;
        }
    }

    /**
     * Pretend to run the migrations.
     *
     * @param Migration $migration
     */
    protected function pretendToRun(object $migration, string $method): void
    {
        if (($output = $this->output) !== null) {
            $name = $migration::class;
            $reflection = new ReflectionClass($migration);

            if ($reflection->isAnonymous()) {
                // @phpstan-ignore argument.type (anonymous migrations come from PHP files)
                $name = $this->getMigrationName($reflection->getFileName());
            }

            (new TwoColumnDetail($output))->render($name);
        }

        $queries = $this->getQueries($migration, $method);

        if (($output = $this->output) !== null) {
            (new BulletList($output))->render(array_column($queries, 'query'));
        }
    }

    /**
     * Get all of the queries that would be run for a migration.
     *
     * @param Migration $migration
     * @return list<array{query: string, bindings: array<array-key, mixed>, time: null|float, readWriteType: null|'read'|'write'}>
     */
    protected function getQueries(object $migration, string $method): array
    {
        // Now that we have the connections we can resolve it and pretend to run the
        // queries against the database returning the array of raw SQL statements
        // that would get fired against the database system for this migration.
        $db = $this->resolveConnection(
            $migration->getConnection()
        );

        return $db->pretend(function () use ($db, $migration, $method) {
            if (method_exists($migration, $method)) {
                $this->runMethod($db, $migration, $method);
            }
        });
    }

    /**
     * Run a migration method on the given connection.
     *
     * Sets the coroutine Context key so Schema/DB facade calls inside the
     * migration body resolve to the correct connection. This handles both
     * the migrator's --database override and per-migration $connection
     * properties. Context is the single source of truth for the scoped
     * default — no worker-global state is mutated.
     */
    protected function runMethod(Connection $connection, object $migration, string $method): void
    {
        $previousContext = CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY);

        try {
            CoroutineContext::set(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY, $connection->getNameWithReadWriteType());

            $migration->{$method}();
        } finally {
            if ($previousContext === null) {
                CoroutineContext::forget(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY);
            } else {
                CoroutineContext::set(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY, $previousContext);
            }
        }
    }

    /**
     * Resolve a migration instance from a file.
     */
    public function resolve(string $file): object
    {
        $class = $this->getMigrationClass($file);

        return new $class;
    }

    /**
     * Resolve a migration instance from a migration path.
     *
     * @return Migration
     */
    protected function resolvePath(string $path): object
    {
        $class = $this->getMigrationClass($this->getMigrationName($path));

        if (class_exists($class) && realpath($path) == (new ReflectionClass($class))->getFileName()) {
            // @phpstan-ignore return.type (a named migration file declares the class derived from its filename)
            return new $class;
        }

        $migration = static::$requiredPathCache[$path] ??= $this->files->getRequire($path);

        if (is_object($migration)) {
            return method_exists($migration, '__construct')
                ? $this->files->getRequire($path)
                : clone $migration;
        }

        // @phpstan-ignore return.type (a named migration file declares the class derived from its filename)
        return new $class;
    }

    /**
     * Determine if the migration at the given path should be skipped.
     */
    public function shouldSkip(string $path): bool
    {
        $migration = $this->resolvePath($path);

        return $migration instanceof Migration && ! $migration->shouldRun();
    }

    /**
     * Get the distinct connections declared by the migrations at the given paths.
     *
     * @param array<array-key, string>|string $paths
     * @return list<string>
     */
    public function getMigrationConnections(
        array|string $paths,
        ?string $defaultConnection = null,
    ): array {
        $defaultConnection = static::resolveMigrationConnectionName($defaultConnection);

        if ($defaultConnection === null || $defaultConnection === '') {
            throw new InvalidArgumentException('Migration connection name cannot be empty.');
        }

        return $this->usingConnection($defaultConnection, function () use ($paths, $defaultConnection): array {
            $connections = [$defaultConnection => $defaultConnection];

            foreach ($this->getMigrationFiles($paths) as $file) {
                $migration = $this->resolvePath($file);
                $connection = $migration->getConnection();
                $connection = static::resolveMigrationConnectionName(
                    $connection === null || $connection === '' ? $defaultConnection : $connection
                );

                $connections[$connection] = $connection;
            }

            return array_values($connections);
        });
    }

    /**
     * Generate a migration class name based on the migration file name.
     */
    protected function getMigrationClass(string $migrationName): string
    {
        return Str::studly(implode('_', array_slice(explode('_', $migrationName), 4)));
    }

    /**
     * Get all of the migration files in a given path.
     *
     * @param array<array-key, string>|string $paths
     * @return array<string, string>
     */
    public function getMigrationFiles(array|string $paths): array
    {
        return (new Collection($paths))
            ->flatMap(function (string $path) {
                if (str_ends_with($path, '.php')) {
                    return [$path];
                }

                $pattern = (is_dir($path) ? glob_quote($path) : $path) . '/*_*.php';
                $files = $this->files->glob($pattern);

                if ($files === false) {
                    throw new RuntimeException("Unable to read files matching [{$pattern}].");
                }

                return $files;
            })
            ->filter()
            ->values()
            ->keyBy(fn ($file) => $this->getMigrationName($file))
            ->sortBy(fn ($file, $key) => $key)
            ->all();
    }

    /**
     * Require in all the migration files in a given path.
     *
     * @param string[] $files
     */
    public function requireFiles(array $files): void
    {
        foreach ($files as $file) {
            $this->files->requireOnce($file);
        }
    }

    /**
     * Get the name of the migration.
     */
    public function getMigrationName(string $path): string
    {
        return str_replace('.php', '', basename($path));
    }

    /**
     * Register a custom migration path.
     *
     * Paths remain on the shared migrator and affect every subsequent run.
     */
    #[BootOnly(whenShared: true)]
    public function path(string $path): void
    {
        $this->paths = array_unique(array_merge($this->paths, [$path]));
    }

    /**
     * Get all of the custom migration paths.
     *
     * @return string[]
     */
    public function paths(): array
    {
        return $this->paths;
    }

    /**
     * Set the pending migrations to skip.
     *
     * The list persists in a static property for the worker lifetime and
     * applies to every subsequent migration run.
     *
     * @param list<string> $migrations
     */
    #[BootOrTestsOnly]
    public static function withoutMigrations(array $migrations): void
    {
        static::$withoutMigrations = $migrations;
    }

    /**
     * Get the default connection name.
     */
    public function getConnection(): ?string
    {
        return $this->connection;
    }

    /**
     * Resolve a connection name through the "migrations_connection" config key.
     *
     * Allows pooled connections (PgBouncer, pgdog, Neon, Supabase, etc.) to declare
     * an unpooled sibling that migration operations should route through. Session
     * state required by migrations — advisory locks, LOCK TABLE, temp tables — is
     * incompatible with transaction-pooling mode.
     *
     * The target must be terminal: it may omit migrations_connection or reference
     * itself, but it may not route migrations to another connection.
     *
     * When $name is null, falls back to the "effective default connection" —
     * the current coroutine's Context override first, then the configured
     * default (database.default). This mirrors DatabaseManager::getDefaultConnection()
     * so programmatic flows that wrap migrations in DB::usingConnection() or
     * DatabaseManager::setDefaultConnection() route through the scoped default.
     *
     * Defensively passes the name through when the container has no "config"
     * binding so unit tests that construct Migrator without a booted framework
     * still work.
     *
     * @return ($name is null ? null|string : string)
     *
     * @throws InvalidArgumentException
     */
    public static function resolveMigrationConnectionName(?string $name): ?string
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return $name;
        }

        $config = $container->make('config');

        if ($name === null) {
            $name = CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY)
                ?? $config->nullableString('database.default', null);
        }

        if ($name === null || $name === '') {
            throw new InvalidArgumentException('Migration connection name cannot be empty.');
        }

        $target = $config->string(
            "database.connections.{$name}.migrations_connection",
            $name,
        );

        if ($target === '') {
            throw new InvalidArgumentException(
                "The migrations_connection value for database connection [{$name}] cannot be empty."
            );
        }

        $terminalTarget = $config->string(
            "database.connections.{$target}.migrations_connection",
            $target,
        );

        if ($terminalTarget === '') {
            throw new InvalidArgumentException(
                "The migrations_connection value for database connection [{$target}] cannot be empty."
            );
        }

        if ($terminalTarget !== $target) {
            throw new InvalidArgumentException(
                "Database connection [{$name}] routes migrations to [{$target}], but [{$target}] routes migrations to [{$terminalTarget}]. Migration connections must resolve directly to a terminal connection."
            );
        }

        return $target;
    }

    /**
     * Execute the given callback using the given connection as the default connection.
     *
     * Snapshots the prior coroutine Context value and stored migrator connection
     * independently, then restores both directly in finally. The two values can
     * differ, so routing restoration through setConnection() would collapse them.
     *
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     * @return TReturn
     */
    public function usingConnection(?string $name, callable $callback): mixed
    {
        $previousStored = $this->connection;
        $previousContext = CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY);

        $this->setConnection($name);

        try {
            return $callback();
        } finally {
            $this->connection = $previousStored;
            $this->repository->setSource($previousStored);

            if ($previousContext === null) {
                CoroutineContext::forget(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY);
            } else {
                CoroutineContext::set(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY, $previousContext);
            }
        }
    }

    /**
     * Set the default connection name.
     *
     * Honors the target connection's "migrations_connection" config key. The
     * swapped name is propagated via coroutine Context (so Schema/DB facade
     * calls during migration resolve correctly), via the repository source
     * (so the migrations table lands on the same target), and via the stored
     * connection (so subsequent resolveConnection() calls use it). The migrator
     * and database repository keep this mutable state in the current coroutine.
     */
    public function setConnection(?string $name): void
    {
        $name = static::resolveMigrationConnectionName($name);

        if ($name === null) {
            CoroutineContext::forget(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY);
        } else {
            CoroutineContext::set(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY, $name);
        }

        $this->repository->setSource($name);

        $this->connection = $name;
    }

    /**
     * Resolve the database connection instance.
     *
     * Applies the "migrations_connection" swap so per-migration connection
     * overrides (via Migration::getConnection()) are also routed to the
     * unpooled sibling when the named connection opts in.
     */
    public function resolveConnection(?string $connection): Connection
    {
        $connection = static::resolveMigrationConnectionName(
            $connection === null || $connection === '' ? $this->connection : $connection
        );

        if (static::$connectionResolverCallback) {
            return call_user_func(
                static::$connectionResolverCallback,
                $this->resolver,
                $connection
            );
        }

        return $this->resolver->connection($connection);
    }

    /**
     * Set a connection resolver callback.
     *
     * The callback persists in a static property for the worker lifetime
     * and runs on every migration's connection resolution. It must return a
     * connection to the same database, such as another endpoint, because the
     * migration repository and migrate:fresh's wipe use the named connection.
     *
     * @param Closure(Resolver, ?string): Connection $callback
     */
    #[BootOnly]
    public static function resolveConnectionsUsing(Closure $callback): void
    {
        static::$connectionResolverCallback = $callback;
    }

    /**
     * Get the schema grammar out of a migration connection.
     */
    protected function getSchemaGrammar(Connection $connection): SchemaGrammar
    {
        if (is_null($grammar = $connection->getSchemaGrammar())) {
            $connection->useDefaultSchemaGrammar();

            $grammar = $connection->getSchemaGrammar();
        }

        // @phpstan-ignore return.type (a driver without a schema grammar fails on the return type)
        return $grammar;
    }

    /**
     * Get the migration repository instance.
     */
    public function getRepository(): MigrationRepositoryInterface
    {
        return $this->repository;
    }

    /**
     * Determine if the migration repository exists.
     */
    public function repositoryExists(): bool
    {
        return $this->repository->repositoryExists();
    }

    /**
     * Determine if any migrations have been run.
     */
    public function hasRunAnyMigrations(): bool
    {
        return $this->repositoryExists() && count($this->repository->getRan()) > 0;
    }

    /**
     * Delete the migration repository data store.
     */
    public function deleteRepository(): void
    {
        $this->repository->deleteRepository();
    }

    /**
     * Get the file system instance.
     */
    public function getFilesystem(): Filesystem
    {
        return $this->files;
    }

    /**
     * Get the output implementation used by the console.
     */
    public function getOutput(): ?OutputStyle
    {
        return $this->output;
    }

    /**
     * Set the output implementation that should be used by the console.
     *
     * @return $this
     */
    public function setOutput(OutputStyle $output): static
    {
        $this->output = $output;

        return $this;
    }

    /**
     * Get existing invocation state without allocating it.
     */
    private function currentState(): ?MigratorState
    {
        if (! Coroutine::inCoroutine()) {
            return $this->nonCoroutineState;
        }

        $state = CoroutineContext::get(self::STATE_CONTEXT_KEY_PREFIX . spl_object_id($this));

        // A released object's ID may be reused while its context entry survives.
        return $state?->owner->get() === $this ? $state : null;
    }

    /**
     * Get the current invocation's connection and output state.
     */
    private function state(): MigratorState
    {
        if (($state = $this->currentState()) !== null) {
            return $state;
        }

        $state = new MigratorState(WeakReference::create($this));

        if (Coroutine::inCoroutine()) {
            CoroutineContext::set(self::STATE_CONTEXT_KEY_PREFIX . spl_object_id($this), $state);
        } else {
            $this->nonCoroutineState = $state;
        }

        return $state;
    }

    private function writeInfo(string $message): void
    {
        if (($output = $this->output) !== null) {
            (new Info($output))->render($message);
        }
    }

    /**
     * Run the migration once, reporting start and finish separately in verbose mode.
     *
     * @param Closure(): void $task
     * @throws Throwable
     */
    protected function writeMigrationTask(string $name, Closure $task): void
    {
        $output = $this->output;
        if ($output === null) {
            $task();

            return;
        }

        if (! $output->isVerbose()) {
            (new Task($output))->render($name, $task);

            return;
        }

        $detail = new TwoColumnDetail($output);
        $detail->render($name, '<fg=yellow;options=bold>RUNNING</>');

        $startTime = microtime(true);

        $result = '<fg=red;options=bold>FAIL</>';

        try {
            $task();

            $result = '<fg=green;options=bold>DONE</>';
        } finally {
            $runTime = $this->runTimeForHumans($startTime);

            $detail->render($name, "<fg=gray>{$runTime}</> {$result}");
        }
    }

    /**
     * Determine whether the given migration event has listeners.
     */
    protected function hasMigrationEventListeners(string $event): bool
    {
        $container = Container::getInstance();

        return $container->bound(Dispatcher::class)
            && $container->make(Dispatcher::class)->hasListeners($event);
    }

    /**
     * Fire the given event for the migration.
     *
     * Fetches the dispatcher from the container each time to ensure Event::fake()
     * and other runtime swaps are respected (the Migrator may be constructed
     * before fakes are set up).
     */
    public function fireMigrationEvent(MigrationEventContract $event): void
    {
        $container = Container::getInstance();

        if ($container->bound(Dispatcher::class)) {
            $container->make(Dispatcher::class)->dispatch($event);
        }
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$connectionResolverCallback = null;
        static::$requiredPathCache = [];
        static::$withoutMigrations = [];
    }
}
