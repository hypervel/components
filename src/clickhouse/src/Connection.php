<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse;

use Closure;
use Exception;
use Generator;
use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\ByteStream;
use Hypervel\ClickHouse\Client\ChunkStream;
use Hypervel\ClickHouse\Client\Endpoint;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\JsonEachRowEncoder;
use Hypervel\ClickHouse\Client\MultipartEncoder;
use Hypervel\ClickHouse\Client\PacketReader;
use Hypervel\ClickHouse\Client\Request;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\Response;
use Hypervel\ClickHouse\Client\StreamContext;
use Hypervel\ClickHouse\Client\Transport;
use Hypervel\ClickHouse\Client\UploadReader;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Events\QueryCompleted;
use Hypervel\ClickHouse\Exceptions\AmbiguousWriteException;
use Hypervel\ClickHouse\Exceptions\ClickHouseException;
use Hypervel\ClickHouse\Exceptions\ConnectionException;
use Hypervel\ClickHouse\Exceptions\QueryException;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\Grammar;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\ClickHouse\Query\InsertResult;
use Hypervel\ClickHouse\Query\Processor;
use Hypervel\ClickHouse\Query\Progress;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\RawStream;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Query\ResultStream;
use Hypervel\ClickHouse\Schema\Builder as SchemaBuilder;
use Hypervel\ClickHouse\Schema\Grammar as SchemaGrammar;
use Hypervel\ClickHouse\Schema\SchemaState;
use Hypervel\Contracts\Database\Query\Expression as ExpressionContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection as BaseConnection;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\LeasableConnection;
use Hypervel\Database\Query\Builder as BaseQueryBuilder;
use Hypervel\Database\Query\Grammars\Grammar as BaseQueryGrammar;
use Hypervel\Database\Query\Processors\Processor as BaseProcessor;
use Hypervel\Database\QueryException as BaseQueryException;
use Hypervel\Database\Schema\Grammars\Grammar as BaseSchemaGrammar;
use Hypervel\Database\StreamClosedException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;
use stdClass;
use Throwable;
use UnitEnum;
use WeakMap;

use function array_chunk;
use function array_combine;
use function array_diff_key;
use function array_flip;
use function array_keys;
use function array_map;
use function array_unique;
use function count;
use function Hypervel\Support\enum_value;
use function is_array;
use function iterator_to_array;
use function parse_url;
use function preg_match;
use function strtr;

class Connection extends BaseConnection implements LeasableConnection
{
    /**
     * Await distributed command execution and honor Replicated database synchronization.
     * The operation supplies its replica policy; its query/HTTP timeout bounds waiting.
     */
    public const array DDL_COMPLETION_SETTINGS = [
        'distributed_ddl_output_mode' => 'none',
        'distributed_ddl_task_timeout' => -1,
        'database_replicated_enforce_synchronous_settings' => 1,
    ];

    /** @var null|Grammar */
    protected ?BaseQueryGrammar $queryGrammar = null;

    /** @var null|SchemaGrammar */
    protected ?BaseSchemaGrammar $schemaGrammar = null;

    /** @var Processor */
    protected BaseProcessor $postProcessor;

    protected ?Transport $readTransport = null;

    protected ?Transport $writeTransport = null;

    /** @var null|WeakMap<StreamContext, true> */
    protected ?WeakMap $activeStreams = null;

    /** @var null|(object{id: string, timeout: int, established: bool}&stdClass) */
    protected ?stdClass $session = null;

    /**
     * Resolve the pooled connection owning the transports of a leased connection.
     *
     * @var null|Closure(): self
     */
    protected ?Closure $physical = null;

    protected bool $writeEndpointsVary = false;

    private bool $detachedReadEndpoint = false;

    /**
     * Create a protocol connection with validated, unopened endpoint candidates.
     */
    public function __construct(
        #[SensitiveParameter]
        array $config,
        protected ?EndpointSelector $selector,
        protected readonly RequestCompiler $compiler,
        protected readonly BinaryJsonDecoder $json,
        protected readonly ValueDecoder $values,
    ) {
        if ($selector !== null) {
            $config['database'] = $selector->database;
        }

        parent::__construct($config['database'], $config['prefix'] ?? '', $config);
    }

    /**
     * Create a caller-owned connection that uses this connection's transports while it holds them.
     */
    public function newLeasedConnection(Closure $physical): static
    {
        $connection = new static($this->config, null, $this->compiler, $this->json, $this->values);
        $connection->physical = $physical;
        $connection->detachedReadEndpoint = $this->hasConfiguredReadEndpoint();
        $connection->writeEndpointsVary = count(array_unique(array_map(
            static fn (Endpoint $endpoint): string => $endpoint->url(),
            // @phpstan-ignore property.nonObject (a physical connection has a selector until it is disconnected, and callers reconnect it first)
            $this->selector->write,
        ))) > 1;

        return $connection;
    }

    /**
     * Create the query grammar with the execution compiler's binding rules.
     */
    protected function getDefaultQueryGrammar(): Grammar
    {
        return new Grammar($this, $this->compiler);
    }

    /**
     * Create the grammar used by native schema and parallel-database operations.
     */
    protected function getDefaultSchemaGrammar(): SchemaGrammar
    {
        return new SchemaGrammar($this);
    }

    /**
     * Create the processor for native schema metadata and ordinary query results.
     */
    protected function getDefaultPostProcessor(): Processor
    {
        return new Processor($this->json);
    }

    /**
     * Get the query grammar used by the connection.
     */
    public function getQueryGrammar(): Grammar
    {
        return $this->queryGrammar ??= $this->getDefaultQueryGrammar();
    }

    /**
     * Get the schema grammar without initializing it.
     */
    public function getSchemaGrammar(): ?SchemaGrammar
    {
        return $this->schemaGrammar;
    }

    /**
     * Get the query and schema metadata processor.
     */
    public function getPostProcessor(): Processor
    {
        return $this->postProcessor;
    }

    /**
     * Get the native schema and mutation inspection builder.
     */
    public function getSchemaBuilder(): SchemaBuilder
    {
        if ($this->schemaGrammar === null) {
            $this->useDefaultSchemaGrammar();
        }

        return new SchemaBuilder($this);
    }

    /**
     * Dump and restore schemas through the existing HTTP connection.
     */
    public function getSchemaState(?Filesystem $files = null, ?callable $processFactory = null): SchemaState
    {
        return new SchemaState($this, $files, $processFactory);
    }

    /**
     * Begin a fluent ClickHouse query against a table.
     */
    public function table(Closure|BaseQueryBuilder|EloquentBuilder|Relation|ExpressionContract|UnitEnum|string $table, ?string $as = null): Builder
    {
        if ($table instanceof UnitEnum) {
            $table = (string) enum_value($table);
        }

        return $this->query()->from($table, $as);
    }

    /**
     * Begin a fluent ClickHouse query.
     */
    public function query(): Builder
    {
        return new Builder($this, $this->getQueryGrammar(), $this->getPostProcessor());
    }

    /**
     * Preserve native values until the operation resolves their declared types.
     */
    public function prepareBindings(array $bindings): array
    {
        return $bindings;
    }

    /**
     * Run a select statement and return its object rows.
     */
    public function select(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array
    {
        if ($fetchUsing !== []) {
            throw new LogicException('ClickHouse returns object rows and does not support PDO fetch modes. Use result() or streamFormat() for other representations.');
        }

        return $this->selectResult($query, $bindings, $useReadPdo)->rows()->all();
    }

    /**
     * Run a select statement and retain its completed analytical metadata.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function selectResult(string $sql, array $bindings = [], bool $useReadPdo = true, ?QueryOptions $options = null): Result
    {
        $options ??= QueryOptions::make();
        $context = new StreamContext(new Response($options->queryId ?? (string) Str::uuid7()));
        $completed = null;
        $rows = $this->run($sql, $bindings, function (string $sql, array $bindings) use ($context, $useReadPdo, $options, &$completed): array {
            if ($this->pretending()) {
                return [];
            }

            $execution = $this->executeQuery(
                $this->compiler->compile($sql, $bindings),
                $bindings,
                $context,
                $options,
                true,
                $useReadPdo,
                buffered: true,
            );
            $rows = iterator_to_array($execution);
            $completed = $execution->getReturn();

            return $rows;
        });

        if ($completed !== null) {
            $this->events?->dispatch($completed);
        }

        return $this->result($context->response, $rows);
    }

    /**
     * Defer a select statement until its single-use row stream is advanced.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function selectStream(string $sql, array $bindings = [], bool $useReadPdo = true, ?QueryOptions $options = null): ResultStream
    {
        $options ??= QueryOptions::make();
        $context = new StreamContext(new Response($options->queryId ?? (string) Str::uuid7()));

        return new ResultStream($context, fn (): Generator => $this->runQueryStream($sql, $bindings, $context, $options, $useReadPdo));
    }

    /**
     * Run a select statement through the framework's lazy cursor surface.
     *
     * @return Generator<int, stdClass>
     */
    public function cursor(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): Generator
    {
        if ($fetchUsing !== []) {
            throw new LogicException('ClickHouse returns object rows and does not support PDO fetch modes. Use result() or streamFormat() for other representations.');
        }

        yield from $this->selectStream($query, $bindings, $useReadPdo);
    }

    /**
     * Export binary chunks in a native format without replaying partial output.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function streamFormat(string $sql, string $format, array $bindings = [], bool $useReadPdo = true, ?QueryOptions $options = null): RawStream
    {
        $this->ensureFormatName($format);

        $options ??= QueryOptions::make();
        $context = new StreamContext(new Response($options->queryId ?? (string) Str::uuid7()));

        return new RawStream($context, fn (): Generator => $this->runQueryStream($sql, $bindings, $context, $options, $useReadPdo, $format));
    }

    /**
     * Dispatch stream completion only after the framework's successful lifecycle.
     *
     * @param array<array-key, mixed> $bindings
     * @return ($format is null ? Generator<int, stdClass> : Generator<int, string>)
     */
    protected function runQueryStream(string $sql, array $bindings, StreamContext $context, QueryOptions $options, bool $useReadPdo, ?string $format = null): Generator
    {
        $completed = null;

        yield from $this->runStreaming(
            $sql,
            $bindings,
            function (string $sql, array $bindings) use ($context, $options, $useReadPdo, $format, &$completed): Generator {
                if ($this->pretending()) {
                    return;
                }

                $completed = yield from $this->executeQuery($this->compiler->compile($sql, $bindings), $bindings, $context, $options, true, $useReadPdo, format: $format);
            },
        );

        if ($completed !== null) {
            $this->events?->dispatch($completed);
        }
    }

    /**
     * Execute a bound statement and retain its completion metadata.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function statementResult(string $sql, array $bindings = [], ?QueryOptions $options = null): Result
    {
        return $this->runStatement($sql, $bindings, $options ?? QueryOptions::make());
    }

    /**
     * Execute a SQL insert with explicit acknowledgement policy and no replay.
     *
     * @param array<array-key, mixed> $bindings
     */
    public function insertResult(string $sql, array $bindings = [], ?QueryOptions $options = null, ?InsertOptions $insertOptions = null): Result
    {
        return $this->runStatement($sql, $bindings, $options ?? QueryOptions::make(), insertOptions: $insertOptions ?? InsertOptions::make());
    }

    /**
     * Insert through the native database API and wait for completion.
     */
    public function insert(string $query, array $bindings = []): bool
    {
        $this->insertResult($query, $bindings);

        return true;
    }

    /**
     * Insert finite rows while preserving execution-hook binding visibility.
     *
     * @param list<string> $columns
     * @param array<array-key, array<array-key, mixed>> $rows
     */
    public function insertBatch(string $sql, array $columns, array $rows, ?QueryOptions $options = null): bool
    {
        $options ??= QueryOptions::make();

        if ($options->externalTables !== []) {
            throw new InvalidArgumentException('Row uploads cannot include external tables. Use externalTable(...)->insertUsing(...) instead.');
        }

        $originalBindings = [];

        foreach ($rows as $row) {
            foreach ($row as $value) {
                $originalBindings[] = $value;
            }
        }

        $context = new StreamContext(new Response($options->queryId ?? (string) Str::uuid7()));
        $completed = null;
        $this->run($sql, $originalBindings, function (string $sql, array $bindings) use ($rows, $columns, $originalBindings, $context, $options, &$completed): bool {
            if ($this->pretending()) {
                return true;
            }

            if ($bindings !== $originalBindings) {
                $columnKeys = array_flip($columns);

                foreach ($rows as $row) {
                    if (count($row) !== count($columnKeys) || array_diff_key($row, $columnKeys) !== []) {
                        throw new InvalidArgumentException('Every insert row must contain exactly the same column keys.');
                    }
                }

                if (count($bindings) !== count($originalBindings)) {
                    throw new InvalidArgumentException('Row-format execution hooks may replace binding values but cannot change their number.');
                }

                // @phpstan-ignore argument.type (changed bindings of equal length need at least one column)
                $chunks = array_chunk($bindings, count($columns));
                $index = 0;

                foreach ($rows as $key => $row) {
                    // Binding order follows each supplied row; encoding uses the fixed column order.
                    $rows[$key] = array_combine(array_keys($row), $chunks[$index++]);
                }
            }

            $input = new JsonEachRowEncoder($rows, $columns);
            $execution = $this->executeQuery(
                new Request($sql, $sql),
                $bindings,
                $context,
                $options,
                false,
                false,
                buffered: true,
                insertOptions: InsertOptions::make(),
                input: $input,
            );
            iterator_to_array($execution);
            $completed = $execution->getReturn();
            $this->recordsHaveBeenModified();

            return true;
        });

        if ($completed !== null) {
            $this->events?->dispatch($completed);
        }

        return true;
    }

    /**
     * Stream rows with explicit acknowledgement and deduplication policy.
     *
     * @param Closure(): iterable<array-key, array<array-key, mixed>>|iterable<array-key, array<array-key, mixed>> $rows
     * @param list<string> $columns
     */
    public function insertRows(string $sql, iterable|Closure $rows, array $columns = [], ?InsertOptions $insertOptions = null, ?QueryOptions $options = null): InsertResult
    {
        $insertOptions ??= InsertOptions::make();

        return $this->runUpload(
            $sql,
            static fn (): JsonEachRowEncoder => new JsonEachRowEncoder($rows instanceof Closure ? $rows() : $rows, $columns, $insertOptions->mapsAsPairs),
            'JSONEachRow',
            $insertOptions,
            $options ?? QueryOptions::make(),
            replayable: is_array($rows) || $rows instanceof Closure,
            recreate: $rows instanceof Closure,
        );
    }

    /**
     * Stream rows and return only their asynchronous acceptance query ID.
     *
     * @param Closure(): iterable<array-key, array<array-key, mixed>>|iterable<array-key, array<array-key, mixed>> $rows
     * @param list<string> $columns
     */
    public function insertRowsWithoutWaiting(string $sql, iterable|Closure $rows, array $columns = [], ?InsertOptions $insertOptions = null, ?QueryOptions $options = null): string
    {
        $insertOptions ??= InsertOptions::make();

        if ($insertOptions->synchronous) {
            throw new InvalidArgumentException('An insert without waiting cannot use synchronous options.');
        }

        return $this->runUpload(
            $sql,
            static fn (): JsonEachRowEncoder => new JsonEachRowEncoder($rows instanceof Closure ? $rows() : $rows, $columns, $insertOptions->mapsAsPairs),
            'JSONEachRow',
            $insertOptions,
            $options ?? QueryOptions::make(),
            replayable: false,
            recreate: false,
            wait: false,
        )->queryId();
    }

    /**
     * Upload caller-owned bytes in the format declared by the SQL prefix.
     *
     * @param Closure(): iterable<array-key, string>|iterable<array-key, string>|resource $source
     */
    public function insertFormat(string $sql, mixed $source, string $format, ?InsertOptions $insertOptions = null, ?QueryOptions $options = null): InsertResult
    {
        $this->ensureFormatName($format);

        return $this->runUpload(
            $sql,
            static fn (): ByteStream => new ByteStream($source instanceof Closure ? $source() : $source),
            $format,
            $insertOptions ?? InsertOptions::make(),
            $options ?? QueryOptions::make(),
            replayable: is_array($source) || $source instanceof Closure,
            recreate: $source instanceof Closure,
        );
    }

    /**
     * Validate a native format name before preparing sources or opening endpoints.
     */
    protected function ensureFormatName(string $format): void
    {
        if (! preg_match('/\A[A-Za-z][A-Za-z0-9_]*\z/', $format)) {
            throw new InvalidArgumentException('A ClickHouse format must be a native format name.');
        }
    }

    /**
     * Prepare bulk input after hooks and keep it out of query bindings and snapshots.
     *
     * @param Closure(): iterable<array-key, string> $prepare
     */
    protected function runUpload(string $sql, Closure $prepare, string $format, InsertOptions $insertOptions, QueryOptions $options, bool $replayable, bool $recreate, bool $wait = true): InsertResult
    {
        if ($options->externalTables !== []) {
            throw new InvalidArgumentException('Row uploads cannot include external tables. Use externalTable(...)->insertUsing(...) instead.');
        }

        $context = new StreamContext(new Response($options->queryId ?? (string) Str::uuid7()));
        $completed = null;
        $this->run($sql, [], function (string $sql, array $bindings) use ($prepare, $format, $insertOptions, $options, $replayable, $recreate, $wait, $context, &$completed): void {
            if ($this->pretending()) {
                return;
            }

            if ($bindings !== []) {
                throw new InvalidArgumentException('Bulk upload execution hooks may change SQL but cannot add bindings.');
            }

            $execution = $this->executeQuery(
                new Request($sql, $sql),
                [],
                $context,
                $options,
                false,
                false,
                buffered: true,
                insertOptions: $insertOptions,
                input: $recreate ? $prepare : $prepare(),
                inputFormat: $format,
                replayableInput: $replayable,
                waitForInsert: $wait,
            );
            iterator_to_array($execution);
            $completed = $execution->getReturn();
            $this->recordsHaveBeenModified();
        });

        if ($completed !== null) {
            $this->events?->dispatch($completed);
        }

        return new InsertResult($context->response->queryId, $context->response->summary(), $wait && $context->response->completed, $context->retried);
    }

    /**
     * Execute a bound write statement without replay.
     */
    public function statement(string $query, array $bindings = []): bool
    {
        $this->statementResult($query, $bindings);

        return true;
    }

    /**
     * Return the server's written-row counter without substituting scanned rows.
     */
    public function affectingStatement(string $query, array $bindings = []): int
    {
        return $this->statementResult($query, $bindings)->summary()->writtenRows;
    }

    /**
     * Execute trusted SQL without discovering or resolving placeholders.
     */
    public function unprepared(string $query, ?QueryOptions $options = null): bool
    {
        $this->runStatement($query, [], $options ?? QueryOptions::make(), unprepared: true);

        return true;
    }

    /**
     * Run a write through the same hooks, diagnostics, and response lifecycle.
     *
     * @param array<array-key, mixed> $bindings
     */
    protected function runStatement(string $sql, array $bindings, QueryOptions $options, bool $unprepared = false, ?InsertOptions $insertOptions = null): Result
    {
        $context = new StreamContext(new Response($options->queryId ?? (string) Str::uuid7()));
        $completed = null;
        $rows = $this->run($sql, $bindings, function (string $sql, array $bindings) use ($context, $options, $unprepared, $insertOptions, &$completed): array {
            if ($this->pretending()) {
                return [];
            }

            $request = $unprepared ? new Request($sql, $sql) : $this->compiler->compile($sql, $bindings);
            $execution = $this->executeQuery($request, $bindings, $context, $options, false, false, buffered: true, insertOptions: $insertOptions);
            $rows = iterator_to_array($execution);
            $completed = $execution->getReturn();
            $this->recordsHaveBeenModified();

            return $rows;
        });

        if ($completed !== null) {
            $this->events?->dispatch($completed);
        }

        return $this->result($context->response, $rows);
    }

    /**
     * Translate insert acknowledgement and deduplication without changing input parsing.
     *
     * @return array<string, int|string>
     */
    protected function insertSettings(InsertOptions $options, bool $wait = true): array
    {
        $settings = $options->synchronous
            ? ['async_insert' => 0]
            : ['async_insert' => 1, 'wait_for_async_insert' => (int) $wait];

        if ($options->deduplicationToken !== null) {
            $settings += [
                'insert_deduplication_token' => $options->deduplicationToken,
                'deduplicate_insert' => 'enable',
                'deduplicate_blocks_in_dependent_materialized_views' => 1,
                'distributed_foreground_insert' => 1,
            ];
        }

        return $settings;
    }

    /**
     * Execute one logical query, owning attempts without retaining its public stream.
     *
     * @param array<array-key, mixed> $bindings
     * @param null|Closure(): iterable<array-key, string>|iterable<array-key, string> $input
     * @return Generator<int, stdClass|string, mixed, ?QueryCompleted>
     */
    protected function executeQuery(
        Request $request,
        array $bindings,
        StreamContext $context,
        QueryOptions $options,
        bool $read,
        bool $useReadPdo,
        bool $buffered = false,
        ?string $format = null,
        ?InsertOptions $insertOptions = null,
        iterable|Closure|null $input = null,
        string $inputFormat = 'JSONEachRow',
        bool $replayableInput = false,
        bool $waitForInsert = true,
    ): Generator {
        $session = $this->session;
        $role = $this->resolveReadWriteType($read && $useReadPdo && $session === null);
        $queryId = $context->response->queryId;
        $observed = false;
        $priorUncertainty = null;
        $transport = null;
        $recordCompletion = $this->events?->hasListeners(QueryCompleted::class) ?? false;
        $insertSettings = $insertOptions === null ? [] : $this->insertSettings($insertOptions, $waitForInsert);
        $this->activeStreams ??= new WeakMap;
        $this->activeStreams[$context] = true;

        try {
            for ($attempt = 0;; ++$attempt) {
                $context->ensureOpen();
                $sourceFailure = null;

                try {
                    $preparedInput = $input instanceof Closure ? $input() : $input;
                } catch (Throwable $exception) {
                    if ($priorUncertainty === null || Coroutine::causedByCancellation($exception) || $exception instanceof StreamClosedException) {
                        throw $exception;
                    }

                    $failure = new AmbiguousWriteException('The first ClickHouse write attempt sent bytes and lost its acknowledgement; replay preparation failed.', $priorUncertainty->endpoint, $queryId, previous: $exception, request: $request);

                    throw $this->newRequestQueryException($request, $bindings, $failure, $queryId, $role, $transport);
                }

                // Row uploads have no SQL parameters or external tables competing for their body.
                $body = $preparedInput ?? ($request->parameters !== [] || $options->externalTables !== []
                    ? new MultipartEncoder($request, $options->externalTables)
                    : [$request->sql]);
                $upload = $input !== null || $body instanceof MultipartEncoder
                    ? self::uploadChunks($body, $sourceFailure)
                    : $body;

                if ($input !== null) {
                    $upload = (static function () use ($request, $upload): Generator {
                        yield $request->sql . "\n";
                        yield from $upload;
                    })();
                }

                $response = $context->response = new Response($queryId);
                /** @var null|Transport $transport */
                $transport = null;
                $settingNames = [];
                $protected = $insertSettings + ['stream_like_engine_allow_direct_select' => (int) $options->allowStreamLikeDirectSelect];

                if ($read) {
                    $protected['cancel_http_readonly_queries_on_client_close'] = 1;
                }

                if ($attempt > 0 && $read) {
                    $protected['replace_running_query'] = 1;
                }

                if ($options->timeout !== null) {
                    $protected['max_execution_time'] = $options->timeout;
                }

                if ($input !== null || $options->externalTables !== []) {
                    $mapsAsPairs = match (true) {
                        $preparedInput instanceof JsonEachRowEncoder => $preparedInput->mapsAsPairs,
                        $body instanceof MultipartEncoder => $body->mapsAsPairs,
                        default => $insertOptions->mapsAsPairs ?? false,
                    };
                    $protected += [
                        'input_format_null_as_default' => (int) ($input !== null && ($insertOptions->nullAsDefault ?? false)),
                        'input_format_skip_unknown_fields' => (int) ($input !== null && ($insertOptions->skipUnknownFields ?? false)),
                        'input_format_json_named_tuples_as_objects' => 1,
                        'date_time_input_format' => 'best_effort',
                        'input_format_json_map_as_array_of_tuples' => (int) $mapsAsPairs,
                    ];
                }

                if ($session !== null) {
                    $protected['session_id'] = $session->id;
                    $protected['session_timeout'] = $session->timeout;

                    if ($session->established) {
                        $protected['session_check'] = 1;
                    }
                }

                // Borrow here, not in the producer, so a reacquired session's listeners run in the caller.
                $physical = $this->physicalConnection();

                // Application sources advance in this coroutine, which owns their context
                // and connections; the producer keeps no reference to them.
                $callerUpload = $input !== null || $options->externalTables !== [];
                $localUpload = $callerUpload ? null : $upload;
                $contentType = $body instanceof MultipartEncoder ? $body->getContentType() : 'text/plain';
                $inputSetting = $input === null ? '' : $inputFormat;

                $context->chunks = new ChunkStream(
                    function (Closure $push, ?UploadReader $reader) use ($physical, &$transport, &$settingNames, $recordCompletion, $role, $request, $response, $localUpload, $contentType, $options, $protected, $format, $inputSetting): void {
                        $transport = $physical->transport($role === 'read');
                        $settings = $transport->prepareSettings($options->settings, protectedSettings: $protected, inputFormat: $inputSetting, outputFormat: $format);

                        if ($recordCompletion) {
                            $settingNames = array_keys($settings);
                        }

                        $transport->send(
                            $request,
                            $response,
                            // @phpstan-ignore argument.type (the producer gets a reader or the local upload)
                            $reader ?? UploadReader::fromChunks($localUpload, $options->compressUploads),
                            $settings,
                            $push,
                            $contentType,
                            $options->timeout === null ? null : $options->timeout + 2.0,
                            null,
                        );
                    },
                    function () use (&$transport, $response, $read): void {
                        if ($read && $transport !== null && $response->sent && ! $response->transferCompleted
                            && $response->exception === null && $response->status < 400 && ! ($response->exceptionCode > 0)) {
                            $this->cancelOnTransport($transport, $response->queryId);
                        }
                    },
                    $callerUpload ? $upload : null,
                    $options->compressUploads,
                );
                $packets = $format === null
                    ? (new PacketReader($response, $this->json, $this->values, $request))->read($context->chunks)
                    : $context->chunks->getIterator();
                $rows = [];
                $failure = null;
                $propagating = null;

                try {
                    for ($first = true;; $first = false) {
                        $context->ensureOpen();

                        // Keep application progress callbacks outside the database failure
                        // catch even when they throw a package exception themselves.
                        try {
                            $first ? $packets->rewind() : $packets->next();

                            if (! $packets->valid()) {
                                // @phpstan-ignore method.nonObject (the packets end only after the producer set the transport)
                                $transport->throwIfFailed($request, $response);

                                break;
                            }
                        } catch (Throwable $exception) {
                            // send() has recorded sent bytes before propagating a source
                            // failure. Keep its provenance ahead of curl/server classification.
                            if ($exception === $sourceFailure) {
                                if ($read || (! $response->sent && $priorUncertainty === null) || Coroutine::causedByCancellation($exception) || $exception instanceof StreamClosedException) {
                                    throw $exception;
                                }

                                $failure = new AmbiguousWriteException(
                                    $priorUncertainty === null
                                        ? 'The ClickHouse upload source failed after request bytes were sent.'
                                        : 'The first ClickHouse write attempt sent bytes and lost its acknowledgement; the replay source failed.',
                                    // A replay source can fail while preparing, before this attempt reaches an endpoint.
                                    $response->sent ? $response->endpoint : $priorUncertainty->endpoint,
                                    $queryId,
                                    previous: $exception,
                                    request: $request,
                                );
                            } elseif ($exception instanceof ClickHouseException || $exception instanceof ConnectionException) {
                                $failure = $exception;
                            } else {
                                throw $exception;
                            }

                            break;
                        }

                        $context->ensureOpen();
                        $packet = $packets->current();

                        if ($packet instanceof Progress) {
                            if ($options->progress !== null) {
                                $observed = true;

                                try {
                                    ($options->progress)($packet);
                                } finally {
                                    $this->latestReadWriteTypeRetrieved = $role;
                                }

                                $context->ensureOpen();
                            }
                        } elseif ($buffered) {
                            $rows[] = $packet;
                        } else {
                            $observed = true;

                            yield $packet;
                        }
                    }
                } catch (Throwable $exception) {
                    $propagating = $exception;

                    throw $exception;
                } finally {
                    try {
                        // A progress callback's failure stays primary over an upload source's cleanup failure.
                        $propagating === null ? $context->chunks?->close() : $context->chunks?->closeAfter($propagating);
                    } finally {
                        $context->chunks = null;
                        unset($packets);
                    }
                }

                $context->ensureOpen();

                if ($failure !== null) {
                    if ($sourceFailure === null && $transport !== null) {
                        try {
                            $transport->throwIfFailed($request, $response, $failure);
                        } catch (ClickHouseException|ConnectionException $exception) {
                            $failure = $exception;
                        }
                    }

                    $canRetry = $read
                        ? $format === null && $options->retryOnConnectionLoss && ! $options->allowStreamLikeDirectSelect
                            && (! $body instanceof MultipartEncoder || $body->replayable)
                        : $input !== null && $waitForInsert && $replayableInput && $insertOptions?->deduplicationToken !== null;

                    if ($attempt === 0 && $canRetry && ! $observed && $session === null
                        && $transport !== null && $failure instanceof ConnectionException
                        && ! $failure instanceof AmbiguousWriteException
                        && $failure->getCode() > 0 && $failure->getCode() !== CURLE_OPERATION_TIMEDOUT) {
                        ++$this->errorCount;
                        $context->retried = true;

                        // A failed replay cannot establish the outcome of an earlier sent write.
                        if (! $read && $response->sent) {
                            $priorUncertainty = $failure;
                        }

                        if ($physical->readTransport === $transport) {
                            $physical->readTransport = null;
                        }

                        if ($physical->writeTransport === $transport) {
                            $physical->writeTransport = null;
                        }

                        continue;
                    }

                    if (! $read && ! $failure instanceof AmbiguousWriteException
                        && ($priorUncertainty !== null || ($response->sent && $failure instanceof ConnectionException))) {
                        $failure = new AmbiguousWriteException(
                            $priorUncertainty === null
                                ? 'The ClickHouse write may have been applied before its response was lost.'
                                : 'The first ClickHouse write attempt sent bytes and lost its acknowledgement; the replay failed.',
                            $failure->endpoint,
                            $queryId,
                            $failure->getCode(),
                            $failure,
                            $request,
                        );
                    }

                    throw $this->newRequestQueryException($request, $bindings, $failure, $queryId, $role, $transport);
                }

                $response->completed = true;

                if ($session !== null) {
                    $session->established = true;
                }

                yield from $rows;

                return $recordCompletion ? new QueryCompleted(
                    $response->queryId,
                    $this->getName(),
                    $response->endpoint,
                    $this->readWriteType ?? $role,
                    $response->summary(),
                    $response->progress(),
                    $response->totals,
                    $response->extremes,
                    $response->rowsBeforeLimitAtLeast,
                    $settingNames,
                    $response->format,
                    $response->serverDisplayName,
                    $response->timezone,
                    $insertOptions === null ? null : $waitForInsert,
                ) : null;
            }
        } finally {
            unset($this->activeStreams[$context]);
        }
    }

    /**
     * Retain source provenance without classifying failure before transport cleanup.
     *
     * @param iterable<array-key, string> $source
     * @param-out null|Throwable $failure
     * @return Generator<array-key, string>
     */
    protected static function uploadChunks(iterable $source, ?Throwable &$failure): Generator
    {
        try {
            yield from $source;
        } catch (Throwable $exception) {
            $failure = $exception;

            throw $exception;
        }
    }

    /**
     * Capture resolved diagnostics consistently for preparation and transfer failures.
     *
     * @param array<array-key, mixed> $bindings
     * @param 'read'|'write' $role
     */
    protected function newRequestQueryException(Request $request, array $bindings, ClickHouseException|ConnectionException $failure, string $queryId, string $role, ?Transport $transport): QueryException
    {
        $grammar = $this->getQueryGrammar();
        $endpoint = parse_url($failure->endpoint);

        return new QueryException(
            $this->getName(),
            $request->originalSql,
            $bindings,
            $failure,
            $grammar->substituteResolvedBindingsIntoRawSql($request->originalSql, $request->resolvedBindings),
            $queryId,
            [
                'driver' => $this->getDriverName(),
                // @phpstan-ignore offsetAccess.nonOffsetAccessible (Endpoint::url includes the validated host and port)
                'host' => $endpoint['host'],
                // @phpstan-ignore offsetAccess.nonOffsetAccessible (Endpoint::url includes the validated host and port)
                'port' => $endpoint['port'],
                'database' => $transport?->getEndpoint()->database ?? $this->database,
            ],
            $this->readWriteType ?? $role,
        );
    }

    /**
     * Snapshot a completed response without retaining its transport or upload.
     *
     * @param list<stdClass> $rows
     */
    protected function result(Response $response, array $rows): Result
    {
        return new Result(
            new Collection($rows),
            $response->columns ?? [],
            $response->queryId,
            $response->totals,
            $response->extremes,
            $response->progress(),
            $response->summary(),
            $response->rowsBeforeLimitAtLeast
        );
    }

    /**
     * Preserve operation-local database failures and native application exceptions.
     */
    protected function newQueryException(string $query, array $bindings, Exception $previous): BaseQueryException
    {
        if ($previous instanceof QueryException) {
            return $previous;
        }

        throw $previous;
    }

    /**
     * Leave replay decisions with the operation that owns its input and response.
     */
    protected function handleQueryException(BaseQueryException $e, string $query, array $bindings, Closure $callback): mixed
    {
        throw $e;
    }

    protected function hasConfiguredReadEndpoint(): bool
    {
        return $this->selector->hasSeparateReadEndpoints ?? $this->detachedReadEndpoint;
    }

    /**
     * Get the connection owning the transports, borrowing it for a leased connection.
     */
    protected function physicalConnection(): self
    {
        return $this->physical === null ? $this : ($this->physical)();
    }

    /**
     * Open a selected physical role without resolving logical routing again.
     */
    protected function transport(bool $read = false): Transport
    {
        $connection = $this->physicalConnection();

        // @phpstan-ignore property.nonObject (a physical connection has a selector until it is disconnected, and callers reconnect it first)
        if ($read && $connection->selector->hasSeparateReadEndpoints) {
            // @phpstan-ignore method.nonObject (a physical connection has a selector until it is disconnected, and callers reconnect it first)
            return $connection->readTransport ??= $connection->selector->connect(true);
        }

        // @phpstan-ignore method.nonObject (a physical connection has a selector until it is disconnected, and callers reconnect it first)
        return $connection->writeTransport ??= $connection->selector->connect();
    }

    /**
     * Cancel a query on this connection's write endpoint.
     */
    public function cancelQuery(string $queryId): bool
    {
        // The control request must not return this connection's own session mid-request.
        return $this->withPinnedSession(function () use ($queryId): bool {
            $this->reconnectIfMissingConnection();

            return $this->cancelOnTransport($this->transport(), $queryId);
        });
    }

    /**
     * Send one bounded control request after the original transfer has been joined.
     */
    protected function cancelOnTransport(Transport $transport, string $queryId): bool
    {
        try {
            $request = $this->compiler->compile('KILL QUERY WHERE query_id = ? ASYNC', [$queryId]);
            $body = new MultipartEncoder($request);
            $response = new Response((string) Str::uuid7());
            $transport->send(
                $request,
                $response,
                UploadReader::fromChunks($body),
                // ClickHouse 26.11 defaults kill_throw_if_noop to true; an already-finished query is not a cancel failure.
                $transport->prepareSettings(protectedSettings: ['kill_throw_if_noop' => 0]),
                static fn (string $chunk): bool => true,
                $body->getContentType(),
                $transport->getEndpoint()->connectTimeout,
                null
            );
            $transport->throwIfFailed($request, $response);

            return true;
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return false;
        }
    }

    /**
     * Determine whether session-dependent operations share an active session.
     */
    public function inSession(): bool
    {
        return $this->session !== null;
    }

    /**
     * Keep session-dependent operations on one established write endpoint.
     *
     * @template TReturn
     * @param Closure(self): TReturn $callback
     * @return TReturn
     */
    public function session(Closure $callback, int $timeout = 60): mixed
    {
        if ($timeout <= 0) {
            throw new InvalidArgumentException('A ClickHouse session timeout must be greater than zero.');
        }

        if ($this->session !== null) {
            if ($this->session->timeout !== $timeout) {
                throw new InvalidArgumentException('Nested ClickHouse sessions must use the same timeout.');
            }

            return $callback($this);
        }

        // Server-side session state lives on the endpoint this connection's transport reaches.
        return $this->withPinnedSession(function () use ($callback, $timeout): mixed {
            $this->reconnectIfMissingConnection();
            $this->transport();
            $this->session = (object) ['id' => (string) Str::uuid7(), 'timeout' => $timeout, 'established' => false];

            try {
                return $callback($this);
            } finally {
                $this->session = null;
            }
        });
    }

    /**
     * Determine whether unopened or active driver resources remain attached.
     */
    protected function hasDriverResources(): bool
    {
        return $this->selector !== null || $this->physical !== null;
    }

    /**
     * Keep the session after writes while a later borrow could reach another write endpoint.
     *
     * Writer-routed reads must reach the replica that took this connection's writes.
     *
     * @internal
     */
    public function hasPinnedSession(): bool
    {
        return parent::hasPinnedSession() || ($this->writeEndpointsVary && $this->hasWritesForSessionRetention());
    }

    /**
     * Join all owned streams before exposing a cleanup failure to the pool.
     */
    protected function closeActiveStreams(): void
    {
        $failure = null;

        foreach ($this->activeStreams ?? [] as $context => $active) {
            try {
                $context->close();
            } catch (Throwable $exception) {
                $failure = Coroutine::preferCancellation($failure, $exception);
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Stop active operations and restore the framework's clean borrow state.
     */
    public function resetForPool(): void
    {
        try {
            $this->closeActiveStreams();
        } finally {
            $this->session = null;
            parent::resetForPool();
        }
    }

    /**
     * Close physical resources even when an active stream's cleanup fails.
     */
    protected function disconnectDriverResources(): void
    {
        try {
            $this->closeActiveStreams();
        } finally {
            $this->readTransport?->close();
            $this->writeTransport?->close();
            $this->forgetDriverResources();
        }
    }

    /**
     * Detach physical resources and ambient session state.
     */
    protected function forgetDriverResources(): void
    {
        $this->detachedReadEndpoint = $this->hasConfiguredReadEndpoint();
        $this->selector = null;
        $this->readTransport = null;
        $this->writeTransport = null;
        $this->session = null;
    }

    /**
     * Adopt a complete fresh resource set without probing unopened endpoints.
     */
    protected function replaceDriverResources(BaseConnection $fresh): void
    {
        /** @var self $fresh */
        $selector = $fresh->selector;
        $readTransport = $fresh->readTransport;
        $writeTransport = $fresh->writeTransport;
        $database = $fresh->database;
        $configuredDatabase = $fresh->configuredDatabase;
        $tablePrefix = $fresh->tablePrefix;
        $configuredTablePrefix = $fresh->configuredTablePrefix;
        $config = $fresh->config;
        $readConnectionConfig = $fresh->readConnectionConfig;

        try {
            $this->disconnect();
        } finally {
            $this->selector = $selector;
            $this->readTransport = $readTransport;
            $this->writeTransport = $writeTransport;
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
     * Check only physical resources that have already been opened.
     */
    public function ping(): bool
    {
        if ($this->physical !== null) {
            // The health check must not return this connection's own session mid-request.
            return $this->withPinnedSession(fn (): bool => $this->physicalConnection()->ping());
        }

        return ($this->writeTransport?->ping() ?? true) && ($this->readTransport?->ping() ?? true);
    }

    /**
     * Report the absence of transactional semantics.
     */
    public function inTransaction(): bool
    {
        return false;
    }

    /**
     * Get the validated version of the write endpoint.
     */
    public function getServerVersion(): string
    {
        return $this->withPinnedSession(function (): string {
            $this->reconnectIfMissingConnection();

            return $this->transport()->getServerVersion();
        });
    }

    /**
     * Get the native driver identifier.
     */
    protected function getDefaultDriverName(): string
    {
        return 'clickhouse';
    }

    /**
     * Get the display name used by database inspection commands.
     */
    public function getDriverTitle(): string
    {
        return 'ClickHouse';
    }

    /**
     * Quote a string using native SQL escapes without opening a connection.
     */
    protected function escapeString(string $value): string
    {
        // Keep diagnostic SQL readable without emitting terminal control sequences.
        return "'" . strtr($value, [
            '\\' => '\\\\',
            "'" => "\\'",
            "\0" => '\0',
            "\x01" => '\x01',
            "\x02" => '\x02',
            "\x03" => '\x03',
            "\x04" => '\x04',
            "\x05" => '\x05',
            "\x06" => '\x06',
            "\x07" => '\x07',
            "\x08" => '\x08',
            "\t" => '\t',
            "\n" => '\n',
            "\x0b" => '\x0b',
            "\x0c" => '\x0c',
            "\r" => '\r',
            "\x0e" => '\x0e',
            "\x0f" => '\x0f',
            "\x10" => '\x10',
            "\x11" => '\x11',
            "\x12" => '\x12',
            "\x13" => '\x13',
            "\x14" => '\x14',
            "\x15" => '\x15',
            "\x16" => '\x16',
            "\x17" => '\x17',
            "\x18" => '\x18',
            "\x19" => '\x19',
            "\x1a" => '\x1a',
            "\x1b" => '\x1b',
            "\x1c" => '\x1c',
            "\x1d" => '\x1d',
            "\x1e" => '\x1e',
            "\x1f" => '\x1f',
            "\x7f" => '\x7f',
        ]) . "'";
    }

    /**
     * Preserve arbitrary String bytes in readable native SQL literals.
     */
    protected function escapeBinary(string $value): string
    {
        return $this->escapeString($value);
    }
}
