<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Generator;
use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\Endpoint;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\Request;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\Response;
use Hypervel\ClickHouse\Client\Transport;
use Hypervel\ClickHouse\Client\UploadReader;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Events\QueryCompleted;
use Hypervel\ClickHouse\Exceptions\AmbiguousWriteException;
use Hypervel\ClickHouse\Exceptions\ClickHouseException;
use Hypervel\ClickHouse\Exceptions\ConnectionException;
use Hypervel\ClickHouse\Exceptions\QueryException;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\ExternalTable;
use Hypervel\ClickHouse\Query\InsertOptions;
use Hypervel\ClickHouse\Query\InsertResult;
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Database\StreamClosedException;
use Hypervel\Events\Dispatcher;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Stringable;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Socket;
use Throwable;

use function count;
use function fseek;
use function ftell;
use function fwrite;
use function implode;
use function in_array;
use function inflate_add;
use function inflate_init;
use function iterator_to_array;
use function max;
use function memory_get_usage;
use function random_bytes;
use function rewind;
use function str_contains;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strlen;

class UploadTest extends TestCase
{
    use VerifiesDoubles;

    public function testUploadCompressionFollowsTheQueryOptionForRowsExternalTablesAndLocalBodies(): void
    {
        // Only bodies of at least one full upload chunk are compressed.
        $label = str_repeat('x', 65536);
        $received = [];
        $connection = $this->connection(static function (Request $request, Response $response, iterable $body, array $settings, Closure $push, bool $compressed) use ($label, &$received): void {
            $received[] = [$compressed, str_contains(implode('', iterator_to_array($body, false)), $label)];
            $response->sent = $response->transferCompleted = true;
        });
        $rows = [['id' => 42, 'label' => $label]];
        $table = static fn (): ExternalTable => ExternalTable::fromRows('incoming', ['id' => 'UInt64', 'label' => 'String'], $rows);

        $connection->table('events')->insertRows($rows);
        $connection->table('events')->compressUploads(false)->insertRows($rows);
        $connection->table('incoming')->externalTable($table())->get();
        $connection->table('incoming')->compressUploads(false)->externalTable($table())->get();
        $connection->table('events')->where('label', $label)->get();
        $connection->table('events')->compressUploads(false)->where('label', $label)->get();

        $this->assertSame([[true, true], [false, true], [true, true], [false, true], [true, true], [false, true]], $received);
    }

    #[DataProvider('uploadModes')]
    public function testUploadPoliciesHooksAndMetadata(string $method, bool $synchronous): void
    {
        $received = [];
        $connection = $this->connection(static function (Request $request, Response $response, iterable $body, array $settings) use (&$received): void {
            $received = [$request, implode('', iterator_to_array($body, false)), $settings];
            $response->recordHeader('X-ClickHouse-Summary', '{"written_rows":"1"}');
            $response->sent = $response->transferCompleted = true;
        });
        $events = [];
        $dispatcher = new Dispatcher;
        $dispatcher->listen(QueryCompleted::class, static function (QueryCompleted $event) use (&$events): void {
            $events[] = $event;
        });
        $connection->setEventDispatcher($dispatcher);
        $connection->enableQueryLog();
        $connection->beforeExecuting(function (string &$sql, array &$bindings): void {
            $this->assertSame([], $bindings);
            $sql = str_replace('`events`', '`changed`', $sql);
        });
        $builder = $connection->table('initial')->queryId('bulk')->settings([
            'async_insert' => 99, 'wait_for_async_insert' => 99,
            'input_format_null_as_default' => 99, 'input_format_skip_unknown_fields' => 99,
            'deduplicate_insert' => 'disable', 'insert_deduplication_token' => 'wrong',
        ])->beforeQuery(static fn (Builder $query): Builder => $query->from('events'));
        $options = InsertOptions::make()->deduplicated('logical')->synchronous($synchronous)->nullAsDefault()->skipUnknownFields();
        $result = $method === 'insertFormat'
            ? $builder->insertFormat(["42\n"], 'CSV', ['id'], $options)
            : $builder->{$method}([['id' => 42]], ['id'], $options);

        $wait = $method !== 'insertRowsWithoutWaiting';
        $this->assertSame('bulk', $result instanceof InsertResult ? $result->queryId() : $result);
        $this->assertSame('insert into `changed` (`id`) format ' . ($method === 'insertFormat' ? "CSV\n42\n" : "JSONEachRow\n{\"id\":42}\n"), $received[1]);
        $this->assertSame($synchronous ? 0 : 1, $received[2]['async_insert']);

        if (! $synchronous) {
            $this->assertSame((int) $wait, $received[2]['wait_for_async_insert']);
        }

        $this->assertSame(1, $received[2]['input_format_null_as_default']);
        $this->assertSame(1, $received[2]['input_format_skip_unknown_fields']);
        $this->assertSame('enable', $received[2]['deduplicate_insert']);
        $this->assertSame('logical', $received[2]['insert_deduplication_token']);
        $this->assertSame(1, $received[2]['deduplicate_blocks_in_dependent_materialized_views']);
        $this->assertSame(1, $received[2]['distributed_foreground_insert']);
        $this->assertSame($method === 'insertFormat' ? 'CSV' : 'JSONEachRow', $received[2]['input_format']);
        $this->assertSame([], $connection->getQueryLog()[0]['bindings']);
        $this->assertSame([], $received[0]->parameters);
        $this->assertTrue($connection->hasModifiedRecords());
        $this->assertCount(1, $events);
        $this->assertSame($wait, $events[0]->waitedForInsert);

        if ($result instanceof InsertResult) {
            $this->assertTrue($result->waited());
            $this->assertFalse($result->retried());
            $this->assertSame(1, $result->summary()->writtenRows);
        }
    }

    /**
     * Cover every public upload acknowledgement mode.
     */
    public static function uploadModes(): iterable
    {
        yield ['insertRows', false];
        yield ['insertRows', true];
        yield ['insertFormat', false];
        yield ['insertFormat', true];
        yield ['insertRowsWithoutWaiting', false];
    }

    #[DataProvider('retrySources')]
    public function testOnlyAwaitedReplayableTokenizedUploadsRetry(string $sourceKind, bool $token, bool $wait, bool $synchronous): void
    {
        $attempts = [];
        $connection = $this->connection(static function (Request $request, Response $response, iterable $body, array $settings) use (&$attempts): void {
            $attempts[] = [$response->queryId, implode('', iterator_to_array($body, false)), $settings];
            $response->sent = true;

            if (count($attempts) === 1) {
                throw new ConnectionException('Connection lost.', $response->endpoint, $response->queryId, CURLE_RECV_ERROR);
            }

            $response->transferCompleted = true;
        });
        $calls = 0;
        $factory = static function () use (&$calls): Generator {
            ++$calls;
            yield ['id' => 42];
        };
        $rows = match ($sourceKind) {
            'array' => [['id' => 42]],
            'factory' => $factory,
            default => $factory(),
        };
        $options = InsertOptions::make()->synchronous($synchronous);

        if ($token) {
            $options = $options->deduplicated('logical');
        }

        $retries = $wait && $token && $sourceKind !== 'generator';

        try {
            $builder = $connection->table('events')->queryId('same-id');
            $result = $wait ? $builder->insertRows($rows, options: $options) : $builder->insertRowsWithoutWaiting($rows, options: $options);
            $this->assertTrue($retries);
            $this->assertTrue($result->retried());
            $this->assertSame($attempts[0][0], $attempts[1][0]);
            $this->assertSame($attempts[0][1], $attempts[1][1]);
            $this->assertArrayNotHasKey('replace_running_query', $attempts[1][2]);
            $this->assertSame(1, $connection->getErrorCount());
        } catch (QueryException $exception) {
            $this->assertFalse($retries);
            $this->assertInstanceOf(AmbiguousWriteException::class, $exception->getPrevious());
        }

        $this->assertCount($retries ? 2 : 1, $attempts);
        $this->assertSame($sourceKind === 'array' ? 0 : ($retries ? 2 : 1), $calls);
    }

    /**
     * Exercise source ownership separately from delivery and token policy.
     */
    public static function retrySources(): iterable
    {
        foreach (['array', 'factory', 'generator'] as $source) {
            foreach ([false, true] as $token) {
                yield [$source, $token, true, false];
                yield [$source, $token, true, true];
                yield [$source, $token, false, false];
            }
        }
    }

    #[DataProvider('sourceFailures')]
    public function testSourceFailureIdentityPrecedesTransportAndServerClassification(string $kind, bool $sent, bool $raw): void
    {
        $failure = match ($kind) {
            'connection' => new ConnectionException('Source failure.', 'http://source.invalid:80/', 'source', CURLE_RECV_ERROR),
            'canceled' => new CanceledException('Source canceled.'),
            'closed' => new StreamClosedException('Source closed.'),
            default => new LogicException('Source failure.'),
        };
        $attempts = 0;
        $connection = $this->connection(static function (Request $request, Response $response, iterable $body) use ($sent, &$attempts): void {
            ++$attempts;

            try {
                iterator_to_array($body);
            } finally {
                $response->sent = $sent;
                $response->curlError = CURLE_ABORTED_BY_CALLBACK;
                $response->exception = 'Coincident server error.';
            }
        });
        // A full first upload chunk lets the failure happen mid-upload, after preparation.
        $source = static function () use ($raw, $failure): Generator {
            yield $raw ? str_repeat('4', 65536) . "\n" : ['id' => 42, 'label' => str_repeat('x', 65536)];
            throw $failure;
        };

        try {
            $builder = $connection->table('events')->queryId('source-id');
            $options = InsertOptions::make()->deduplicated('logical');
            $raw ? $builder->insertFormat($source, 'CSV', options: $options) : $builder->insertRows($source, options: $options);
            $this->fail('A failing source cannot acknowledge success.');
        } catch (Throwable $exception) {
            if ($sent && ! $failure instanceof CanceledException && ! $failure instanceof StreamClosedException) {
                $this->assertInstanceOf(QueryException::class, $exception);
                $this->assertInstanceOf(AmbiguousWriteException::class, $exception->getPrevious());
                $this->assertSame($failure, $exception->getPrevious()->getPrevious());
                $this->assertSame('source-id', $exception->getPrevious()->queryId);
            } else {
                $this->assertSame($failure, $exception);
            }
        }

        $this->assertSame(1, $attempts);
    }

    /**
     * Pin all throwable classes before and after transmission for both upload shapes.
     */
    public static function sourceFailures(): iterable
    {
        foreach (['logic', 'connection', 'canceled', 'closed'] as $kind) {
            foreach ([false, true] as $sent) {
                yield [$kind, $sent, false];
                yield [$kind, $sent, true];
            }
        }
    }

    public function testExternalReadSourceCannotMasqueradeAsRetryableConnectionLoss(): void
    {
        $failure = new ConnectionException('Source failure.', 'http://source.invalid:80/', code: CURLE_RECV_ERROR);
        $attempts = 0;
        $connection = $this->connection(static function (Request $request, Response $response, iterable $body) use (&$attempts): void {
            ++$attempts;
            $response->sent = true;
            iterator_to_array($body);
        });
        $source = static function () use ($failure): Generator {
            yield ['id' => 42, 'label' => str_repeat('x', 65536)];
            throw $failure;
        };

        try {
            $connection->table('targets')->externalTable(ExternalTable::fromRows('targets', ['id' => 'UInt64', 'label' => 'String'], $source))->get();
            $this->fail('The source failure must propagate.');
        } catch (ConnectionException $exception) {
            $this->assertSame($failure, $exception);
        }

        // The read's control cancellation is a separate request, not replay.
        $this->assertSame(2, $attempts);
    }

    public function testPretendAndExternalTableRejectionNeverConsumeUploadFactories(): void
    {
        $connection = $this->connection(static fn () => throw new LogicException('Must not send.'));
        $source = static fn () => throw new LogicException('Must not prepare.');
        $connection->pretend(function (Connection $connection) use ($source): void {
            $this->assertFalse($connection->table('events')->insertRows($source)->waited());
            $this->assertFalse($connection->table('events')->insertFormat($source, 'CSV')->waited());
            $this->assertSame('pretend', $connection->table('events')->queryId('pretend')->insertRowsWithoutWaiting($source));
        });

        $table = ExternalTable::fromRows('targets', ['id' => 'UInt64'], []);
        $this->expectException(InvalidArgumentException::class);
        $connection->pretend(static fn () => $connection->table('events')->externalTable($table)->insertRows($source));
    }

    public function testArrayRetryReusesNormalizedValuesAndDiscoveredMapMode(): void
    {
        $value = new class implements Stringable {
            public int $calls = 0;

            /**
             * Expose repeated normalization by changing the returned value.
             */
            public function __toString(): string
            {
                return (string) ++$this->calls;
            }
        };
        $bodies = [];
        $connection = $this->connection(function (Request $request, Response $response, iterable $body, array $settings) use (&$bodies): void {
            $bodies[] = implode('', iterator_to_array($body, false));
            $this->assertSame(1, $settings['input_format_json_map_as_array_of_tuples']);
            $response->sent = true;

            if (count($bodies) === 1) {
                throw new ConnectionException('Connection lost.', $response->endpoint, code: CURLE_RECV_ERROR);
            }

            $response->transferCompleted = true;
        });
        $result = $connection->table('events')->insertRows([
            ['label' => $value, 'map' => MapValue::fromPairs([[true, 'yes']])],
        ], options: InsertOptions::make()->deduplicated('logical'));

        $this->assertTrue($result->retried());
        $this->assertSame(1, $value->calls);
        $this->assertSame($bodies[0], $bodies[1]);
        $this->assertStringContainsString('"map":[{"keys":true,"values":"yes"}]', $bodies[0]);
    }

    public function testFactoryFailuresPrecedeEndpointSelection(): void
    {
        $connection = $this->connection(static fn () => throw new LogicException('Must not send.'));
        $failure = new LogicException('Factory failed.');

        try {
            $connection->table('events')->insertRows(static fn () => throw $failure, options: InsertOptions::make()->deduplicated('logical'));
            $this->fail('The factory failure must propagate.');
        } catch (LogicException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    #[DataProvider('failedReplays')]
    public function testFailedReplayRetainsOnlyRealPriorWriteUncertainty(string $kind, bool $firstSent, bool $raw): void
    {
        $failure = match ($kind) {
            'transfer' => new ConnectionException('Replay transfer failed.', 'http://not-opened.invalid:8123/', code: CURLE_RECV_ERROR),
            'server' => new ClickHouseException('Replay server failed.', 'http://not-opened.invalid:8123/', code: 241),
            'factory-canceled', 'source-canceled' => new CanceledException('Replay canceled.'),
            'factory-closed', 'source-closed' => new StreamClosedException('Replay closed.'),
            default => new LogicException('Replay input failed.'),
        };
        $attempts = 0;
        $connection = $this->connection(static function (Request $request, Response $response, iterable $body, array $settings, Closure $push) use (&$attempts, $firstSent, $kind, $failure): void {
            ++$attempts;
            iterator_to_array($body);

            if ($attempts === 1) {
                $response->sent = $firstSent;

                throw new ConnectionException('First acknowledgement lost.', $response->endpoint, $response->queryId, CURLE_RECV_ERROR);
            }

            if ($kind === 'progress') {
                $push('{"progress":{"read_rows":"1"}}' . "\n");
                $response->transferCompleted = true;

                return;
            }

            throw $failure;
        });
        $factories = 0;
        $source = static function () use (&$factories, $kind, $failure, $raw): iterable {
            ++$factories;

            if ($factories === 2 && str_starts_with($kind, 'factory')) {
                throw $failure;
            }

            if ($factories === 2 && str_starts_with($kind, 'source')) {
                return (static function () use ($failure, $raw): Generator {
                    yield $raw ? "42\n" : ['id' => 42];
                    throw $failure;
                })();
            }

            return [$raw ? "42\n" : ['id' => 42]];
        };
        $hooks = 0;
        $connection->beforeExecuting(static function () use (&$hooks): void {
            ++$hooks;
        });
        $completed = 0;
        $dispatcher = new Dispatcher;
        $dispatcher->listen(QueryCompleted::class, static function () use (&$completed): void {
            ++$completed;
        });
        $connection->setEventDispatcher($dispatcher);
        $query = $connection->table('events')->queryId('failed-replay');

        if ($kind === 'progress') {
            $query->onProgress(static fn () => throw $failure);
        }

        try {
            $options = InsertOptions::make()->deduplicated('logical');
            $raw ? $query->insertFormat($source, 'CSV', options: $options) : $query->insertRows($source, options: $options);
            $this->fail('A failed replay cannot acknowledge the logical write.');
        } catch (Throwable $exception) {
            $preservesIdentity = $failure instanceof CanceledException || $failure instanceof StreamClosedException || $kind === 'progress';

            if ($firstSent && ! $preservesIdentity) {
                $this->assertInstanceOf(QueryException::class, $exception);
                $this->assertInstanceOf(AmbiguousWriteException::class, $exception->getPrevious());
                $this->assertSame($failure, $exception->getPrevious()->getPrevious());
                $this->assertSame('failed-replay', $exception->getPrevious()->queryId);
                $this->assertStringContainsString('first ClickHouse write attempt', $exception->getPrevious()->getMessage());
            } elseif (in_array($kind, ['transfer', 'server'], true)) {
                $this->assertInstanceOf(QueryException::class, $exception);
                $this->assertSame($failure, $exception->getPrevious());
            } else {
                $this->assertSame($failure, $exception);
            }
        }

        // A replay whose factory or source fails while preparing never reaches the transport.
        $this->assertSame(str_starts_with($kind, 'factory') || str_starts_with($kind, 'source') ? 1 : 2, $attempts);
        $this->assertSame(2, $factories);
        $this->assertSame(1, $hooks);
        $this->assertSame(0, $completed);
        $this->assertSame($failure instanceof CanceledException ? 1 : 2, $connection->getErrorCount());
    }

    /**
     * Distinguish a lost sent write from an unsent attempt at each replay boundary.
     */
    public static function failedReplays(): iterable
    {
        foreach (['factory', 'source', 'transfer', 'server', 'factory-canceled', 'source-canceled', 'factory-closed', 'source-closed', 'progress'] as $kind) {
            foreach ([false, true] as $firstSent) {
                yield [$kind, $firstSent, false];
                yield [$kind, $firstSent, true];
            }
        }
    }

    public function testReplayEndpointOpeningFailureRetainsPriorTransmissionUncertainty(): void
    {
        $config = ['name' => 'analytics', 'driver' => 'clickhouse', 'host' => 'not-opened.invalid', 'port' => 8123, 'database' => 'analytics', 'username' => 'default', 'password' => ''];
        $endpoint = new Endpoint($config);
        $transport = Double::for(new Transport($endpoint))->passthru();
        $transport->expects('send')->resolves(static function (Request $request, Response $response, UploadReader $upload) use ($endpoint): void {
            iterator_to_array(self::uploadedBytes($upload));
            $response->endpoint = $endpoint->url();
            $response->sent = true;

            throw new ConnectionException('First acknowledgement lost.', $endpoint->url(), $response->queryId, CURLE_RECV_ERROR);
        });
        $connection = Double::for(new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder,
        ))->passthru();
        $failure = new ConnectionException('Replay endpoint could not open.', $endpoint->url(), 'probe-id', CURLE_COULDNT_CONNECT);
        $attempts = 0;
        $connection->expects('transport')->times(2)->resolves(static function () use (&$attempts, $transport, $failure): Transport {
            return ++$attempts === 1 ? $transport : throw $failure;
        });

        try {
            $connection->table('events')->queryId('logical-id')->insertRows([['id' => 42]], options: InsertOptions::make()->deduplicated('logical'));
            $this->fail('Opening another endpoint cannot resolve the first write outcome.');
        } catch (QueryException $exception) {
            $this->assertInstanceOf(AmbiguousWriteException::class, $exception->getPrevious());
            $this->assertSame($failure, $exception->getPrevious()->getPrevious());
            $this->assertSame('logical-id', $exception->getPrevious()->queryId);
            $this->assertSame('insert into `events` format JSONEachRow', $exception->getSql());
            $this->assertSame(2, $connection->getErrorCount());
        }
    }

    #[DataProvider('rawSources')]
    public function testRawReplayRequiresAnArrayOrExplicitFactory(string $kind): void
    {
        $bodies = [];
        $connection = $this->connection(static function (Request $request, Response $response, iterable $body) use (&$bodies): void {
            $bodies[] = implode('', iterator_to_array($body, false));
            $response->sent = true;

            if (count($bodies) === 1) {
                throw new ConnectionException('Connection lost.', $response->endpoint, code: CURLE_RECV_ERROR);
            }

            $response->transferCompleted = true;
        });
        $resource = fopen('php://temp', 'w+b');

        try {
            fwrite($resource, "42\0\xff\n");
            rewind($resource);
            $factory = static function (): Generator {
                yield "42\0\xff\n";
            };
            $source = match ($kind) {
                'array' => ["42\0\xff\n"],
                'factory' => $factory,
                'iterator' => $factory(),
                default => $resource,
            };

            try {
                $result = $connection->table('events')->insertFormat($source, 'RowBinary', options: InsertOptions::make()->deduplicated('logical'));
                $this->assertContains($kind, ['array', 'factory']);
                $this->assertTrue($result->retried());
                $this->assertSame($bodies[0], $bodies[1]);
            } catch (QueryException $exception) {
                $this->assertContains($kind, ['iterator', 'resource']);
                $this->assertInstanceOf(AmbiguousWriteException::class, $exception->getPrevious());
                $this->assertCount(1, $bodies);
            }

            $this->assertIsResource($resource);
        } finally {
            fclose($resource);
        }
    }

    /**
     * Cover replayable snapshots/factories and single-use byte sources.
     */
    public static function rawSources(): iterable
    {
        yield ['array'];
        yield ['factory'];
        yield ['iterator'];
        yield ['resource'];
    }

    public function testDirectRawUploadRejectsInvalidFormatBeforeOpeningOrConsumingInput(): void
    {
        $config = ['name' => 'analytics', 'driver' => 'clickhouse', 'host' => 'not-opened.invalid', 'port' => 8123, 'database' => 'analytics', 'username' => 'default', 'password' => ''];
        $connection = Double::for(new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder,
        ))->passthru();
        $connection->expects('transport')->never();
        $source = fopen('php://temp', 'w+b');

        try {
            fwrite($source, "x42\n");
            fseek($source, 1);

            try {
                $connection->insertFormat('INSERT INTO events FORMAT CSV', $source, 'CSV ');
                $this->fail('An invalid format must fail before upload preparation.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('A ClickHouse format must be a native format name.', $exception->getMessage());
            }

            $this->assertIsResource($source);
            $this->assertSame(1, ftell($source));
        } finally {
            fclose($source);
        }
    }

    public function testNoWaitRejectsSynchronousOptionsWithoutPreparingInput(): void
    {
        $connection = $this->connection(static fn () => throw new LogicException('Must not send.'));
        $this->expectException(InvalidArgumentException::class);
        $connection->table('events')->insertRowsWithoutWaiting(static fn () => throw new LogicException('Must not prepare.'), options: InsertOptions::make()->synchronous());
    }

    public function testBulkHooksCannotAddUnrepresentedBindings(): void
    {
        $connection = $this->connection(static fn () => throw new LogicException('Must not send.'));
        $connection->beforeExecuting(static function (string &$sql, array &$bindings): void {
            $bindings[] = 'unrepresented';
        });
        $this->expectException(InvalidArgumentException::class);
        $connection->table('events')->insertRows(static fn () => throw new LogicException('Must not prepare.'));
    }

    public function testLargeGeneratorUsesBoundedMemoryThroughTheUploadReader(): void
    {
        $baseline = memory_get_usage(true);
        $peak = $baseline;
        $bytes = 0;
        $connection = $this->connection(static function (Request $request, Response $response, iterable $body) use (&$peak, &$bytes): void {
            foreach ($body as $chunk) {
                $bytes += strlen($chunk);
                $peak = max($peak, memory_get_usage(true));
            }

            $response->recordHeader('X-ClickHouse-Summary', '{"written_rows":"200000"}');
            $response->sent = $response->transferCompleted = true;
        });
        $source = (static function (): Generator {
            for ($id = 0; $id < 200000; ++$id) {
                yield ['id' => $id, 'label' => 'worker', 'tags' => ['api', 'tenant']];
            }
        })();
        $connection->enableQueryLog();
        $result = $connection->table('events')->insertRows($source, options: InsertOptions::make()->synchronous());

        $this->assertSame(200000, $result->summary()->writtenRows);
        $this->assertGreaterThan(0, $bytes);
        $this->assertLessThan(8 * 1024 * 1024, $peak - $baseline);
        $this->assertSame([], $connection->getQueryLog()[0]['bindings']);
    }

    public function testRealCurlAbortsAPartialUploadWithTheSourceAsItsAmbiguousCause(): void
    {
        $listener = new Socket(AF_INET, SOCK_STREAM, 0);
        $peer = null;
        $receiver = null;
        $receiverFailure = null;
        $received = 0;
        $connection = null;

        try {
            $this->assertTrue($listener->bind('127.0.0.1', 0));
            $this->assertTrue($listener->listen());
            $receiver = Coroutine::create(function () use ($listener, &$peer, &$received, &$receiverFailure): void {
                try {
                    $peer = $listener->accept(5);
                    $this->assertInstanceOf(Socket::class, $peer);

                    while (($chunk = $peer->recv(timeout: 5)) !== '') {
                        $this->assertNotFalse($chunk);
                        $received += strlen($chunk);
                    }
                } catch (Throwable $exception) {
                    $receiverFailure = $exception;
                } finally {
                    $peer?->close();
                    $peer = null;
                }
            });
            $transport = new Transport(new Endpoint([
                'driver' => 'clickhouse', 'host' => '127.0.0.1', 'port' => $listener->getsockname()['port'],
                'database' => 'analytics', 'username' => 'default', 'password' => '', 'timeout' => 5,
            ]));
            $connection = $this->connection($transport);
            $failure = new LogicException('Upload source failed.');
            $closed = false;
            $source = (static function () use ($failure, &$closed): Generator {
                try {
                    yield random_bytes(65536);
                    yield random_bytes(65536);
                    throw $failure;
                } finally {
                    $closed = true;
                }
            })();

            try {
                $connection->table('events')->queryId('partial-upload')->insertFormat($source, 'RowBinary');
                $this->fail('A partial upload must not acknowledge success.');
            } catch (QueryException $exception) {
                $this->assertInstanceOf(AmbiguousWriteException::class, $exception->getPrevious());
                $this->assertSame($failure, $exception->getPrevious()->getPrevious());
                $this->assertSame('partial-upload', $exception->getPrevious()->queryId);
            }

            $this->assertTrue($closed);
            $this->assertFalse($transport->isBusy());

            if (Coroutine::exists($receiver)) {
                $this->assertTrue(Coroutine::join([$receiver], 5));
            }

            if ($receiverFailure !== null) {
                throw $receiverFailure;
            }

            $this->assertGreaterThan(0, $received);
        } finally {
            try {
                $connection?->disconnect();
            } finally {
                $peer?->close();
                $listener->close();

                if ($receiver !== null && Coroutine::exists($receiver)) {
                    Coroutine::cancel($receiver);
                    Coroutine::join([$receiver], 5);
                }
            }
        }
    }

    /**
     * Exercise the real execution pipeline with a deterministic transfer boundary.
     *
     * @param Closure(Request, Response, iterable, array, Closure, bool): void|Transport $send
     */
    protected function connection(Closure|Transport $send): Connection
    {
        $config = ['name' => 'analytics', 'driver' => 'clickhouse', 'host' => 'not-opened.invalid', 'port' => 8123, 'database' => 'analytics', 'username' => 'default', 'password' => ''];
        $endpoint = new Endpoint($config);
        $transport = $send;

        if ($send instanceof Closure) {
            $transport = Double::for(new Transport($endpoint))->passthru();
            $transport->allows('send')->resolves(static function (Request $request, Response $response, UploadReader $upload, array $settings, Closure $push) use ($send, $endpoint): void {
                $response->endpoint = $endpoint->url();
                $send($request, $response, self::uploadedBytes($upload), $settings, $push, $upload->compressed);
            });
        }
        $connection = Double::for(new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder,
        ))->passthru();
        $connection->allows('transport')->returns($transport);

        return $connection;
    }

    /**
     * Read an upload as the decoded bytes the server receives.
     *
     * @return Generator<int, string>
     */
    protected static function uploadedBytes(UploadReader $upload): Generator
    {
        $inflate = $upload->compressed ? inflate_init(ZLIB_ENCODING_GZIP) : null;

        try {
            while (($chunk = $upload->read(65536)) !== '') {
                yield $inflate === null ? $chunk : inflate_add($inflate, $chunk);
            }
        } finally {
            $upload->close();
        }
    }
}
