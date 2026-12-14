<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Database\Console\Migrations\FreshCommand;
use Hypervel\Database\Console\Migrations\RefreshCommand;
use Hypervel\Database\Console\Migrations\ResetCommand;
use Hypervel\Database\Console\Migrations\RollbackCommand;
use Hypervel\Database\Console\WipeCommand;
use Hypervel\Support\Attributes\BootOnly;

/**
 * @method static void allowQueryDurationHandlersToRunAgain()
 * @method static string[] availableDrivers()
 * @method static never build(array<string, mixed> $config)
 * @method static \Hypervel\Database\Connection connection(\UnitEnum|string|null $name = null)
 * @method static string connectionDateFormat(\UnitEnum|string|null $name = null)
 * @method static never connectUsing(string $name, array<string, mixed> $config, bool $force = false)
 * @method static void disconnect(\UnitEnum|string|null $name = null)
 * @method static void extend(string $name, callable $resolver)
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static void forgetExtension(string $name)
 * @method static array<string, \Hypervel\Database\Connection> getConnections()
 * @method static string|null getDefaultConnection()
 * @method static \Hypervel\Database\Connection|null getHeldConnection(\UnitEnum|string|null $name = null)
 * @method static bool hasApplicableTransaction(\UnitEnum|string|null $name = null)
 * @method static bool hasMacro(string $name)
 * @method static void macro(string $name, callable|object $macro)
 * @method static mixed macroCall(string $method, array<array-key, mixed> $parameters)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static void purge(\UnitEnum|string|null $name = null)
 * @method static void purgeConnections()
 * @method static \Hypervel\Database\Connection reconnect(\UnitEnum|string|null $name = null)
 * @method static void releaseIdleConnections()
 * @method static \Hypervel\Database\DatabaseManager setApplication(\Hypervel\Contracts\Foundation\Application $app)
 * @method static void setDefaultConnection(\UnitEnum|string|null $name)
 * @method static void setReconnector(callable $reconnector)
 * @method static string[] supportedDrivers()
 * @method static TReturn usingConnection<TReturn>(\UnitEnum|string $name, (callable(): TReturn) $callback)
 * @method static void whenQueryingForLongerThan(\DateTimeInterface|\Carbon\CarbonInterval|int|float $threshold, callable $handler)
 * @method static void whenTransactionRunsLongerThan(\DateTimeInterface|\Carbon\CarbonInterval|int|float $threshold, (callable(\Hypervel\Database\Connection, \Hypervel\Database\Events\TransactionCommitted|\Hypervel\Database\Events\TransactionRolledBack, float): mixed) $handler)
 * @method static int affectingStatement(string $query, array<array-key, mixed> $bindings = [])
 * @method static void afterCommit(callable $callback)
 * @method static void afterCommitOrNow(callable $callback)
 * @method static void afterRollBack(callable $callback)
 * @method static \Hypervel\Database\Connection beforeExecuting(\Closure $callback)
 * @method static \Hypervel\Database\Connection beforeStartingTransaction(\Closure $callback)
 * @method static void beginTransaction()
 * @method static void clearBeforeExecutingCallbacks()
 * @method static void commit()
 * @method static \Generator<int, mixed> cursor(string $query, array<array-key, mixed> $bindings = [], bool $useReadPdo = true, array<array-key, mixed> $fetchUsing = [])
 * @method static int delete(string $query, array<array-key, mixed> $bindings = [])
 * @method static void disableQueryLog()
 * @method static void enableQueryLog()
 * @method static string escape(mixed $value, bool $binary = false)
 * @method static void flushQueryLog()
 * @method static void forgetRecordModificationState()
 * @method static ($option is null ? array<string, mixed> : mixed) getConfig(string|null $option = null)
 * @method static string getDatabaseName()
 * @method static string getDriverName()
 * @method static string getDriverTitle()
 * @method static int getErrorCount()
 * @method static \Hypervel\Contracts\Events\Dispatcher|null getEventDispatcher()
 * @method static string getLastCommitId()
 * @method static string|int getLastInsertId(string|null $sequence = null)
 * @method static string|null getName()
 * @method static string|null getNameWithReadWriteType()
 * @method static \Hypervel\Database\Query\Processors\Processor getPostProcessor()
 * @method static \Hypervel\Database\Query\Grammars\Grammar getQueryGrammar()
 * @method static array<int, array{query: string, bindings: array<array-key, mixed>, time: null|float, readWriteType: null|'read'|'write'}> getQueryLog()
 * @method static array<int, array{raw_query: string, time: null|float}> getRawQueryLog()
 * @method static \Closure|null getResolver(string $driver)
 * @method static \Hypervel\Database\Schema\Builder getSchemaBuilder()
 * @method static \Hypervel\Database\Schema\Grammars\Grammar|null getSchemaGrammar()
 * @method static \Hypervel\Database\Schema\SchemaState getSchemaState(\Hypervel\Filesystem\Filesystem|null $files = null, callable|null $processFactory = null)
 * @method static string getServerVersion()
 * @method static string getTablePrefix()
 * @method static \Hypervel\Database\DatabaseTransactionsManager|null getTransactionManager()
 * @method static string|null getWritableName()
 * @method static bool hasCommitId(string $value, int $wait = 0)
 * @method static bool hasModifiedRecords()
 * @method static bool hasPinnedSession()
 * @method static bool insert(string $query, array<array-key, mixed> $bindings = [])
 * @method static bool inTransaction()
 * @method static void listen((\Closure(\Hypervel\Database\Events\QueryExecuted): mixed) $callback)
 * @method static bool logging()
 * @method static void logQuery(string $query, array<array-key, mixed> $bindings, float|null $time = null)
 * @method static string mergeCommitIds(string[] $values)
 * @method static array<array-key, mixed> prepareBindings(array<array-key, mixed> $bindings)
 * @method static array<int, array{query: string, bindings: array<array-key, mixed>, time: null|float, readWriteType: null|'read'|'write'}> pretend((\Closure(\Hypervel\Database\Connection): mixed) $callback)
 * @method static bool pretending()
 * @method static \Hypervel\Database\Query\Builder query()
 * @method static \Hypervel\Contracts\Database\Query\Expression raw(string|int|float $value)
 * @method static void reconnectIfMissingConnection()
 * @method static void recordsHaveBeenModified(bool $value = true)
 * @method static void resetForPool()
 * @method static void resetTotalQueryDuration()
 * @method static void resolverFor(string $driver, \Closure $callback)
 * @method static void rollBack(int|null $toLevel = null)
 * @method static mixed scalar(string $query, array<array-key, mixed> $bindings = [], bool $useReadPdo = true)
 * @method static array<array-key, mixed> select(string $query, array<array-key, mixed> $bindings = [], bool $useReadPdo = true, array<array-key, mixed> $fetchUsing = [])
 * @method static array<array-key, mixed> selectFromWriteConnection(string $query, array<array-key, mixed> $bindings = [])
 * @method static mixed selectOne(string $query, array<array-key, mixed> $bindings = [], bool $useReadPdo = true)
 * @method static array<int, array<array-key, mixed>> selectResultSets(string $query, array<array-key, mixed> $bindings = [], bool $useReadPdo = true, array<array-key, mixed> $fetchUsing = [])
 * @method static \Hypervel\Database\Connection setDatabaseName(string $database)
 * @method static \Hypervel\Database\Connection setEventDispatcher(\Hypervel\Contracts\Events\Dispatcher $events)
 * @method static \Hypervel\Database\Connection setPostProcessor(\Hypervel\Database\Query\Processors\Processor $processor)
 * @method static \Hypervel\Database\Connection setQueryGrammar(\Hypervel\Database\Query\Grammars\Grammar $grammar)
 * @method static \Hypervel\Database\Connection setReadWriteType(string|null $readWriteType)
 * @method static \Hypervel\Database\Connection setRecordModificationState(bool $value)
 * @method static \Hypervel\Database\Connection setSchemaGrammar(\Hypervel\Database\Schema\Grammars\Grammar $grammar)
 * @method static \Hypervel\Database\Connection setTablePrefix(string $prefix)
 * @method static \Hypervel\Database\Connection setTransactionManager(\Hypervel\Database\DatabaseTransactionsManager $manager)
 * @method static bool statement(string $query, array<array-key, mixed> $bindings = [])
 * @method static bool supportsSkipLocked()
 * @method static \Hypervel\Database\Query\Builder table(\Closure|\Hypervel\Database\Query\Builder|\Hypervel\Database\Eloquent\Builder<*>|\Hypervel\Database\Eloquent\Relations\Relation<*, *, *>|\Hypervel\Contracts\Database\Query\Expression|\UnitEnum|string $table, string|null $as = null)
 * @method static int|null threadCount()
 * @method static float totalQueryDuration()
 * @method static TReturn transaction<TReturn>((\Closure(\Hypervel\Database\Connection): TReturn) $callback, int $attempts = 1)
 * @method static bool unprepared(string $query)
 * @method static void unsetEventDispatcher()
 * @method static void unsetTransactionManager()
 * @method static int update(string $query, array<array-key, mixed> $bindings = [])
 * @method static void useDefaultPostProcessor()
 * @method static void useDefaultQueryGrammar()
 * @method static void useDefaultSchemaGrammar()
 * @method static \Hypervel\Database\Connection useWriteConnectionWhenReading(bool $value = true)
 * @method static TReturn usingReadPdo<TReturn>((\Closure(\Hypervel\Database\Connection): TReturn) $callback)
 * @method static TReturn usingWritePdo<TReturn>((\Closure(\Hypervel\Database\Connection): TReturn) $callback)
 * @method static TReturn withoutAffectingStickiness<TReturn>((\Closure(\Hypervel\Database\Connection): TReturn) $callback)
 * @method static TReturn withoutPretending<TReturn>((\Closure(): TReturn) $callback)
 * @method static TReturn withoutTablePrefix<TReturn>((\Closure(\Hypervel\Database\Connection): TReturn) $callback)
 * @method static TReturn withPinnedSession<TReturn>((\Closure(): TReturn) $callback, bool $reconnect = true)
 * @method static void bindValues(\PDOStatement $statement, array<array-key, mixed> $bindings)
 * @method static void configureSessionUsing(\Hypervel\Database\SessionConfigurator $configurator)
 * @method static \PDO getPdo()
 * @method static \PDO|\Closure|null getRawPdo()
 * @method static \PDO|\Closure|null getRawReadPdo()
 * @method static \PDO getReadPdo()
 * @method static int maxBindings()
 * @method static \Hypervel\Database\PdoConnection setPdo(\PDO|\Closure|null $pdo)
 * @method static \Hypervel\Database\PdoConnection setReadPdo(\PDO|\Closure|null $pdo)
 * @method static \Hypervel\Database\PdoConnection setReadPdoConfig(array<string, mixed> $config)
 *
 * @see \Hypervel\Database\DatabaseManager
 *
 * @mixin \Hypervel\Database\ConnectionInterface
 */
class DB extends Facade
{
    /**
     * Indicate that destructive Artisan commands should be prohibited.
     *
     * Prohibits: db:wipe, migrate:fresh, migrate:refresh, migrate:reset, and migrate:rollback
     *
     * The prohibition flags persist in static command state for the worker
     * lifetime and affect every subsequent destructive database command.
     */
    #[BootOnly]
    public static function prohibitDestructiveCommands(bool $prohibit = true): void
    {
        FreshCommand::prohibit($prohibit);
        RefreshCommand::prohibit($prohibit);
        ResetCommand::prohibit($prohibit);
        RollbackCommand::prohibit($prohibit);
        WipeCommand::prohibit($prohibit);
    }

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'db';
    }

    /**
     * Get methods that should be excluded from the generated facade docblock.
     *
     * The connection mixin supplies transactionLevel()'s impurity metadata;
     * name-based exclusion preserves richer manager methods with the same name.
     *
     * @return array<int, string>
     */
    protected static function ignoredFacadeDocumenterMethods(): array
    {
        return ['transactionLevel'];
    }
}
