<?php

declare(strict_types=1);

namespace Hypervel\Database;

use Carbon\CarbonInterval;
use Closure;
use DateTimeInterface;
use Exception;
use Generator;
use Hypervel\Context\NonCopyableContext;
use Hypervel\Contracts\Database\Query\Expression as ExpressionContract;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Events\QueryFailed;
use Hypervel\Database\Events\TransactionBeginning;
use Hypervel\Database\Events\TransactionCommitted;
use Hypervel\Database\Events\TransactionCommitting;
use Hypervel\Database\Events\TransactionRolledBack;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Grammars\Grammar as QueryGrammar;
use Hypervel\Database\Query\Processors\Processor;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\Number;
use Hypervel\Support\Traits\Macroable;
use LogicException;
use RuntimeException;
use SensitiveParameter;
use Swoole\Coroutine\CanceledException;
use Throwable;
use UnitEnum;
use WeakMap;

use function array_first;
use function array_map;
use function array_shift;
use function call_user_func;
use function count;
use function hrtime;
use function Hypervel\Support\enum_value;
use function is_array;
use function is_bool;
use function is_callable;
use function is_float;
use function is_int;
use function is_null;
use function preg_match;
use function round;
use function sprintf;
use function str_contains;

abstract class Connection implements ConnectionInterface, NonCopyableContext
{
    use DetectsConcurrencyErrors;
    use DetectsLostConnections;
    use Concerns\ManagesTransactions;
    use InteractsWithTime;
    use Macroable;

    /**
     * The database connection configuration options for reading.
     *
     * @var array<string, mixed>
     */
    protected array $readConnectionConfig = [];

    /**
     * The name of the connected database.
     */
    protected string $database;

    /**
     * The configured database name.
     */
    protected string $configuredDatabase;

    /**
     * The table prefix for the connection.
     */
    protected string $tablePrefix = '';

    /**
     * The configured table prefix.
     */
    protected string $configuredTablePrefix = '';

    /**
     * The database connection configuration options.
     *
     * @var array<string, mixed>
     */
    protected array $config = [];

    /**
     * The reconnector instance for the connection.
     *
     * @var null|(callable(Connection): mixed)
     */
    protected mixed $reconnector = null;

    /**
     * Indicates if the connection is reconnecting after a lost connection.
     */
    protected bool $reconnecting = false;

    /**
     * The owner notified when the current driver resources are forgotten.
     */
    protected ?Closure $resourceReleaser = null;

    /**
     * The query grammar implementation.
     *
     * Null only once the connection's lease has ended. Read it through getQueryGrammar().
     */
    protected ?QueryGrammar $queryGrammar = null;

    /**
     * The schema grammar implementation.
     */
    protected ?Schema\Grammars\Grammar $schemaGrammar = null;

    /**
     * The query post processor implementation.
     */
    protected Processor $postProcessor;

    /**
     * The event dispatcher instance.
     */
    protected ?Dispatcher $events = null;

    /**
     * The number of active transactions.
     */
    protected int $transactions = 0;

    /**
     * The depth of the active foreign key constraint suppression scope.
     */
    protected int $foreignKeyConstraintSuppressionDepth = 0;

    /**
     * The number of operations retaining the current physical session.
     */
    protected int $sessionPinDepth = 0;

    /**
     * Whether a pinned operation permits replacing a lost session.
     */
    protected bool $reconnectAllowed = true;

    /**
     * The transaction manager instance.
     */
    protected ?DatabaseTransactionsManager $transactionsManager = null;

    public const string READ_WRITE_TYPE_CONFIG_KEY = 'read_write_type';

    /**
     * Indicates if changes have been made to the database.
     */
    protected bool $recordsModified = false;

    /**
     * Earlier writes still own their physical writer while sticky reads are suspended.
     */
    private bool $recordsModifiedBeforeReadPdo = false;

    /**
     * Indicates if the connection should use the write connection when reading.
     */
    protected bool $readOnWriteConnection = false;

    /**
     * Whether this logical connection was resolved with an explicit ::write suffix.
     */
    private bool $writeConnectionOnly = false;

    /**
     * The configured read / write type for derived single-role connections.
     *
     * @var null|'read'|'write'
     */
    protected ?string $readWriteType = null;

    /**
     * The last retrieved read / write type.
     *
     * @var null|'read'|'write'
     */
    protected ?string $latestReadWriteTypeRetrieved = null;

    /**
     * All of the queries run against the connection.
     *
     * @var list<array{query: string, bindings: array<array-key, mixed>, time: null|float, readWriteType: null|'read'|'write'}>
     */
    protected array $queryLog = [];

    /**
     * Indicates whether queries are being logged.
     */
    protected bool $loggingQueries = false;

    /**
     * The duration of all executed queries in milliseconds.
     */
    protected float $totalQueryDuration = 0.0;

    /**
     * All of the registered query duration handlers.
     *
     * @var array{threshold: float|int, handler: callable, has_run: bool}[]
     */
    protected array $queryDurationHandlers = [];

    /**
     * All of the registered transaction duration handlers, keyed in registration order.
     *
     * @var array<int, array{threshold: float|int, handler: callable}>
     */
    protected array $transactionDurationHandlers = [];

    /**
     * The key of the next transaction duration handler.
     *
     * Keys keep increasing across pool resets, so a handler registered after a reset
     * cannot be mistaken for one registered before a transaction began.
     */
    protected int $nextTransactionDurationHandlerKey = 0;

    /**
     * The timing of the running outermost transaction.
     */
    protected ?TransactionTiming $timedTransaction = null;

    /**
     * The timing handed to the completion event being fired.
     */
    protected ?TransactionTiming $completedTransaction = null;

    /**
     * The outermost transaction that owned each query or transaction event.
     *
     * @var null|WeakMap<QueryExecuted|TransactionBeginning|TransactionCommitted|TransactionRolledBack, TransactionTiming>
     */
    protected ?WeakMap $transactionTimings = null;

    /**
     * Indicates if the connection is in a "dry run".
     */
    protected bool $pretending = false;

    /**
     * All of the callbacks that should be invoked before a transaction is started.
     *
     * @var Closure[]
     */
    protected array $beforeStartingTransaction = [];

    /**
     * All of the callbacks that should be invoked before a query is executed.
     *
     * @var Closure[]
     */
    protected array $beforeExecutingCallbacks = [];

    /**
     * The number of SQL execution errors on this connection.
     *
     * Used by connection pooling to detect and remove stale connections.
     */
    protected int $errorCount = 0;

    /**
     * The connection resolvers.
     *
     * @var array<string, Closure>
     */
    protected static array $resolvers = [];

    /**
     * Create a new database connection instance.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(string $database = '', string $tablePrefix = '', #[SensitiveParameter] array $config = [])
    {
        // First we will setup the default properties. We keep track of the DB
        // name we are connected to since it is needed when some reflective
        // type commands are run such as checking whether a table exists.
        $this->database = $database;
        $this->configuredDatabase = $database;

        $this->tablePrefix = $tablePrefix;
        $this->configuredTablePrefix = $tablePrefix;

        $this->config = $config;

        // A leased connection is built from its holder's config, where the flag is
        // already a boolean. Writing it again would copy the whole array.
        if (! is_bool($config['mask_bindings_in_exception_messages'] ?? null)) {
            $this->config['mask_bindings_in_exception_messages'] = (bool) ($config['mask_bindings_in_exception_messages'] ?? false);
        }

        $this->readWriteType = $config[self::READ_WRITE_TYPE_CONFIG_KEY] ?? null;

        // We need to initialize a query grammar and the query post processors
        // which are both very important parts of the database abstractions
        // so we initialize these to their default values while starting.
        $this->useDefaultQueryGrammar();

        $this->useDefaultPostProcessor();
    }

    /**
     * Set the query grammar to the default implementation.
     */
    public function useDefaultQueryGrammar(): void
    {
        $this->queryGrammar = $this->getDefaultQueryGrammar();
    }

    /**
     * Get the default query grammar instance.
     */
    protected function getDefaultQueryGrammar(): QueryGrammar
    {
        return new QueryGrammar($this);
    }

    /**
     * Set the schema grammar to the default implementation.
     */
    public function useDefaultSchemaGrammar(): void
    {
        $this->schemaGrammar = $this->getDefaultSchemaGrammar();
    }

    /**
     * Get the default schema grammar instance.
     */
    protected function getDefaultSchemaGrammar(): ?Schema\Grammars\Grammar
    {
        return null;
    }

    /**
     * Set the query post processor to the default implementation.
     */
    public function useDefaultPostProcessor(): void
    {
        $this->postProcessor = $this->getDefaultPostProcessor();
    }

    /**
     * Get the default post processor instance.
     */
    protected function getDefaultPostProcessor(): Processor
    {
        // Unlike Laravel, every connection shares one processor. Processors hold no
        // state, and a pooled worker builds a logical connection for each borrower.
        static $processor = new Processor;

        return $processor;
    }

    /**
     * Get a schema builder instance for the connection.
     */
    public function getSchemaBuilder(): SchemaBuilder
    {
        if (is_null($this->schemaGrammar)) {
            $this->useDefaultSchemaGrammar();
        }

        return new SchemaBuilder($this);
    }

    /**
     * Get the schema state for the connection.
     *
     * @throws RuntimeException
     */
    public function getSchemaState(?Filesystem $files = null, ?callable $processFactory = null): Schema\SchemaState
    {
        throw new RuntimeException('This database driver does not support schema state.');
    }

    /**
     * Begin a fluent query against a database table.
     */
    public function table(Closure|QueryBuilder|EloquentBuilder|Relation|ExpressionContract|UnitEnum|string $table, ?string $as = null): QueryBuilder
    {
        if ($table instanceof UnitEnum) {
            $table = (string) enum_value($table);
        }

        return $this->query()->from($table, $as);
    }

    /**
     * Get a new query builder instance.
     */
    public function query(): QueryBuilder
    {
        return new QueryBuilder(
            $this,
            $this->getQueryGrammar(),
            $this->getPostProcessor()
        );
    }

    /**
     * Run a select statement and return a single result.
     */
    public function selectOne(string $query, array $bindings = [], bool $useReadPdo = true): mixed
    {
        $records = $this->select($query, $bindings, $useReadPdo);

        return array_shift($records);
    }

    /**
     * Run a select statement and return the first column of the first row.
     *
     * @throws MultipleColumnsSelectedException
     */
    public function scalar(string $query, array $bindings = [], bool $useReadPdo = true): mixed
    {
        $record = $this->selectOne($query, $bindings, $useReadPdo);

        if (is_null($record)) {
            return null;
        }

        $record = (array) $record;

        if (count($record) > 1) {
            throw new MultipleColumnsSelectedException;
        }

        return array_first($record);
    }

    /**
     * Run a select statement against the database.
     */
    public function selectFromWriteConnection(string $query, array $bindings = []): array
    {
        return $this->select($query, $bindings, false);
    }

    /**
     * Run a select statement against the database.
     */
    abstract public function select(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array;

    /**
     * Run a select statement against the database and return all of the result sets.
     *
     * @param array<array-key, mixed> $bindings
     * @param array<array-key, mixed> $fetchUsing
     * @return list<array<array-key, mixed>>
     */
    public function selectResultSets(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array
    {
        throw new LogicException(sprintf(
            'Database driver [%s] does not support multiple result sets.',
            $this->getDriverName(),
        ));
    }

    /**
     * Run a select statement against the database and return a generator.
     */
    abstract public function cursor(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): Generator;

    /**
     * Run an insert statement against the database.
     */
    public function insert(string $query, array $bindings = []): bool
    {
        return $this->statement($query, $bindings);
    }

    /**
     * Get the last insert ID.
     */
    public function getLastInsertId(?string $sequence = null): int|string
    {
        throw new LogicException(sprintf(
            'Database driver [%s] does not support retrieving last insert IDs.',
            $this->getDriverName(),
        ));
    }

    /**
     * Run an update statement against the database.
     */
    public function update(string $query, array $bindings = []): int
    {
        return $this->affectingStatement($query, $bindings);
    }

    /**
     * Run a delete statement against the database.
     */
    public function delete(string $query, array $bindings = []): int
    {
        return $this->affectingStatement($query, $bindings);
    }

    /**
     * Execute an SQL statement and return the boolean result.
     */
    abstract public function statement(string $query, array $bindings = []): bool;

    /**
     * Run an SQL statement and get the number of rows affected.
     */
    abstract public function affectingStatement(string $query, array $bindings = []): int;

    /**
     * Run a raw, unprepared query against the connection.
     */
    abstract public function unprepared(string $query): bool;

    /**
     * Get the number of open connections for the database.
     */
    public function threadCount(): ?int
    {
        $query = $this->getQueryGrammar()->compileThreadCount();

        return $query ? (int) $this->scalar($query) : null;
    }

    /**
     * Execute the given callback in "dry run" mode.
     */
    public function pretend(Closure $callback): array
    {
        // Unlike Laravel, preserve prior pretend state and the outer preview log across nested calls.
        $previousPretending = $this->pretending;
        $outerQueryLog = $previousPretending ? $this->queryLog : null;

        try {
            return $this->withFreshQueryLog(function () use ($callback) {
                $this->pretending = true;

                // Basically to make the database connection "pretend", we will just return
                // the default values for all the query methods, then we will return an
                // array of queries that were "executed" within the Closure callback.
                $callback($this);

                return $this->queryLog;
            });
        } finally {
            $this->pretending = $previousPretending;

            if ($outerQueryLog !== null) {
                $this->queryLog = $outerQueryLog;
            }
        }
    }

    /**
     * Execute the given callback without "pretending".
     *
     * @template TReturn
     *
     * @param Closure(): TReturn $callback
     * @return TReturn
     */
    public function withoutPretending(Closure $callback): mixed
    {
        if (! $this->pretending) {
            return $callback();
        }

        $this->pretending = false;

        try {
            return $callback();
        } finally {
            $this->pretending = true;
        }
    }

    /**
     * Execute the given callback in "dry run" mode.
     *
     * @param Closure(): list<array{query: string, bindings: array<array-key, mixed>, time: null|float, readWriteType: null|'read'|'write'}> $callback
     * @return list<array{query: string, bindings: array<array-key, mixed>, time: null|float, readWriteType: null|'read'|'write'}>
     */
    protected function withFreshQueryLog(Closure $callback): array
    {
        $loggingQueries = $this->loggingQueries;

        // First we will back up the value of the logging queries property and then
        // we'll be ready to run callbacks. This query log will also get cleared
        // so we will have a new log of all the queries that are executed now.
        $this->enableQueryLog();

        $this->queryLog = [];

        // Now we'll execute this callback and capture the result. Once it has been
        // executed we will restore the value of query logging and give back the
        // value of the callback so the original callers can have the results.
        try {
            return $callback();
        } finally {
            $this->loggingQueries = $loggingQueries;
        }
    }

    /**
     * Prepare the query bindings for execution.
     */
    public function prepareBindings(array $bindings): array
    {
        foreach ($bindings as $key => $value) {
            // We need to transform all instances of DateTimeInterface into the actual
            // date string. Each query grammar maintains its own date string format
            // so we'll just ask the grammar for the format to get from the date.
            // Unlike Laravel, the grammar is only asked when a date is bound.
            if ($value instanceof DateTimeInterface) {
                $bindings[$key] = $value->format($format ??= $this->getQueryGrammar()->getDateFormat());
            } elseif (is_bool($value)) {
                $bindings[$key] = (int) $value;
            }
        }

        return $bindings;
    }

    /**
     * Run a SQL statement and log its execution context.
     *
     * @param array<array-key, mixed> $bindings
     *
     * @throws CanceledException
     * @throws QueryException
     */
    protected function run(string $query, array $bindings, Closure $callback): mixed
    {
        ++$this->sessionPinDepth;

        try {
            foreach ($this->beforeExecutingCallbacks as $beforeExecutingCallback) {
                $beforeExecutingCallback($query, $bindings, $this);
            }

            $start = hrtime(true) / 1e9;

            // Here we will run this query. If an exception occurs we'll determine if it was
            // caused by a connection that has been lost. If that is the cause, we'll try
            // to re-establish connection and re-run the query with a fresh connection.
            try {
                if (! $this->hasDriverResources()) {
                    $this->reconnectForQuery($query, $bindings);
                }

                try {
                    $result = $this->runQueryCallback($query, $bindings, $callback);
                } catch (QueryException $e) {
                    $result = $this->handleQueryException(
                        $e,
                        $query,
                        $bindings,
                        $callback
                    );
                }
            } catch (Throwable $exception) {
                $this->dispatchQueryFailed($query, $bindings, $start, $exception);

                throw $exception;
            }

            // Once we have run the query we will calculate the time that it took to run and
            // then log the query, bindings, and execution time so we will report them on
            // the event that the developer needs them. We'll log time in milliseconds.
            $this->logQuery(
                $query,
                $bindings,
                $this->getElapsedTime($start)
            );

            return $result;
        } finally {
            --$this->sessionPinDepth;
        }
    }

    /**
     * Run a streaming SQL statement and log only its complete execution.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param array<array-key, mixed> $bindings
     * @param Closure(string, array<array-key, mixed>): iterable<TKey, TValue> $callback
     * @return Generator<TKey, TValue>
     *
     * @throws CanceledException
     * @throws QueryException
     * @throws StreamClosedException
     */
    protected function runStreaming(string $query, array $bindings, Closure $callback): Generator
    {
        ++$this->sessionPinDepth;

        try {
            foreach ($this->beforeExecutingCallbacks as $beforeExecutingCallback) {
                $beforeExecutingCallback($query, $bindings, $this);
            }

            $start = hrtime(true) / 1e9;
            $hasYielded = false;

            $execute = function (string $query, array $bindings) use ($callback, &$hasYielded): Generator {
                try {
                    foreach ($callback($query, $bindings) as $key => $value) {
                        $readWriteType = $this->latestReadWriteTypeRetrieved;
                        $hasYielded = true;

                        try {
                            yield $key => $value;
                        } finally {
                            // A consumer may run another query while this operation is suspended.
                            $this->latestReadWriteTypeRetrieved = $readWriteType;
                        }
                    }
                } catch (StreamClosedException $exception) {
                    throw $exception;
                } catch (Exception $exception) {
                    if (Coroutine::causedByCancellation($exception)) {
                        throw $exception;
                    }

                    ++$this->errorCount;

                    throw $this->newQueryException($query, $bindings, $exception);
                }
            };

            try {
                if (! $this->hasDriverResources()) {
                    $this->reconnectForQuery($query, $bindings);
                }

                try {
                    yield from $execute($query, $bindings);
                } catch (QueryException $exception) {
                    if ($hasYielded) {
                        throw $exception;
                    }

                    yield from $this->handleQueryException($exception, $query, $bindings, $execute);
                }
            } catch (StreamClosedException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                $this->dispatchQueryFailed($query, $bindings, $start, $exception);

                throw $exception;
            }

            $this->logQuery($query, $bindings, $this->getElapsedTime($start));
        } finally {
            --$this->sessionPinDepth;
        }
    }

    /**
     * Dispatch the query failed event, unless the query was canceled.
     *
     * @param array<array-key, mixed> $bindings
     */
    protected function dispatchQueryFailed(string $query, array $bindings, float $start, Throwable $exception): void
    {
        if (Coroutine::causedByCancellation($exception)) {
            return;
        }

        $events = $this->events;

        if ($events?->hasListeners(QueryFailed::class)) {
            $events->dispatch(new QueryFailed(
                $query,
                $bindings,
                $this->getElapsedTime($start),
                $this,
                $exception,
                $this->latestReadWriteTypeUsed(),
            ));
        }
    }

    /**
     * Run a SQL statement.
     *
     * @param array<array-key, mixed> $bindings
     *
     * @throws CanceledException
     * @throws QueryException
     */
    protected function runQueryCallback(string $query, array $bindings, Closure $callback): mixed
    {
        // To execute the statement, we'll simply call the callback, which will actually
        // run the SQL against the database connection. Then we can calculate the time it
        // took to execute and log the query SQL, bindings and time in our memory.
        try {
            return $callback($query, $bindings);
        }

        // If an exception occurs when attempting to run a query, we'll format the error
        // message to include the SQL and, unless masked, its bindings. This provides
        // more context for the developer than just the database's original error.
        catch (Exception $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            ++$this->errorCount;

            throw $this->newQueryException($query, $bindings, $e);
        }
    }

    /**
     * Create an exception containing the query and connection context.
     *
     * @param array<array-key, mixed> $bindings
     */
    protected function newQueryException(string $query, array $bindings, Exception $previous): QueryException
    {
        $exceptionType = $this->isUniqueConstraintError($previous)
            ? UniqueConstraintViolationException::class
            : QueryException::class;

        $queryException = new $exceptionType(
            $this->getNameWithReadWriteType(),
            $query,
            $this->prepareBindings($bindings),
            $previous,
            $this->getConnectionDetails(),
            $this->latestReadWriteTypeUsed(),
            $this->getConfig('mask_bindings_in_exception_messages'),
        );

        if ($queryException instanceof UniqueConstraintViolationException) {
            ['index' => $index, 'columns' => $columns] = $this->parseUniqueConstraintViolation($previous);

            $queryException->setIndex($index)->setColumns($columns);
        }

        return $queryException;
    }

    /**
     * Determine if the given database exception was caused by a unique constraint violation.
     */
    protected function isUniqueConstraintError(Exception $exception): bool
    {
        return false;
    }

    /**
     * Determine if the given exception was thrown by the database driver.
     */
    protected function isDriverError(Exception $exception): bool
    {
        return false;
    }

    /**
     * Extract the index and columns that caused a unique constraint violation.
     *
     * @return array{index: null|string, columns: list<string>}
     */
    protected function parseUniqueConstraintViolation(Exception $exception): array
    {
        return ['index' => null, 'columns' => []];
    }

    /**
     * Log a query in the connection's query log.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function logQuery(string $query, array $bindings, ?float $time = null): void
    {
        $this->totalQueryDuration += $time ?? 0.0;

        $events = $this->events;
        $hasQueryExecutedListeners = $events?->hasListeners(QueryExecuted::class) ?? false;

        if (! $hasQueryExecutedListeners && $this->queryDurationHandlers === [] && ! $this->loggingQueries) {
            return;
        }

        $readWriteType = $this->latestReadWriteTypeUsed();

        if ($hasQueryExecutedListeners || $this->queryDurationHandlers !== []) {
            $event = new QueryExecuted($query, $bindings, $time, $this, $readWriteType, $this->pretending);
            $event->transactionLevel = $this->transactions;

            if ($hasQueryExecutedListeners && $events !== null) {
                if ($this->timedTransaction !== null) {
                    $this->transactionTimings ??= new WeakMap;
                    $this->transactionTimings[$event] = $this->timedTransaction;
                }

                $events->dispatch($event);
            }

            $handlers = [];

            foreach ($this->queryDurationHandlers as $key => $config) {
                if (! $config['has_run'] && $this->totalQueryDuration() > $config['threshold']) {
                    $this->queryDurationHandlers[$key]['has_run'] = true;
                    $handlers[] = $config['handler'];
                }
            }

            foreach ($handlers as $handler) {
                $handler($this, $event);
            }
        }

        $query = $this->pretending === true
            ? $this->getQueryGrammar()->substituteBindingsIntoRawSql($query, $this->prepareBindings($bindings))
            : $query;

        if ($this->loggingQueries) {
            $this->queryLog[] = ['query' => $query, 'bindings' => $bindings, 'time' => $time, 'readWriteType' => $readWriteType];
        }
    }

    /**
     * Get the elapsed time in milliseconds since a given starting point.
     */
    protected function getElapsedTime(float $start): float
    {
        return round((hrtime(true) / 1e9 - $start) * 1000, 2);
    }

    /**
     * Register a callback to be invoked when the connection queries for longer than a given amount of time.
     */
    public function whenQueryingForLongerThan(DateTimeInterface|CarbonInterval|float|int $threshold, callable $handler): void
    {
        $threshold = $threshold instanceof DateTimeInterface
            ? $this->secondsUntil($threshold) * 1000
            : $threshold;

        $threshold = $threshold instanceof CarbonInterval
            ? $threshold->totalMilliseconds
            : $threshold;

        $this->queryDurationHandlers[] = [
            'threshold' => $threshold,
            'handler' => $handler,
            'has_run' => false,
        ];
    }

    /**
     * Allow all the query duration handlers to run again, even if they have already run.
     */
    public function allowQueryDurationHandlersToRunAgain(): void
    {
        foreach ($this->queryDurationHandlers as $key => $queryDurationHandler) {
            $this->queryDurationHandlers[$key]['has_run'] = false;
        }
    }

    /**
     * Get the duration of all run queries in milliseconds.
     */
    public function totalQueryDuration(): float
    {
        return $this->totalQueryDuration;
    }

    /**
     * Reset the duration of all run queries.
     */
    public function resetTotalQueryDuration(): void
    {
        $this->totalQueryDuration = 0.0;
    }

    /**
     * Register a callback to be invoked when a transaction runs for longer than a given amount of time.
     *
     * Unlike Laravel, the handlers run inline instead of as event listeners, because a listener
     * on the worker-shared dispatcher would keep this connection's callback after the connection
     * is released. They therefore also run when the transaction events are faked or no event
     * dispatcher is set.
     *
     * @param (callable(Connection, TransactionCommitted|TransactionRolledBack, float): mixed) $handler
     */
    public function whenTransactionRunsLongerThan(DateTimeInterface|CarbonInterval|float|int $threshold, callable $handler): void
    {
        $threshold = $threshold instanceof DateTimeInterface
            ? $this->secondsUntil($threshold) * 1000
            : $threshold;

        $threshold = $threshold instanceof CarbonInterval
            ? $threshold->totalMilliseconds
            : $threshold;

        $this->transactionDurationHandlers[$this->nextTransactionDurationHandlerKey++] = [
            'threshold' => $threshold,
            'handler' => $handler,
        ];
    }

    /**
     * Get the timing of the outermost transaction that owned the event.
     *
     * @internal
     */
    public function transactionTiming(QueryExecuted|TransactionBeginning|TransactionCommitted|TransactionRolledBack $event): ?TransactionTiming
    {
        return $this->transactionTimings[$event] ?? null;
    }

    /**
     * Handle a query exception.
     *
     * @param array<array-key, mixed> $bindings
     *
     * @throws CanceledException
     * @throws QueryException
     */
    protected function handleQueryException(QueryException $e, string $query, array $bindings, Closure $callback): mixed
    {
        if ($this->transactions >= 1 || ! $this->canReconnect()) {
            if ($this->transactions === 0
                && ! $this->reconnectAllowed
                && $this->foreignKeyConstraintSuppressionDepth === 0
                // @phpstan-ignore argument.type (a query exception always has a previous exception)
                && $this->causedByLostConnection($e->getPrevious())
            ) {
                try {
                    try {
                        $this->forgetDriverResources();
                    } finally {
                        $this->notifyResourceReleaser();
                    }
                } catch (Throwable $cleanup) {
                    throw Coroutine::preferCancellation($e, $cleanup);
                }
            }

            throw $e;
        }

        return $this->tryAgainIfCausedByLostConnection(
            $e,
            $query,
            $bindings,
            $callback
        );
    }

    /**
     * Handle a query exception that occurred during query execution.
     *
     * @param array<array-key, mixed> $bindings
     *
     * @throws CanceledException
     * @throws QueryException
     */
    protected function tryAgainIfCausedByLostConnection(QueryException $e, string $query, array $bindings, Closure $callback): mixed
    {
        // Queries run while reconnecting (e.g. from ConnectionEstablished listeners) must not reconnect again...
        // @phpstan-ignore argument.type (a query exception always has a previous exception)
        if (! $this->reconnecting && $this->causedByLostConnection($e->getPrevious())) {
            $this->reconnecting = true;

            try {
                $this->reconnectForQuery($query, $bindings);
            } finally {
                $this->reconnecting = false;
            }

            return $this->runQueryCallback($query, $bindings, $callback);
        }

        throw $e;
    }

    /**
     * Reconnect to the database.
     *
     * @throws LostConnectionException
     */
    public function reconnect(): mixed
    {
        if (! $this->canReconnect()) {
            throw new LostConnectionException('Cannot replace the database session during this operation.');
        }

        if (is_callable($this->reconnector)) {
            return call_user_func($this->reconnector, $this);
        }

        throw new LostConnectionException('Lost connection and no reconnector available.');
    }

    /**
     * Reconnect to the database if the driver resources are missing.
     */
    public function reconnectIfMissingConnection(): void
    {
        if (! $this->hasDriverResources()) {
            $this->reconnect();
        }
    }

    /**
     * Reconnect for the given query, reporting driver failures as query failures.
     *
     * Laravel reconnects lazily, so a failed connection surfaces from the query callback
     * as a QueryException. Driver resources are established eagerly here instead.
     *
     * @param array<array-key, mixed> $bindings
     *
     * @throws QueryException
     */
    protected function reconnectForQuery(string $query, array $bindings): void
    {
        try {
            $this->reconnect();
        } catch (Exception $exception) {
            // QueryException extends PDOException, so check it before the driver classification.
            if ($exception instanceof QueryException
                || Coroutine::causedByCancellation($exception)
                || ! $this->isDriverError($exception)) {
                throw $exception;
            }

            ++$this->errorCount;

            throw $this->newQueryException($query, $bindings, $exception);
        }
    }

    /**
     * Refresh the driver resources from a fresh connection.
     *
     * @internal
     */
    final public function refreshFrom(Connection $fresh): void
    {
        if ($fresh::class !== static::class || $fresh->getName() !== $this->getName()) {
            throw new LogicException(sprintf(
                'Cannot refresh connection [%s] of type [%s] from connection [%s] of type [%s].',
                $this->getName() ?? '',
                static::class,
                $fresh->getName() ?? '',
                $fresh::class,
            ));
        }

        $this->replaceDriverResources($fresh);
    }

    /**
     * Disconnect from the underlying driver resources.
     */
    public function disconnect(): void
    {
        $exception = null;

        try {
            try {
                $this->disconnectDriverResources();
            } finally {
                // Notify the pool before rollback callbacks can reconnect.
                $this->notifyResourceReleaser();
            }
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        try {
            $this->resetTransactionState();
        } catch (Throwable $throwable) {
            $exception = Coroutine::preferCancellation($exception, $throwable);
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Reset the logical transaction state.
     */
    protected function resetTransactionState(): void
    {
        $this->transactions = 0;
        $this->timedTransaction = null;

        $this->transactionsManager?->rollback($this->getNameWithReadWriteType() ?? '', 0);
    }

    /**
     * Determine whether the connection has driver resources.
     */
    abstract protected function hasDriverResources(): bool;

    /**
     * Disconnect the driver resources.
     *
     * Implementations must forget the current resources through
     * forgetDriverResources() in a finally block so cleanup failure cannot
     * leave stale resources attached.
     */
    abstract protected function disconnectDriverResources(): void;

    /**
     * Forget the driver resources without performing physical cleanup.
     */
    abstract protected function forgetDriverResources(): void;

    /**
     * Notify the resource owner that the current driver resources were forgotten.
     */
    protected function notifyResourceReleaser(): void
    {
        $releaser = $this->resourceReleaser;
        $this->resourceReleaser = null;
        $releaser?->__invoke();
    }

    /**
     * Refresh the driver resources from a fresh connection.
     *
     * Validate and capture a complete replacement set of driver resources and
     * resource-associated metadata, including the configured database and table
     * prefix baselines. Adopt it in a finally block around teardown. The original
     * teardown throwable must propagate unchanged.
     * Preserve the existing read / write role, which belongs to the current borrow.
     */
    abstract protected function replaceDriverResources(Connection $fresh): void;

    /**
     * Determine whether the connection is responsive.
     *
     * @internal
     */
    abstract public function ping(): bool;

    /**
     * Determine whether the connection may be reused.
     *
     * @internal
     */
    public function isReusable(): bool
    {
        return true;
    }

    /**
     * Register a hook to be run just before a database transaction is started.
     *
     * @return $this
     */
    public function beforeStartingTransaction(Closure $callback): static
    {
        $this->beforeStartingTransaction[] = $callback;

        return $this;
    }

    /**
     * Register a hook to be run just before a database query is executed.
     *
     * @return $this
     */
    public function beforeExecuting(Closure $callback): static
    {
        $this->beforeExecutingCallbacks[] = $callback;

        return $this;
    }

    /**
     * Clear all hooks registered to run before a database query.
     *
     * Used by connection pooling to prevent callback leaks between requests.
     */
    public function clearBeforeExecutingCallbacks(): void
    {
        $this->beforeExecutingCallbacks = [];
    }

    /**
     * Retain the physical database session for the duration of the callback.
     */
    public function withPinnedSession(Closure $callback, bool $reconnect = true): mixed
    {
        $previous = $this->reconnectAllowed;
        if (! $reconnect && $previous) {
            $this->reconnectIfMissingConnection();
            $this->reconnectAllowed = false;
        }

        ++$this->sessionPinDepth;

        try {
            return $callback();
        } finally {
            --$this->sessionPinDepth;
            $this->reconnectAllowed = $previous;
        }
    }

    /**
     * Determine whether replacing the physical session would preserve the current operation.
     */
    protected function canReconnect(): bool
    {
        return $this->reconnectAllowed && $this->foreignKeyConstraintSuppressionDepth === 0;
    }

    /**
     * Determine whether an operation requires the current physical session.
     *
     * Drivers may extend this check to keep their physical session, for example when
     * their own routing could send a later read to another server.
     */
    public function hasPinnedSession(): bool
    {
        return $this->sessionPinDepth > 0
            || $this->transactions > 0
            || $this->foreignKeyConstraintSuppressionDepth > 0
            || $this->hasPhysicalTransaction();
    }

    /**
     * Begin a foreign key constraint suppression scope.
     *
     * @internal
     */
    public function beginForeignKeyConstraintSuppression(): bool
    {
        if ($this->foreignKeyConstraintSuppressionDepth === 0 && ! $this->pretending()) {
            $this->reconnectIfMissingConnection();
        }

        return ++$this->foreignKeyConstraintSuppressionDepth === 1;
    }

    /**
     * End a foreign key constraint suppression scope.
     *
     * @internal
     */
    public function endForeignKeyConstraintSuppression(): void
    {
        if ($this->foreignKeyConstraintSuppressionDepth === 0) {
            throw new LogicException('No foreign key constraint suppression scope is active.');
        }

        --$this->foreignKeyConstraintSuppressionDepth;
    }

    /**
     * Reset all wrapper state for pool release.
     *
     * Mutable connection metadata is restored to its configured values.
     * Trustworthy physical session state is preserved and synchronized against
     * the next coroutine's desired state when the connection is handed out again.
     */
    public function resetForPool(): void
    {
        if ($this->foreignKeyConstraintSuppressionDepth > 0) {
            $this->markCurrentSessionStateUnknown();
            $this->foreignKeyConstraintSuppressionDepth = 0;
        }

        // Clear registered callbacks
        $this->beforeExecutingCallbacks = [];
        $this->beforeStartingTransaction = [];

        // Reset query logging
        $this->queryLog = [];
        $this->loggingQueries = false;

        // Reset query and transaction duration tracking
        $this->totalQueryDuration = 0.0;
        $this->queryDurationHandlers = [];
        $this->transactionDurationHandlers = [];

        // Reset connection metadata and routing
        $this->database = $this->configuredDatabase;
        $this->tablePrefix = $this->configuredTablePrefix;
        $this->readWriteType = $this->config[self::READ_WRITE_TYPE_CONFIG_KEY] ?? null;
        $this->latestReadWriteTypeRetrieved = null;
        $this->readOnWriteConnection = false;
        $this->writeConnectionOnly = false;

        // Reset pretend mode (defensive - normally reset by finally block)
        $this->pretending = false;

        // Reset record modification state
        $this->recordsModified = false;
        $this->recordsModifiedBeforeReadPdo = false;

        // Reset execution errors for the next borrow window.
        $this->errorCount = 0;
    }

    /**
     * Get the number of SQL execution errors on this connection.
     *
     * Used by connection pooling to detect stale connections.
     */
    public function getErrorCount(): int
    {
        return $this->errorCount;
    }

    /**
     * Register a database query listener with the connection.
     *
     * When the dispatcher is the application's worker-shared dispatcher,
     * per-request registration persists and affects subsequent requests.
     *
     * @param Closure(QueryExecuted): mixed $callback
     */
    public function listen(Closure $callback): void
    {
        $this->events?->listen(QueryExecuted::class, $callback);
    }

    /**
     * Fire an event for this connection.
     */
    protected function fireConnectionEvent(string $event): void
    {
        switch ($event) {
            case 'beganTransaction':
                $events = $this->events;
                $beginning = $events?->hasListeners(TransactionBeginning::class) ? new TransactionBeginning($this) : null;

                if ($this->transactions === 1 && ($beginning !== null || $this->transactionDurationHandlers !== [])) {
                    $this->timedTransaction = new TransactionTiming(
                        hrtime(true) / 1e9,
                        $this->nextTransactionDurationHandlerKey,
                        $this->getNameWithReadWriteType(),
                    );
                }

                if ($beginning !== null && $events !== null) {
                    if ($this->timedTransaction !== null) {
                        $this->transactionTimings ??= new WeakMap;
                        $this->transactionTimings[$beginning] = $this->timedTransaction;
                    }

                    $beginning->transactionLevel = $this->transactions;
                    $events->dispatch($beginning);
                }
                break;
            case 'committed':
                $this->dispatchTransactionCompletedEvent(TransactionCommitted::class);
                break;
            case 'committing':
                if ($this->events?->hasListeners(TransactionCommitting::class)) {
                    $this->events->dispatch(new TransactionCommitting($this));
                }
                break;
            case 'rollingBack':
                $this->dispatchTransactionCompletedEvent(TransactionRolledBack::class);
                break;
        }
    }

    /**
     * Stop timing the outermost transaction once it has ended.
     *
     * Transaction callbacks run before the completion event and may run another
     * transaction, so the caller holds the timing until it fires that event.
     */
    protected function stopTransactionTimer(): ?TransactionTiming
    {
        if ($this->transactions !== 0) {
            return null;
        }

        [$timedTransaction, $this->timedTransaction] = [$this->timedTransaction, null];

        return $timedTransaction;
    }

    /**
     * Fire a transaction completion event with the timing of the transaction it completes.
     */
    protected function fireCompletedTransactionEvent(string $event, ?TransactionTiming $completedTransaction): void
    {
        // The protected hook only takes the event name, so the timing is handed over on the connection.
        // An override may complete another transaction before delegating, so restore this handoff afterwards.
        [$previous, $this->completedTransaction] = [$this->completedTransaction, $completedTransaction];

        try {
            $this->fireConnectionEvent($event);
        } finally {
            $this->completedTransaction = $previous;
        }
    }

    /**
     * Dispatch a transaction completion event and run the due transaction duration handlers.
     *
     * @param class-string<TransactionCommitted|TransactionRolledBack> $eventClass
     */
    protected function dispatchTransactionCompletedEvent(string $eventClass): void
    {
        [$timing, $this->completedTransaction] = [$this->completedTransaction, null];
        $handlers = [];

        if ($timing !== null) {
            $timing->duration = $this->getElapsedTime($timing->startedAt);

            // Handlers registered during the transaction only time later ones. The timing keeps a key rather than
            // the handlers, so a retained event cannot keep a borrower's handlers alive once the pool reset drops them.
            foreach ($this->transactionDurationHandlers as $key => $config) {
                if ($key >= $timing->nextHandlerKey) {
                    break;
                }

                if ($timing->duration > $config['threshold']) {
                    $handlers[] = $config['handler'];
                }
            }
        }

        $events = $this->events;
        $hasListeners = $events?->hasListeners($eventClass) ?? false;

        if (! $hasListeners && $handlers === []) {
            return;
        }

        $event = new $eventClass($this);

        // An outer completion still belongs to level zero if a callback already began a new transaction.
        $event->transactionLevel = $timing !== null ? 0 : $this->transactions;

        if ($hasListeners && $events !== null) {
            $owner = $timing ?? $this->timedTransaction;

            if ($owner !== null) {
                $this->transactionTimings ??= new WeakMap;
                $this->transactionTimings[$event] = $owner;
            }

            $events->dispatch($event);
        }

        foreach ($handlers as $handler) {
            $handler($this, $event, $timing->duration);
        }
    }

    /**
     * Fire the given event.
     */
    protected function event(object $event): void
    {
        $this->events?->dispatch($event);
    }

    /**
     * Get a new raw query expression.
     */
    public function raw(string|int|float $value): ExpressionContract
    {
        return new Expression($value);
    }

    /**
     * Escape a value for safe SQL embedding.
     *
     * @throws RuntimeException
     */
    public function escape(mixed $value, bool $binary = false): string
    {
        if ($value instanceof BinaryParameter) {
            return $this->escapeBinary($value->value);
        }

        if ($value === null) {
            return 'null';
        }
        if ($binary) {
            return $this->escapeBinary($value);
        }
        if (is_int($value) || is_float($value)) {
            // Unlike Laravel's string cast, retain float precision to match bound parameters.
            return Number::toString($value);
        }
        if (is_bool($value)) {
            return $this->escapeBool($value);
        }
        if (is_array($value)) {
            throw new RuntimeException('The database connection does not support escaping arrays.');
        }
        if (str_contains($value, "\00")) {
            throw new RuntimeException('Strings with null bytes cannot be escaped. Use the binary escape option.');
        }

        if (preg_match('//u', $value) === false) {
            throw new RuntimeException('Strings with invalid UTF-8 byte sequences cannot be escaped.');
        }

        return $this->escapeString($value);
    }

    /**
     * Escape a string value for safe SQL embedding.
     */
    abstract protected function escapeString(string $value): string;

    /**
     * Escape a boolean value for safe SQL embedding.
     */
    protected function escapeBool(bool $value): string
    {
        return $value ? '1' : '0';
    }

    /**
     * Escape a binary value for safe SQL embedding.
     *
     * @throws RuntimeException
     */
    protected function escapeBinary(string $value): string
    {
        throw new RuntimeException('The database connection does not support escaping binary values.');
    }

    /**
     * Determine if the database connection has modified any database records.
     */
    public function hasModifiedRecords(): bool
    {
        return $this->recordsModified;
    }

    /**
     * Determine if a write still needs its original writer, including during usingReadPdo().
     *
     * @internal
     */
    public function hasWritesForSessionRetention(): bool
    {
        return $this->recordsModified || $this->recordsModifiedBeforeReadPdo;
    }

    /**
     * Indicate if any records have been modified.
     */
    public function recordsHaveBeenModified(bool $value = true): void
    {
        if (! $this->recordsModified) {
            $this->recordsModified = $value;
        }
    }

    /**
     * Set the record modification state.
     *
     * @return $this
     */
    public function setRecordModificationState(bool $value): static
    {
        $this->recordsModified = $value;

        return $this;
    }

    /**
     * Reset the record modification state.
     */
    public function forgetRecordModificationState(): void
    {
        $this->recordsModified = false;
    }

    /**
     * Execute the given callback without affecting the connection's read / write stickiness.
     *
     * @template TReturn
     *
     * @param Closure($this): TReturn $callback
     * @return TReturn
     */
    public function withoutAffectingStickiness(Closure $callback): mixed
    {
        $recordsModified = $this->recordsModified;

        try {
            return $callback($this);
        } finally {
            $this->recordsModified = $recordsModified;
        }
    }

    /**
     * Indicate that the connection should use the write connection for reads.
     *
     * @return $this
     */
    public function useWriteConnectionWhenReading(bool $value = true): static
    {
        $this->readOnWriteConnection = $this->writeConnectionOnly || $value;

        return $this;
    }

    /**
     * Keep an explicit writer connection on its writer across read preference changes.
     *
     * @internal
     */
    public function useWriteConnectionExclusively(): void
    {
        $this->writeConnectionOnly = true;
        $this->useWriteConnectionWhenReading();
    }

    /**
     * Execute the given callback using the write connection for reads.
     *
     * @template TReturn
     *
     * @param Closure($this): TReturn $callback
     * @return TReturn
     */
    public function usingWritePdo(Closure $callback): mixed
    {
        $readOnWriteConnection = $this->readOnWriteConnection;

        $this->useWriteConnectionWhenReading();

        try {
            return $callback($this);
        } finally {
            $this->useWriteConnectionWhenReading($readOnWriteConnection);
        }
    }

    /**
     * Execute the given callback using the read connection for reads, even if the connection is sticky.
     *
     * @template TReturn
     *
     * @param Closure($this): TReturn $callback
     * @return TReturn
     */
    public function usingReadPdo(Closure $callback): mixed
    {
        $readOnWriteConnection = $this->readOnWriteConnection;
        $recordsModified = $this->recordsModified;
        $previousWrites = $this->recordsModifiedBeforeReadPdo;

        $this->recordsModifiedBeforeReadPdo = $previousWrites || $recordsModified;
        $this->recordsModified = false;
        $this->readOnWriteConnection = $this->writeConnectionOnly;

        try {
            return $callback($this);
        } finally {
            $this->recordsModifiedBeforeReadPdo = $previousWrites;
            $this->recordsModified = $recordsModified || $this->recordsModified;
            $this->readOnWriteConnection = $this->writeConnectionOnly || $readOnWriteConnection;
        }
    }

    /**
     * Resolve and record the connection role for an operation.
     *
     * @return 'read'|'write'
     */
    protected function resolveReadWriteType(bool $read = true): string
    {
        if ($read
            && $this->transactions === 0
            && ! $this->readOnWriteConnection
            && ! ($this->recordsModified && $this->getConfig('sticky'))) {
            return $this->latestReadWriteTypeRetrieved = 'read';
        }

        return $this->latestReadWriteTypeRetrieved = 'write';
    }

    /**
     * Mark the current physical session state as unknown.
     *
     * @internal
     */
    public function markCurrentSessionStateUnknown(): void
    {
    }

    /**
     * Execute an internal physical-session statement.
     *
     * @internal
     */
    public function executeSessionStatement(string $sql): void
    {
        throw new LogicException(sprintf(
            'Database driver [%s] does not support physical session statements.',
            $this->getDriverName(),
        ));
    }

    /**
     * Set the reconnect instance on the connection.
     *
     * @return $this
     */
    public function setReconnector(callable $reconnector): static
    {
        $this->reconnector = $reconnector;

        return $this;
    }

    /**
     * Set the resource owner's callback for forgotten driver resources.
     *
     * @param Closure(): void $callback
     *
     * @internal
     */
    public function setResourceReleaser(Closure $callback): void
    {
        $this->resourceReleaser = $callback;
    }

    /**
     * Stop notifying the pool and restart error tracking once a leased physical connection is returned.
     *
     * @internal
     */
    public function detachLeasedResources(): void
    {
        $this->resourceReleaser = null;
        $this->errorCount = 0;
    }

    /**
     * Drop what holds the connection in a reference cycle once its lease has ended.
     *
     * A grammar points back at its connection, and the reconnector at the lease. Left in
     * place, they keep an ended connection alive until PHP's cycle collector runs.
     *
     * Known difference: a grammar set with setQueryGrammar() goes with the lease. A connection class
     * that needs its own grammar everywhere overrides getDefaultQueryGrammar(), which is built again on demand.
     *
     * @param Closure(): never $unavailable
     *
     * @internal
     */
    public function endLease(Closure $unavailable): void
    {
        $this->reconnector = $unavailable;
        $this->queryGrammar = null;
        $this->schemaGrammar = null;
    }

    /**
     * Get the database connection name.
     */
    public function getName(): ?string
    {
        return $this->getConfig('name');
    }

    /**
     * Get the database connection with its read / write type.
     */
    public function getNameWithReadWriteType(): ?string
    {
        $name = $this->getName() . ($this->readWriteType ? '::' . $this->readWriteType : '');

        return $name === '' ? null : $name;
    }

    /**
     * Get the connection name to retain when subsequent operations may write.
     *
     * Preserve a write alias so models reuse its transaction. Read aliases use
     * the base connection so subsequent writes reach the primary.
     */
    public function getWritableName(): ?string
    {
        return $this->readWriteType === ConnectionName::WRITE
            ? $this->getNameWithReadWriteType()
            : $this->getName();
    }

    /**
     * Get an option from the configuration options.
     */
    public function getConfig(?string $option = null): mixed
    {
        return Arr::get($this->config, $option);
    }

    /**
     * Get the basic connection information as an array for debugging.
     *
     * @return array{driver: string, name: null|string, host: mixed, port: mixed, database: mixed, unix_socket: mixed}
     */
    protected function getConnectionDetails(): array
    {
        $config = $this->latestReadWriteTypeUsed() === 'read' && $this->readConnectionConfig !== []
            ? $this->readConnectionConfig
            : $this->config;

        return [
            'driver' => $this->getDriverName(),
            'name' => $this->getNameWithReadWriteType(),
            'host' => $config['host'] ?? null,
            'port' => $config['port'] ?? null,
            'database' => $config['database'] ?? null,
            'unix_socket' => $config['unix_socket'] ?? null,
        ];
    }

    /**
     * Get the database driver name.
     */
    public function getDriverName(): string
    {
        return $this->getConfig('driver') ?? $this->getDefaultDriverName();
    }

    /**
     * Get a human-readable name for the given connection driver.
     */
    public function getDriverTitle(): string
    {
        return $this->getDriverName();
    }

    /**
     * Get the default database driver name.
     */
    abstract protected function getDefaultDriverName(): string;

    /**
     * Get the query grammar used by the connection.
     */
    public function getQueryGrammar(): QueryGrammar
    {
        return $this->queryGrammar ??= $this->getDefaultQueryGrammar();
    }

    /**
     * Set the query grammar used by the connection.
     *
     * @return $this
     */
    public function setQueryGrammar(Query\Grammars\Grammar $grammar): static
    {
        $this->queryGrammar = $grammar;

        return $this;
    }

    /**
     * Get the schema grammar used by the connection.
     */
    public function getSchemaGrammar(): ?Schema\Grammars\Grammar
    {
        return $this->schemaGrammar;
    }

    /**
     * Set the schema grammar used by the connection.
     *
     * @return $this
     */
    public function setSchemaGrammar(Schema\Grammars\Grammar $grammar): static
    {
        $this->schemaGrammar = $grammar;

        return $this;
    }

    /**
     * Get the query post processor used by the connection.
     */
    public function getPostProcessor(): Processor
    {
        return $this->postProcessor;
    }

    /**
     * Set the query post processor used by the connection.
     *
     * @return $this
     */
    public function setPostProcessor(Processor $processor): static
    {
        $this->postProcessor = $processor;

        return $this;
    }

    /**
     * Get the event dispatcher used by the connection.
     */
    public function getEventDispatcher(): ?Dispatcher
    {
        return $this->events;
    }

    /**
     * Set the event dispatcher instance on the connection.
     *
     * A reusable physical connection keeps the dispatcher after release, so
     * every later coroutine that borrows it dispatches query and transaction
     * events to it.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setEventDispatcher(Dispatcher $events): static
    {
        $this->events = $events;

        return $this;
    }

    /**
     * Unset the event dispatcher for this connection.
     *
     * A reusable physical connection keeps the null dispatcher after release,
     * so every later coroutine that borrows it fires no query or transaction
     * events.
     */
    #[TestsOnly(whenShared: true)]
    public function unsetEventDispatcher(): void
    {
        $this->events = null;
    }

    /**
     * Run the statement to start a new transaction.
     */
    protected function executeBeginTransactionStatement(): void
    {
        $this->throwUnsupportedTransactionException();
    }

    /**
     * Create a save point within the database.
     *
     * @throws Throwable
     */
    protected function createSavepoint(): void
    {
        $this->throwUnsupportedTransactionException();
    }

    /**
     * Commit the active physical transaction.
     */
    protected function performCommit(): void
    {
        $this->throwUnsupportedTransactionException();
    }

    /**
     * Perform a rollback within the database.
     *
     * @throws Throwable
     */
    protected function performRollBack(int $toLevel): void
    {
        $this->throwUnsupportedTransactionException();
    }

    /**
     * Throw an exception for an unsupported transaction operation.
     */
    private function throwUnsupportedTransactionException(): never
    {
        throw new LogicException(sprintf(
            'Database driver [%s] does not support transactions.',
            $this->getDriverName(),
        ));
    }

    /**
     * Determine whether the connection has an active physical transaction.
     */
    abstract public function inTransaction(): bool;

    /**
     * Determine whether any owned driver resource has an active transaction.
     *
     * @internal
     */
    public function hasPhysicalTransaction(): bool
    {
        return $this->inTransaction();
    }

    /**
     * Set the transaction manager instance on the connection.
     *
     * A reusable physical connection keeps the manager after release, so
     * every later coroutine that borrows it schedules after-commit callbacks
     * on it.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setTransactionManager(DatabaseTransactionsManager $manager): static
    {
        $this->transactionsManager = $manager;

        return $this;
    }

    /**
     * Get the transaction manager instance.
     */
    public function getTransactionManager(): ?DatabaseTransactionsManager
    {
        return $this->transactionsManager;
    }

    /**
     * Unset the transaction manager for this connection.
     *
     * A reusable physical connection keeps the null manager after release, so
     * every later coroutine that borrows it fails when scheduling after-commit
     * callbacks.
     */
    #[TestsOnly(whenShared: true)]
    public function unsetTransactionManager(): void
    {
        $this->transactionsManager = null;
    }

    /**
     * Determine if the connection is in a "dry run".
     */
    public function pretending(): bool
    {
        return $this->pretending === true;
    }

    /**
     * Get the connection query log.
     *
     * @return list<array{query: string, bindings: array<array-key, mixed>, time: null|float, readWriteType: null|'read'|'write'}>
     */
    public function getQueryLog(): array
    {
        return $this->queryLog;
    }

    /**
     * Get the connection query log with embedded bindings.
     *
     * @return list<array{raw_query: string, time: null|float}>
     */
    public function getRawQueryLog(): array
    {
        return array_map(fn (array $log) => [
            'raw_query' => $this->getQueryGrammar()->substituteBindingsIntoRawSql(
                $log['query'],
                $this->prepareBindings($log['bindings'])
            ),
            'time' => $log['time'],
        ], $this->getQueryLog());
    }

    /**
     * Clear the query log.
     */
    public function flushQueryLog(): void
    {
        $this->queryLog = [];
    }

    /**
     * Enable the query log on the connection.
     */
    public function enableQueryLog(): void
    {
        $this->loggingQueries = true;
    }

    /**
     * Disable the query log on the connection.
     */
    public function disableQueryLog(): void
    {
        $this->loggingQueries = false;
    }

    /**
     * Determine whether we're logging queries.
     */
    public function logging(): bool
    {
        return $this->loggingQueries;
    }

    /**
     * Get the name of the connected database.
     */
    public function getDatabaseName(): string
    {
        return $this->database;
    }

    /**
     * Set the name of the connected database.
     *
     * @return $this
     */
    public function setDatabaseName(string $database): static
    {
        $this->database = $database;

        return $this;
    }

    /**
     * Set the read / write type of the connection.
     *
     * @param null|'read'|'write' $readWriteType
     * @return $this
     */
    public function setReadWriteType(?string $readWriteType): static
    {
        $this->readWriteType = $readWriteType;

        return $this;
    }

    /**
     * Retrieve the latest read / write type used.
     *
     * @return null|'read'|'write'
     */
    protected function latestReadWriteTypeUsed(): ?string
    {
        return $this->readWriteType ?? $this->latestReadWriteTypeRetrieved;
    }

    /**
     * Get the table prefix for the connection.
     */
    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    /**
     * Set the table prefix in use by the connection.
     *
     * @return $this
     */
    public function setTablePrefix(string $prefix): static
    {
        $this->tablePrefix = $prefix;

        return $this;
    }

    /**
     * Execute the given callback without table prefix.
     */
    public function withoutTablePrefix(Closure $callback): mixed
    {
        $tablePrefix = $this->getTablePrefix();

        $this->setTablePrefix('');

        try {
            return $callback($this);
        } finally {
            $this->setTablePrefix($tablePrefix);
        }
    }

    /**
     * Get the server version for the connection.
     */
    abstract public function getServerVersion(): string;

    /**
     * Get the ID of the last committed transaction.
     *
     * @throws RuntimeException
     */
    public function getLastCommitId(): string
    {
        throw new RuntimeException('The database connection does not support retrieving the last commit ID.');
    }

    /**
     * Calculate the commit ID for a set of commit IDs that includes all of them.
     *
     * @param string[] $values
     *
     * @throws RuntimeException
     */
    public function mergeCommitIds(array $values): string
    {
        throw new RuntimeException('The database connection does not support managing commit IDs.');
    }

    /**
     * Determine if the given commit ID has been applied.
     *
     * @throws RuntimeException
     */
    public function hasCommitId(string $value, int $wait = 0): bool
    {
        throw new RuntimeException('The database connection does not support checking a commit ID.');
    }

    /**
     * Determine whether the server supports skipping locked rows.
     */
    public function supportsSkipLocked(): bool
    {
        return false;
    }

    /**
     * Register a connection resolver.
     *
     * The resolver persists in a static property for the worker lifetime
     * and runs on every subsequent Connection construction for the given
     * driver across all coroutines.
     */
    #[BootOnly]
    public static function resolverFor(string $driver, Closure $callback): void
    {
        static::$resolvers[$driver] = $callback;
    }

    /**
     * Get the connection resolver for the given driver.
     */
    public static function getResolver(string $driver): ?Closure
    {
        return static::$resolvers[$driver] ?? null;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$resolvers = [];
        static::flushMacros();
    }

    /**
     * Prepare the instance for cloning.
     */
    public function __clone(): void
    {
        // When cloning, re-initialize grammars to reference cloned connection...
        $this->useDefaultQueryGrammar();

        if (! is_null($this->schemaGrammar)) {
            $this->useDefaultSchemaGrammar();
        }
    }
}
