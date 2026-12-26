<?php

declare(strict_types=1);

namespace Hypervel\Database;

use Closure;
use ErrorException;
use Exception;
use Generator;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Events\StatementPrepared;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Number;
use Hypervel\Support\Str;
use PDO;
use PDOException;
use PDOStatement;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;
use WeakMap;

use function call_user_func;
use function count;
use function hrtime;
use function is_finite;
use function is_float;
use function is_int;
use function is_resource;
use function is_string;

class PdoConnection extends Connection
{
    /**
     * The conservative maximum number of statement bindings.
     */
    public const int DEFAULT_MAX_BINDINGS = 999;

    /**
     * The kinds of statement that can run without the callback run() takes.
     */
    private const int KIND_SELECT = 1;

    private const int KIND_CURSOR = 2;

    private const int KIND_STATEMENT = 3;

    private const int KIND_AFFECTING_STATEMENT = 4;

    /**
     * The active PDO connection.
     *
     * @var null|(Closure(): PDO)|PDO
     */
    protected PDO|Closure|null $pdo;

    /**
     * The active PDO connection used for reads.
     *
     * @var null|(Closure(): PDO)|PDO
     */
    protected PDO|Closure|null $readPdo = null;

    /**
     * The default fetch mode of the connection.
     */
    protected int $fetchMode = PDO::FETCH_OBJ;

    /**
     * Whether the current physical connection generation supports skipping locked rows.
     */
    protected ?bool $supportsSkipLocked = null;

    /**
     * The maximum number of statement bindings supported by the current physical connection generation.
     *
     * @var null|positive-int
     */
    protected ?int $maxBindings = null;

    /**
     * Whether this connection's statements run without the callback run() takes, once its class has been checked.
     */
    private ?bool $runsStatementsDirectly = null;

    /**
     * Whether each connection class inherits the methods a statement run without a callback skips.
     *
     * @var array<class-string<self>, bool>
     */
    private static array $inheritedStatementRunners = [];

    /** @var array<class-string<self>, bool> */
    private static array $defaultRowFetching = [];

    /**
     * The registered database session configurators.
     *
     * @var list<SessionConfigurator>
     */
    protected static array $sessionConfigurators = [];

    /**
     * The state known for each live physical database session.
     *
     * @var null|WeakMap<PDO, PhysicalSessionState>
     */
    protected static ?WeakMap $physicalSessionStates = null;

    /**
     * Create a new PDO database connection instance.
     *
     * @param (Closure(): PDO)|PDO $pdo
     * @param array<string, mixed> $config
     */
    public function __construct(PDO|Closure $pdo, string $database = '', string $tablePrefix = '', #[SensitiveParameter] array $config = [])
    {
        $this->pdo = $pdo;

        parent::__construct($database, $tablePrefix, $config);
    }

    /**
     * Determine whether Eloquent can request arrays without overriding a custom fetch mode.
     *
     * @internal
     */
    public function canFetchArrayRows(): bool
    {
        // Execution callbacks can install a statement listener before the statement is prepared.
        return $this->fetchMode === PDO::FETCH_OBJ
            && $this->beforeExecutingCallbacks === []
            && ($this->runsStatementsDirectly ??= $this->inheritsStatementRunners())
            && (self::$defaultRowFetching[static::class] ??= (new ReflectionMethod($this, 'select'))->class === self::class
                && (new ReflectionMethod($this, 'prepared'))->class === self::class)
            && ! $this->events?->hasListeners(StatementPrepared::class);
    }

    /**
     * Run a select statement against the database.
     */
    public function select(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array
    {
        if ($this->runsStatementsDirectly ??= $this->inheritsStatementRunners()) {
            return $this->runStatement(self::KIND_SELECT, $query, $bindings, $useReadPdo, $fetchUsing);
        }

        return $this->run($query, $bindings, fn (string $query, array $bindings): array => $this->executeStatement(
            self::KIND_SELECT,
            $query,
            $bindings,
            $useReadPdo,
            $fetchUsing,
        ));
    }

    /**
     * Run a select statement against the database and return all of the result sets.
     *
     * @param array<array-key, mixed> $bindings
     * @param array<array-key, mixed> $fetchUsing
     * @return list<array<array-key, mixed>>
     */
    public function selectResultSets(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array
    {
        return $this->run($query, $bindings, function ($query, $bindings) use ($useReadPdo, $fetchUsing) {
            if ($this->pretending()) {
                return [];
            }

            $statement = $this->prepared(
                $this->getPdoForSelect($useReadPdo)->prepare($query)
            );

            $this->bindValues($statement, $this->prepareBindings($bindings));

            $statement->execute();

            $sets = [];

            do {
                $sets[] = $statement->fetchAll(...$fetchUsing);
            } while ($statement->nextRowset());

            return $sets;
        });
    }

    /**
     * Run a select statement against the database and return a generator.
     */
    public function cursor(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): Generator
    {
        ++$this->sessionPinDepth;
        $statement = null;

        try {
            // First we will create a statement for the query. Then, we will set the fetch
            // mode and prepare the bindings for the query. Once that's done we will be
            // ready to execute the query against the database and return the cursor.
            //
            // Next, we'll execute the query against the database and return the statement
            // so we can return the cursor. The cursor will use a PHP generator to give
            // back one row at a time without using a bunch of memory to render them.
            $statement = ($this->runsStatementsDirectly ??= $this->inheritsStatementRunners())
                ? $this->runStatement(self::KIND_CURSOR, $query, $bindings, $useReadPdo)
                : $this->run($query, $bindings, fn (string $query, array $bindings): ?PDOStatement => $this->executeStatement(
                    self::KIND_CURSOR,
                    $query,
                    $bindings,
                    $useReadPdo,
                ));

            if ($statement === null) {
                return;
            }

            if ($fetchUsing !== []) {
                // fetchAll() supplies default column and class arguments that setFetchMode()
                // demands explicitly, so a mode-only call keeps the same meaning when streamed.
                if (count($fetchUsing) === 1) {
                    $mode = $fetchUsing[0] & ~(PDO::FETCH_GROUP | PDO::FETCH_UNIQUE | PDO::FETCH_CLASSTYPE | PDO::FETCH_PROPS_LATE);

                    if ($mode === PDO::FETCH_COLUMN) {
                        $fetchUsing[] = 0;
                    } elseif ($mode === PDO::FETCH_CLASS && ($fetchUsing[0] & PDO::FETCH_CLASSTYPE) === 0) {
                        $fetchUsing[] = stdClass::class;
                    }
                }

                $statement->setFetchMode(...$fetchUsing);
            }

            yield from $statement;
        } finally {
            try {
                $statement?->closeCursor();
            } finally {
                --$this->sessionPinDepth;
            }
        }
    }

    /**
     * Configure the PDO prepared statement.
     */
    protected function prepared(PDOStatement $statement): PDOStatement
    {
        $statement->setFetchMode($this->fetchMode);

        if ($this->events?->hasListeners(StatementPrepared::class)) {
            $this->event(new StatementPrepared($this, $statement));
        }

        return $statement;
    }

    /**
     * Get the PDO connection to use for a select query.
     */
    protected function getPdoForSelect(bool $useReadPdo = true): PDO
    {
        return $useReadPdo ? $this->getReadPdo() : $this->getPdo();
    }

    /**
     * Execute an SQL statement and return the boolean result.
     */
    public function statement(string $query, array $bindings = []): bool
    {
        if ($this->runsStatementsDirectly ??= $this->inheritsStatementRunners()) {
            return $this->runStatement(self::KIND_STATEMENT, $query, $bindings);
        }

        return $this->run($query, $bindings, fn (string $query, array $bindings): bool => $this->executeStatement(
            self::KIND_STATEMENT,
            $query,
            $bindings,
        ));
    }

    /**
     * Run an SQL statement and get the number of rows affected.
     */
    public function affectingStatement(string $query, array $bindings = []): int
    {
        if ($this->runsStatementsDirectly ??= $this->inheritsStatementRunners()) {
            return $this->runStatement(self::KIND_AFFECTING_STATEMENT, $query, $bindings);
        }

        return $this->run($query, $bindings, fn (string $query, array $bindings): int => $this->executeStatement(
            self::KIND_AFFECTING_STATEMENT,
            $query,
            $bindings,
        ));
    }

    /**
     * Run a statement of the given kind as run() does, without a callback.
     *
     * Laravel hands every statement to run() as a closure. This is the same frame with the statement
     * called directly, which skips run() and runQueryCallback(), so only a class that inherits both uses it.
     *
     * @param self::KIND_* $kind
     * @param array<array-key, mixed> $bindings
     * @param array<array-key, mixed> $fetchUsing
     *
     * @throws CanceledException
     * @throws QueryException
     */
    private function runStatement(int $kind, string $query, array $bindings, bool $useReadPdo = true, array $fetchUsing = []): mixed
    {
        ++$this->sessionPinDepth;

        try {
            foreach ($this->beforeExecutingCallbacks as $beforeExecutingCallback) {
                $beforeExecutingCallback($query, $bindings, $this);
            }

            $start = hrtime(true) / 1e9;

            try {
                if (! $this->hasDriverResources()) {
                    $this->reconnectForQuery($query, $bindings);
                }

                try {
                    $result = $this->executeStatement($kind, $query, $bindings, $useReadPdo, $fetchUsing);
                } catch (Exception $exception) {
                    if (Coroutine::causedByCancellation($exception)) {
                        throw $exception;
                    }

                    ++$this->errorCount;

                    // Recovery is run()'s own: it retries a lost connection through the callback it is given.
                    $result = $this->handleQueryException(
                        $this->newQueryException($query, $bindings, $exception),
                        $query,
                        $bindings,
                        fn (string $query, array $bindings): mixed => $this->executeStatement($kind, $query, $bindings, $useReadPdo, $fetchUsing),
                    );
                }
            } catch (Throwable $exception) {
                $this->dispatchQueryFailed($query, $bindings, $start, $exception);

                throw $exception;
            }

            $this->logQuery($query, $bindings, $this->getElapsedTime($start));

            return $result;
        } finally {
            --$this->sessionPinDepth;
        }
    }

    /**
     * Prepare and execute a statement of the given kind against the PDO connection.
     *
     * @param self::KIND_* $kind
     * @param array<array-key, mixed> $bindings
     * @param array<array-key, mixed> $fetchUsing
     */
    private function executeStatement(int $kind, string $query, array $bindings, bool $useReadPdo = true, array $fetchUsing = []): mixed
    {
        if ($this->pretending()) {
            return match ($kind) {
                self::KIND_SELECT => [],
                self::KIND_CURSOR => null,
                self::KIND_STATEMENT => true,
                self::KIND_AFFECTING_STATEMENT => 0,
            };
        }

        if ($kind === self::KIND_SELECT || $kind === self::KIND_CURSOR) {
            // For select statements, we'll simply execute the query and return an array
            // of the database result set. Each element in the array will be a single
            // row from the database table, and will either be an array or objects.
            $statement = $this->prepared(
                $this->getPdoForSelect($useReadPdo)->prepare($query)
            );

            $this->bindValues($statement, $this->prepareBindings($bindings));

            $statement->execute();

            return $kind === self::KIND_SELECT ? $statement->fetchAll(...$fetchUsing) : $statement;
        }

        $statement = $this->getPdo()->prepare($query);

        $this->bindValues($statement, $this->prepareBindings($bindings));

        if ($kind === self::KIND_STATEMENT) {
            $this->recordsHaveBeenModified();

            return $statement->execute();
        }

        // For update or delete statements, we want to get the number of rows affected
        // by the statement and return that back to the developer. We'll first need
        // to execute the statement and then we'll use PDO to fetch the affected.
        $statement->execute();

        $this->recordsHaveBeenModified(
            ($count = $statement->rowCount()) > 0
        );

        return $count;
    }

    /**
     * Determine if this connection's class inherits the methods a statement run without a callback skips.
     */
    private function inheritsStatementRunners(): bool
    {
        return self::$inheritedStatementRunners[static::class] ??= (new ReflectionMethod($this, 'run'))->class === Connection::class
            && (new ReflectionMethod($this, 'runQueryCallback'))->class === Connection::class;
    }

    /**
     * Run a raw, unprepared query against the PDO connection.
     */
    public function unprepared(string $query): bool
    {
        return $this->run($query, [], function ($query) {
            if ($this->pretending()) {
                return true;
            }

            $this->recordsHaveBeenModified(
                $change = $this->getPdo()->exec($query) !== false
            );

            return $change;
        });
    }

    /**
     * Bind values to their parameters in the given statement.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function bindValues(PDOStatement $statement, array $bindings): void
    {
        foreach ($bindings as $key => $value) {
            $parameter = is_string($key) ? $key : $key + 1;

            // Integers and strings are nearly every binding, so they are bound before the other kinds are tested.
            if (is_int($value)) {
                $statement->bindValue($parameter, $value, PDO::PARAM_INT);
            } elseif (is_string($value)) {
                $statement->bindValue($parameter, $value, PDO::PARAM_STR);
            } elseif ($value instanceof BinaryParameter) {
                $statement->bindValue($parameter, $value->value, PDO::PARAM_LOB);
            } else {
                // Unlike Laravel's implicit PDO conversion, preserve float precision before binding as text.
                if (is_float($value) && is_finite($value)) {
                    $value = Number::toString($value);
                }

                $statement->bindValue($parameter, $value, is_resource($value) ? PDO::PARAM_LOB : PDO::PARAM_STR);
            }
        }
    }

    /**
     * Get the default database driver name.
     */
    protected function getDefaultDriverName(): string
    {
        return 'pdo';
    }

    /**
     * Escape a string value for safe SQL embedding.
     */
    protected function escapeString(string $value): string
    {
        // Quote through the session that executed the last query because quoting may depend
        // on its configuration, and resolving the other endpoint may open or reconfigure it.
        $pdo = $this->latestReadWriteTypeUsed() === 'write'
            ? $this->getPdo()
            : $this->getReadPdo();

        $escaped = $pdo->quote($value);

        if ($escaped === false) {
            throw new RuntimeException('The database connection could not escape the given value.');
        }

        return $escaped;
    }

    /**
     * Determine if the given exception was thrown by the database driver.
     */
    protected function isDriverError(Exception $exception): bool
    {
        // Error handlers convert native PDO and mysqlnd warnings into ErrorException.
        return $exception instanceof PDOException
            || ($exception instanceof ErrorException && Str::startsWith($exception->getMessage(), [
                'PDO::',
                'PDOStatement::',
                'Packets out of order. Expected',
                'Error while sending',
            ]));
    }

    /**
     * Get the last inserted ID.
     */
    public function getLastInsertId(?string $sequence = null): int|string
    {
        return $this->getLastInsertIdFrom($this->getPdo(), $sequence);
    }

    /**
     * Get the last inserted ID from the given PDO connection.
     */
    protected function getLastInsertIdFrom(PDO $pdo, ?string $sequence = null): int|string
    {
        $lastInsertId = $pdo->lastInsertId($sequence);

        if ($lastInsertId === false) {
            throw new RuntimeException('The database driver could not retrieve the last insert ID.');
        }

        return $lastInsertId;
    }

    /**
     * Get the current synchronized PDO connection.
     */
    public function getPdo(): PDO
    {
        $this->latestReadWriteTypeRetrieved = 'write';

        if (static::$sessionConfigurators === []) {
            // The session map is created the first time a session in this worker is configured or marked
            // unknown and is kept from then on, so until that happens an open handle needs no check.
            if ($this->pdo instanceof PDO && static::$physicalSessionStates === null) {
                return $this->pdo;
            }

            $pdo = $this->resolvePdo();

            // Transaction and cleanup failures can invalidate a PDO even without session configurators.
            if (! static::sessionStateIsUnknown($pdo)) {
                return $pdo;
            }

            // Replacement must release the old handle through the setters, not this frame.
            unset($pdo);
        }

        return $this->synchronizeSession(read: false);
    }

    /**
     * Get the current PDO parameter without resolving, reconnecting, or synchronizing session state.
     */
    public function getRawPdo(): PDO|Closure|null
    {
        return $this->pdo;
    }

    /**
     * Get the current synchronized PDO connection used for reading.
     */
    public function getReadPdo(): PDO
    {
        // Without a read handle every read ends on the write handle, whichever role it would be given.
        if ($this->readPdo === null || $this->resolveReadWriteType() === 'write') {
            return $this->getPdo();
        }

        if (static::$sessionConfigurators === []) {
            if ($this->readPdo instanceof PDO && static::$physicalSessionStates === null) {
                return $this->readPdo;
            }

            $pdo = $this->resolveReadPdo();

            if (! static::sessionStateIsUnknown($pdo)) {
                return $pdo;
            }

            unset($pdo);
        }

        return $this->synchronizeSession(read: true);
    }

    /**
     * Get the current read PDO parameter without resolving, reconnecting, or synchronizing session state.
     */
    public function getRawReadPdo(): PDO|Closure|null
    {
        return $this->readPdo;
    }

    // Laravel's direct-PDO methods, including getDirectPdo(), are intentionally omitted.
    // Direct endpoints use named connections so their pools own the handles and cleanup;
    // migrations select that connection through migrations_connection.

    /**
     * Resolve the current write PDO without synchronizing session state.
     */
    final protected function resolvePdo(): PDO
    {
        if ($this->pdo instanceof Closure) {
            return $this->pdo = call_user_func($this->pdo);
        }

        // @phpstan-ignore return.type (a disconnected connection fails on the return type)
        return $this->pdo;
    }

    /**
     * Resolve the current read PDO without synchronizing session state.
     */
    final protected function resolveReadPdo(): PDO
    {
        if ($this->readPdo instanceof Closure) {
            return $this->readPdo = call_user_func($this->readPdo);
        }

        if ($this->readPdo instanceof PDO) {
            return $this->readPdo;
        }

        $this->latestReadWriteTypeRetrieved = 'write';

        return $this->resolvePdo();
    }

    /**
     * Resolve a physical handle without applying caller-specific session state.
     *
     * @internal
     */
    public function resolveRawPdo(bool $read = false): PDO
    {
        return $read ? $this->resolveReadPdo() : $this->resolvePdo();
    }

    /**
     * Adopt resolved handles and endpoint metadata without changing caller state.
     *
     * @internal
     */
    public function attachPdoResources(self $source): void
    {
        if ($source->pdo instanceof PDO) {
            $this->pdo = $source->pdo;
        }

        if ($source->readPdo instanceof PDO) {
            $this->readPdo = $source->readPdo;
        }

        $this->config = $source->config;
        $this->readConnectionConfig = $source->readConnectionConfig;
    }

    /**
     * Restore lazy resolvers after returning the physical resources to their owner.
     *
     * @param Closure(): PDO $pdo
     * @param null|Closure(): PDO $readPdo
     *
     * @internal
     */
    public function detachPdoResources(Closure $pdo, ?Closure $readPdo): void
    {
        if ($this->foreignKeyConstraintSuppressionDepth > 0) {
            $this->markCurrentSessionStateUnknown();
        }

        $this->pdo = $pdo;
        $this->readPdo = $readPdo;
        $this->supportsSkipLocked = null;
        $this->maxBindings = null;
    }

    /**
     * Drop what holds the connection in a reference cycle once its lease has ended.
     *
     * @param Closure(): never $unavailable
     *
     * @internal
     */
    public function endLease(Closure $unavailable): void
    {
        // Reads fall back to the write resolver, so the read handle is only dropped.
        $this->detachPdoResources($unavailable, null);

        parent::endLease($unavailable);
    }

    /**
     * Synchronize the desired state for a physical database session.
     */
    protected function synchronizeSession(bool $read): PDO
    {
        // With a configurator registered this runs for every handle a statement asks for, so an open handle
        // and its state are read here without the calls that resolve them.
        $pdo = $read ? $this->readPdo : $this->pdo;

        if (! $pdo instanceof PDO) {
            $pdo = $read ? $this->resolveReadPdo() : $this->resolvePdo();
        }

        $states = static::$physicalSessionStates ??= new WeakMap;
        $sessionState = $states[$pdo] ??= new PhysicalSessionState;

        if ($sessionState->configuring) {
            $this->markSessionStateUnknown($pdo);

            throw new RuntimeException('Reentrant database session configuration is not allowed.');
        }

        if ($sessionState->unknown) {
            $sessionState->configuring = true;

            try {
                unset($pdo);
                $pdo = $this->replaceUnknownSession($read);
            } finally {
                $sessionState->configuring = false;
            }

            $sessionState = static::physicalSessionState($pdo);

            if ($sessionState->configuring) {
                $this->markSessionStateUnknown($pdo);

                throw new RuntimeException('Reentrant database session configuration is not allowed.');
            }
        }

        $sessionState->configuring = true;

        try {
            foreach (static::$sessionConfigurators as $index => $configurator) {
                $desiredState = $configurator->state($this);

                if ($desiredState === null
                    || ($sessionState->appliedStates[$index] ?? null) === $desiredState) {
                    continue;
                }

                try {
                    $configurator->apply($pdo, $desiredState, $this);

                    if ($sessionState->unknown) {
                        throw new RuntimeException('Database session state became unknown during configuration.');
                    }
                } catch (Throwable $exception) {
                    $sessionState->appliedStates = [];
                    $sessionState->unknown = true;

                    throw $exception;
                }

                $sessionState->appliedStates[$index] = $desiredState;
            }

            if ($sessionState->unknown) {
                throw new RuntimeException('Database session state became unknown during configuration.');
            }
        } finally {
            $sessionState->configuring = false;
        }

        return $pdo;
    }

    /**
     * Replace a physical session whose state can no longer be trusted.
     */
    protected function replaceUnknownSession(bool $read): PDO
    {
        if ($this->transactions > 0) {
            throw new RuntimeException('Database session state is unknown within an active transaction.');
        }

        $this->reconnect();

        $replacement = $read
            ? $this->resolveReadPdo()
            : $this->resolvePdo();

        if (static::sessionStateIsUnknown($replacement)) {
            throw new RuntimeException('Database session state remains unknown after reconnecting.');
        }

        return $replacement;
    }

    /**
     * Get the state holder for a physical database session.
     */
    protected static function physicalSessionState(PDO $pdo): PhysicalSessionState
    {
        $states = static::$physicalSessionStates ??= new WeakMap;

        return $states[$pdo] ??= new PhysicalSessionState;
    }

    /**
     * Determine whether a physical database session has unknown state.
     */
    protected static function sessionStateIsUnknown(PDO $pdo): bool
    {
        return static::$physicalSessionStates !== null
            && isset(static::$physicalSessionStates[$pdo])
            && static::$physicalSessionStates[$pdo]->unknown;
    }

    /**
     * Invalidate the states remembered for a physical database session.
     */
    protected function invalidateSessionState(PDO $pdo): void
    {
        if (static::$physicalSessionStates !== null
            && isset(static::$physicalSessionStates[$pdo])) {
            static::$physicalSessionStates[$pdo]->appliedStates = [];
        }
    }

    /**
     * Mark a physical database session's state as unknown.
     */
    protected function markSessionStateUnknown(PDO $pdo): void
    {
        $sessionState = static::physicalSessionState($pdo);
        $sessionState->appliedStates = [];
        $sessionState->unknown = true;
    }

    /**
     * Mark the current write session's state as unknown.
     *
     * @internal
     */
    public function markCurrentSessionStateUnknown(): void
    {
        $pdo = $this->getRawPdo();

        if (! $pdo instanceof PDO) {
            // Cleanup must not resolve a lazy connection merely to invalidate a session that does not yet exist.
            return;
        }

        $this->markSessionStateUnknown($pdo);
    }

    /**
     * Execute an internal physical-session statement.
     *
     * @internal
     */
    public function executeSessionStatement(string $sql): void
    {
        $pdo = $this->getPdo();

        try {
            $pdo->exec($sql);
        } catch (Throwable $exception) {
            $this->markSessionStateUnknown($pdo);

            throw $exception;
        }
    }

    /**
     * Determine whether an open PDO has unknown session state.
     */
    private function hasUnknownSessionState(): bool
    {
        if (static::$physicalSessionStates === null) {
            return false;
        }

        $writePdo = $this->getRawPdo();

        if ($writePdo instanceof PDO
            && static::sessionStateIsUnknown($writePdo)) {
            return true;
        }

        $readPdo = $this->getRawReadPdo();

        return $readPdo instanceof PDO
            && static::sessionStateIsUnknown($readPdo);
    }

    /**
     * Determine whether the connection may be reused.
     *
     * @internal
     */
    public function isReusable(): bool
    {
        return ! $this->hasUnknownSessionState();
    }

    /**
     * Determine whether the connection has driver resources.
     */
    protected function hasDriverResources(): bool
    {
        return $this->pdo instanceof PDO || $this->pdo instanceof Closure;
    }

    /**
     * Set the PDO connection.
     *
     * @return $this
     */
    public function setPdo(PDO|Closure|null $pdo): static
    {
        $this->transactions = 0;
        $this->supportsSkipLocked = null;
        $this->maxBindings = null;

        // A dead PDO may warn during destruction; that must not interrupt replacement.
        @$this->pdo = $pdo;

        return $this;
    }

    /**
     * Set the PDO connection used for reading.
     *
     * @return $this
     */
    public function setReadPdo(PDO|Closure|null $pdo): static
    {
        // Suppress only handle destruction, leaving callbacks and rollback errors visible.
        @$this->readPdo = $pdo;

        return $this;
    }

    /**
     * Set the read PDO connection configuration.
     *
     * @param array<string, mixed> $config
     * @return $this
     */
    public function setReadPdoConfig(#[SensitiveParameter] array $config): static
    {
        $this->readConnectionConfig = $config;

        return $this;
    }

    /**
     * Forget the driver resources without performing physical cleanup.
     */
    protected function forgetDriverResources(): void
    {
        $this->setPdo(null)->setReadPdo(null);
    }

    /**
     * Disconnect the driver resources.
     */
    protected function disconnectDriverResources(): void
    {
        $pdo = $this->getRawPdo();
        $readPdo = $this->getRawReadPdo();
        $exception = null;

        try {
            foreach ($readPdo === $pdo ? [$pdo] : [$pdo, $readPdo] as $handle) {
                if (! $handle instanceof PDO) {
                    continue;
                }

                try {
                    if ($handle->inTransaction()) {
                        $handle->rollBack();
                        $this->invalidateSessionState($handle);
                    }
                } catch (Throwable $throwable) {
                    $this->markSessionStateUnknown($handle);

                    if (! $this->causedByLostConnection($throwable)) {
                        $exception = Coroutine::preferCancellation($exception, $throwable);
                    }
                }
            }
        } finally {
            unset($pdo, $readPdo, $handle);
            $this->forgetDriverResources();
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Refresh the PDO resources from a fresh connection.
     */
    protected function replaceDriverResources(Connection $fresh): void
    {
        /** @var self $fresh */
        try {
            $fresh->getPdo();
            $fresh->getReadPdo();

            $pdo = $fresh->getRawPdo();
            $readPdo = $fresh->getRawReadPdo();
        } finally {
            // Its grammar retains the temporary connection until cyclic GC runs.
            $fresh->setPdo(null)->setReadPdo(null);
        }

        $database = $fresh->database;
        $configuredDatabase = $fresh->configuredDatabase;
        $tablePrefix = $fresh->tablePrefix;
        $configuredTablePrefix = $fresh->configuredTablePrefix;
        $config = $fresh->config;
        $readConnectionConfig = $fresh->readConnectionConfig;

        // Keep the current generation intact until both replacement handles
        // are ready so a failed refresh cannot leave a partial connection.
        try {
            $this->disconnect();
        } finally {
            // Disconnect always forgets the old handles, even when cleanup throws.
            $this->setPdo($pdo)->setReadPdo($readPdo);
            $this->database = $database;
            $this->configuredDatabase = $configuredDatabase;
            $this->tablePrefix = $tablePrefix;
            $this->configuredTablePrefix = $configuredTablePrefix;
            $this->config = $config;
            $this->readConnectionConfig = $readConnectionConfig;
            $this->latestReadWriteTypeRetrieved = null;
        }
    }

    /**
     * Determine whether the already-open PDO resources are responsive.
     *
     * @internal
     */
    public function ping(): bool
    {
        // Known session configuration is memoized by physical PDO across clean
        // releases. Pool maintenance must remain session-state-neutral.
        $writePdo = $this->getRawPdo();
        $readPdo = $this->getRawReadPdo();
        $pdos = [];

        if ($writePdo instanceof PDO) {
            $pdos[] = $writePdo;
        }

        if ($readPdo instanceof PDO && $readPdo !== $writePdo) {
            $pdos[] = $readPdo;
        }

        try {
            foreach ($pdos as $pdo) {
                $statement = $pdo->query('SELECT 1');

                if ($statement === false) {
                    return false;
                }

                $statement->closeCursor();
            }

            return true;
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return false;
        }
    }

    /**
     * Determine whether the connection has an active physical transaction.
     */
    public function inTransaction(): bool
    {
        return $this->pdo instanceof PDO && $this->pdo->inTransaction();
    }

    /**
     * Determine whether either open PDO handle has an active transaction.
     *
     * @internal
     */
    public function hasPhysicalTransaction(): bool
    {
        return $this->inTransaction()
            || ($this->readPdo instanceof PDO
                && $this->readPdo !== $this->pdo
                && $this->readPdo->inTransaction());
    }

    /**
     * Run the statement to start a new transaction.
     */
    protected function executeBeginTransactionStatement(): void
    {
        $this->getPdo()->beginTransaction();
    }

    /**
     * Create a save point within the database.
     *
     * @throws Throwable
     */
    protected function createSavepoint(): void
    {
        $this->resolvePdo()->exec(
            $this->getQueryGrammar()->compileSavepoint('trans' . ($this->transactions + 1))
        );
    }

    /**
     * Commit the active physical transaction.
     */
    protected function performCommit(): void
    {
        $pdo = $this->resolvePdo();

        try {
            $pdo->commit();
        } catch (Throwable $exception) {
            $this->invalidateSessionState($pdo);

            if (! $this->causedByLostConnection($exception)
                && ! $this->causedByConcurrencyError($exception)) {
                $this->markSessionStateUnknown($pdo);
            }

            throw $exception;
        }
    }

    /**
     * Perform a rollback within the database.
     *
     * @throws Throwable
     */
    protected function performRollBack(int $toLevel): void
    {
        $pdo = $this->resolvePdo();

        try {
            if ($toLevel === 0) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } elseif ($this->getQueryGrammar()->supportsSavepoints()) {
                $pdo->exec(
                    $this->getQueryGrammar()->compileSavepointRollBack('trans' . ($toLevel + 1))
                );
            }
        } catch (Throwable $exception) {
            if (! $this->causedByLostConnection($exception)) {
                $this->markSessionStateUnknown($pdo);
            }

            throw $exception;
        } finally {
            $this->invalidateSessionState($pdo);
        }
    }

    /**
     * Get the server version for the connection.
     */
    public function getServerVersion(): string
    {
        return $this->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
    }

    /**
     * Determine whether the server supports skipping locked rows.
     */
    public function supportsSkipLocked(): bool
    {
        return $this->supportsSkipLocked ??= $this->resolveSupportsSkipLocked();
    }

    /**
     * Resolve whether the server supports skipping locked rows.
     */
    protected function resolveSupportsSkipLocked(): bool
    {
        return false;
    }

    /**
     * Get the maximum number of bindings supported by one statement.
     *
     * @return positive-int
     */
    public function maxBindings(): int
    {
        return $this->maxBindings ??= $this->resolveMaxBindings();
    }

    /**
     * Resolve the maximum number of bindings supported by one statement.
     *
     * @return positive-int
     */
    protected function resolveMaxBindings(): int
    {
        return self::DEFAULT_MAX_BINDINGS;
    }

    /**
     * Register a database session configurator.
     *
     * The configurator persists in a static property for the worker lifetime and
     * runs on every subsequent synchronized PDO hand-out across all coroutines.
     */
    #[BootOnly]
    public static function configureSessionUsing(SessionConfigurator $configurator): void
    {
        static::$sessionConfigurators[] = $configurator;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        parent::flushState();

        static::$sessionConfigurators = [];
        static::$physicalSessionStates = null;
        self::$inheritedStatementRunners = [];
        self::$defaultRowFetching = [];
    }
}
