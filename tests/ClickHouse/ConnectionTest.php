<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\RequestCompiler;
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
use Hypervel\ClickHouse\Query\MapValue;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Events\QueryFailed;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\StreamClosedException;
use Hypervel\Engine\Channel;
use Hypervel\Events\Dispatcher;
use Hypervel\Support\Collection;
use Hypervel\Support\ConfigurationUrlParser;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JsonException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Stringable;
use Swoole\Coroutine\Http\Server;
use Swoole\Http\Request;
use Swoole\Http\Response;

use function array_column;
use function array_replace;
use function chr;
use function count;
use function implode;
use function iterator_to_array;
use function sprintf;
use function str_replace;
use function str_starts_with;

class ConnectionTest extends TestCase
{
    public function testEscapingControlBytesPreservesPrintableAndBinaryBytesWithoutOpening(): void
    {
        $connection = $this->connection(['host' => 'not-opened.invalid']);

        for ($byte = 0; $byte <= 255; ++$byte) {
            $value = chr($byte);
            $escaped = match ($value) {
                "\0" => '\0',
                "\t" => '\t',
                "\n" => '\n',
                "\r" => '\r',
                "'" => "\\'",
                '\\' => '\\\\',
                default => $byte < 32 || $byte === 127 ? sprintf('\x%02x', $byte) : $value,
            };

            $this->assertSame("'{$escaped}'", $connection->escape($value, binary: true));

            if ($byte > 0 && $byte < 128) {
                $this->assertSame("'{$escaped}'", $connection->escape($value));
            }
        }

        $this->assertSame("'café 世界'", $connection->escape('café 世界'));
    }

    public function testRawSqlAndPretendLogsEscapeTerminalControlsWithoutOpening(): void
    {
        $connection = $this->connection(['host' => 'not-opened.invalid']);
        $value = "café\x01\x1b[31m\x7f\xff\0";
        $expected = "select 'café\\x01\\x1b[31m\\x7f\xff\\0'";

        $this->assertSame($expected, $connection->query()->selectRaw('?', [$value])->toRawSql());
        $logs = $connection->pretend(static fn (Connection $connection): array => $connection->select('select ?', [$value]));
        $this->assertSame($expected, $logs[0]['query']);
        $this->assertSame($expected, $connection->getRawQueryLog()[0]['raw_query']);
    }

    public function testFiniteInsertHooksControlValuesAndSqlWithoutEncodingTwice(): void
    {
        $received = [];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = [$request->rawContent(), $request->get];
            $response->header('X-ClickHouse-Summary', '{"written_rows":"2"}');
            $response->end('');
        }, function (Connection $connection) use (&$received): void {
            $value = new class implements Stringable {
                public int $calls = 0;

                /**
                 * Count normalization of a finite insert value.
                 */
                public function __toString(): string
                {
                    ++$this->calls;

                    return 'normalized';
                }
            };
            $completed = [];
            $events = new Dispatcher;
            $events->listen(QueryCompleted::class, static function (QueryCompleted $event) use (&$completed): void {
                $completed[] = $event;
            });
            $connection->setEventDispatcher($events);
            $connection->enableQueryLog();
            $this->assertTrue($connection->table('events')->queryId('finite')->insert([
                'first' => ['tags' => ['api'], 'id' => 1, 'label' => $value],
                7 => ['label' => 'second', 'tags' => ['worker'], 'id' => 2],
            ]));
            $prefix = 'insert into `events` (`id`, `label`, `tags`) format JSONEachRow';
            $this->assertSame($prefix . "\n" . '{"id":1,"label":"normalized","tags":["api"]}' . "\n" . '{"id":2,"label":"second","tags":["worker"]}' . "\n", $received[0][0]);
            $this->assertSame(1, $value->calls);
            $this->assertSame([1, $value, ['api'], 2, 'second', ['worker']], $connection->getQueryLog()[0]['bindings']);
            $this->assertSame($prefix, $connection->getRawQueryLog()[0]['raw_query']);
            $this->assertSame(1, $value->calls);
            $this->assertTrue($completed[0]->waitedForInsert);
            $this->assertSame(2, $completed[0]->summary->writtenRows);

            $hooks = 0;
            $connection->beforeExecuting(function (string &$sql, array &$bindings) use (&$hooks): void {
                ++$hooks;
                $this->assertSame([['original'], 1, 2, ['second']], $bindings);
                $sql = 'insert into `changed` (`id`, `tags`) format JSONEachRow';
                $bindings = [['edited'], 3, 4, ['last']];
            });
            $this->assertTrue($connection->insertBatch(
                'insert into `events` (`id`, `tags`) format JSONEachRow',
                ['id', 'tags'],
                ['first' => ['tags' => ['original'], 'id' => 1], 'second' => ['id' => 2, 'tags' => ['second']]],
            ));
            $this->assertSame('insert into `changed` (`id`, `tags`) format JSONEachRow' . "\n" . '{"id":3,"tags":["edited"]}' . "\n" . '{"id":4,"tags":["last"]}' . "\n", $received[1][0]);
            $this->assertSame(1, $hooks);
            $this->assertSame([['edited'], 3, 4, ['last']], $connection->getQueryLog()[1]['bindings']);
        });
    }

    public function testFiniteInsertsOwnRowInputSettingsAndMapModeIncludingEmptyRows(): void
    {
        $received = [];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = [$request->rawContent(), $request->get];
            $response->end('');
        }, function (Connection $connection) use (&$received): void {
            $map = MapValue::fromPairs([[true, 'yes'], [false, 'no']]);
            $this->assertTrue($connection->table('events')->settings([
                'async_insert' => 0,
                'wait_for_async_insert' => 0,
                'input_format_null_as_default' => 1,
                'input_format_skip_unknown_fields' => 1,
                'input_format_json_map_as_array_of_tuples' => 0,
                'date_time_input_format' => 'basic',
            ])->insert([['map' => $map, 'value' => null]]));
            $this->assertStringEndsWith('{"map":[{"keys":true,"values":"yes"},{"keys":false,"values":"no"}],"value":null}' . "\n", $received[0][0]);

            foreach (['async_insert' => '1', 'wait_for_async_insert' => '1', 'input_format_null_as_default' => '0', 'input_format_skip_unknown_fields' => '0', 'input_format_json_named_tuples_as_objects' => '1', 'input_format_json_map_as_array_of_tuples' => '1', 'date_time_input_format' => 'best_effort', 'input_format' => 'JSONEachRow'] as $name => $expected) {
                $this->assertSame($expected, $received[0][1][$name]);
            }

            $this->assertTrue($connection->table('defaults')->insert([[]]));
            $this->assertSame("insert into `defaults` format JSONEachRow\n{}\n", $received[1][0]);
            $this->assertSame('0', $received[1][1]['input_format_json_map_as_array_of_tuples']);
        }, ['settings' => ['input_format_json_map_as_array_of_tuples' => 1, 'input_format' => 'CSV']]);
    }

    #[DataProvider('invalidFiniteInserts')]
    public function testFiniteValidationFailsBeforeOpeningAndCannotBeHiddenByHookEdits(array $rows, ?array $replacement, string $message): void
    {
        $connection = $this->connection(['host' => 'not-opened.invalid']);

        if ($replacement !== null) {
            $connection->beforeExecuting(static function (string &$sql, array &$bindings) use ($replacement): void {
                $bindings = $replacement;
            });
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $connection->insertBatch('insert into events (id, tags) format JSONEachRow', ['id', 'tags'], $rows);
    }

    /**
     * Cover invalid original row keys and hook binding counts.
     */
    public static function invalidFiniteInserts(): iterable
    {
        yield 'ragged unchanged' => [[['id' => 1, 'tags' => []], ['id' => 2]], null, 'same column keys'];
        yield 'ragged changed' => [[['id' => 1, 'tags' => []], ['id' => 2]], [3, [], 4], 'same column keys'];
        yield 'wrong keys changed' => [[['id' => 1, 'other' => []]], [2, []], 'same column keys'];
        yield 'missing hook value' => [[['id' => 1, 'tags' => []]], [2], 'cannot change their number'];
        yield 'extra hook value' => [[['id' => 1, 'tags' => []]], [2, [], 3], 'cannot change their number'];
    }

    public function testFinitePretendSkipsNormalizationAndRejectsExternalTablesBeforePreparation(): void
    {
        $connection = $this->connection(['host' => 'not-opened.invalid']);
        $value = new class implements Stringable {
            /**
             * Fail if pretend normalizes an unbound row value.
             */
            public function __toString(): string
            {
                throw new LogicException('Pretend must not normalize row values.');
            }
        };
        $sql = 'insert into events (value) format JSONEachRow';
        $logs = $connection->pretend(function (Connection $connection) use ($sql, $value): void {
            $this->assertTrue($connection->insertBatch($sql, ['value'], [['value' => $value]]));
        });
        $this->assertSame($sql, $logs[0]['query']);
        $this->assertSame([$value], $logs[0]['bindings']);
        $this->assertFalse($connection->hasModifiedRecords());
        $started = false;
        $rows = (static function () use (&$started): iterable {
            $started = true;
            yield ['id' => 42];
        })();
        $table = ExternalTable::fromRows('targets', ['id' => 'UInt64'], $rows);

        try {
            $connection->insertBatch($sql, ['value'], [['value' => $value]], QueryOptions::make()->externalTable($table));
            $this->fail('A row upload must not discard attached external tables.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('insertUsing', $exception->getMessage());
            $this->assertFalse($started);
            $this->assertSame(['{"id":42}' . "\n"], iterator_to_array($table->prepare()));
        }
    }

    public function testFiniteInsertFailureRetainsOnlyPrefixAndBindingsAndNeverReplays(): void
    {
        $requests = 0;
        $this->withServer(static function (Request $request, Response $response) use (&$requests): void {
            ++$requests;
            $response->write('{"progress":{"written_rows":"1"}}' . "\n");
            $response->close();
        }, function (Connection $connection) use (&$requests): void {
            try {
                $connection->table('events')->queryId('finite-failure')->settings(['insert_deduplication_token' => 'manual-token'])
                    ->insert([['id' => 42, 'tags' => ['api']]]);
                $this->fail('A lost response must retain write ambiguity.');
            } catch (QueryException $exception) {
                $prefix = 'insert into `events` (`id`, `tags`) format JSONEachRow';
                $this->assertSame($prefix, $exception->getSql());
                $this->assertSame($prefix, $exception->getRawSql());
                $this->assertSame([42, ['api']], $exception->getBindings());
                $this->assertSame('finite-failure', $exception->queryId);
                $this->assertInstanceOf(AmbiguousWriteException::class, $exception->getPrevious());
                $this->assertSame(CURLE_PARTIAL_FILE, $exception->getCode());
            }

            $this->assertSame(1, $requests);
            $this->assertSame(1, $connection->getErrorCount());
        });
    }

    public function testReadWriteRoutingAndPhysicalReadAliasesUseOnlyTheirSelectedEndpoints(): void
    {
        $received = [];
        $handler = static function (string $role) use (&$received): Closure {
            return static function (Request $request, Response $response) use ($role, &$received): void {
                $received[] = [$role, $request->get];
                $response->end('');
            };
        };
        $this->withServer($handler('write'), function (Connection $writer) use ($handler, &$received): void {
            $this->withServer($handler('read'), function (Connection $reader) use ($writer, &$received): void {
                $config = ['port' => $writer->getConfig('port'), 'read' => ['port' => $reader->getConfig('port')], 'sticky' => true];
                $connection = $this->connection($config);

                try {
                    $connection->select('SELECT reader');
                    $connection->select('SELECT forced', useReadPdo: false);
                    $connection->useWriteConnectionWhenReading();
                    $connection->select('SELECT forced policy');
                    $connection->useWriteConnectionWhenReading(false);
                    $connection->statement('INSERT INTO events VALUES (1)');
                    $connection->select('SELECT sticky');
                    $connection->resetForPool();
                    $connection->select('SELECT reader again');
                    $connection->session(static fn (Connection $connection): array => $connection->select('SELECT session'));
                    $connection->select('SELECT after session');
                    $this->assertSame(['read', 'write', 'write', 'write', 'write', 'read', 'write', 'read'], array_column($received, 0));
                    $this->assertArrayHasKey('session_id', $received[6][1]);
                    $this->assertArrayNotHasKey('session_id', $received[7][1]);
                } finally {
                    $connection->disconnect();
                }

                $received = [];
                $alias = $this->connection($config + [Connection::READ_WRITE_TYPE_CONFIG_KEY => 'read']);

                try {
                    $alias->select('SELECT reader');
                    $alias->select('SELECT forced', useReadPdo: false);
                    $alias->statement('INSERT INTO events VALUES (1)');
                    $alias->session(static fn (Connection $connection): array => $connection->select('SELECT session'));
                    $this->assertSame(['read', 'read', 'read', 'read'], array_column($received, 0));
                } finally {
                    $alias->disconnect();
                }
            });
        });
    }

    public function testLateStreamCompletionCannotEstablishADifferentSession(): void
    {
        $received = [];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = $request->get;
            $response->end('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["42"]}' . "\n");
        }, function (Connection $connection) use (&$received): void {
            [$stream, $iterator] = $connection->session(static function (Connection $connection): array {
                $stream = $connection->selectStream('SELECT first');
                $iterator = $stream->getIterator();
                $iterator->rewind();

                return [$stream, $iterator];
            });

            try {
                $connection->session(function (Connection $connection) use ($iterator): void {
                    $iterator->next();
                    $this->assertFalse($iterator->valid());
                    $connection->select('SELECT second');
                    $connection->select('SELECT third');
                });
                $this->assertTrue($stream->completed());
                $this->assertNotSame($received[0]['session_id'], $received[1]['session_id']);
                $this->assertArrayNotHasKey('session_check', $received[1]);
                $this->assertSame('1', $received[2]['session_check']);
                $this->assertSame($received[1]['session_id'], $received[2]['session_id']);
            } finally {
                $stream->close();
            }
        });
    }

    public function testRefreshAdoptsUnopenedResourcesAndClosesOldStreamsWithoutProbing(): void
    {
        $this->withServer(static function (Request $request, Response $response): void {
            $response->end('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["42"]}' . "\n");
        }, function (Connection $connection): void {
            $stream = $connection->selectStream('SELECT first');
            $iterator = $stream->getIterator();
            $iterator->rewind();
            $fresh = $this->connection(['host' => 'not-opened.invalid', 'database' => 'replacement', 'prefix' => 'new_']);
            $connection->refreshFrom($fresh);
            $this->assertSame('replacement', $connection->getDatabaseName());
            $this->assertSame('new_', $connection->getTablePrefix());
            $this->assertTrue($connection->ping());
            $this->assertSame('not-opened.invalid', $connection->getConfig('host'));
            $this->assertFalse($stream->completed());

            try {
                $iterator->next();
                $this->fail('Refreshing must close the old operation.');
            } catch (StreamClosedException) {
                $this->assertSame(0, $connection->getErrorCount());
            } finally {
                $stream->close();
            }
        });
    }

    public function testSqlInsertPolicyOwnsAcknowledgementWithoutChangingLiteralParsing(): void
    {
        $received = [];
        $conflicts = [
            'async_insert' => 0,
            'wait_for_async_insert' => 0,
            'insert_deduplication_token' => 'other',
            'deduplicate_insert' => 'disable',
            'deduplicate_blocks_in_dependent_materialized_views' => 0,
            'distributed_foreground_insert' => 0,
        ];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = [$request->post, $request->get];
            $response->header('X-ClickHouse-Summary', '{"written_rows":"3"}');
            $response->end('');
        }, function (Connection $connection) use (&$received, $conflicts): void {
            $events = new Dispatcher;
            $completed = [];
            $events->listen(QueryCompleted::class, static function (QueryCompleted $event) use (&$completed): void {
                $completed[] = $event;
            });
            $connection->setEventDispatcher($events);
            $this->assertTrue($connection->insert(query: 'INSERT INTO events VALUES (?)', bindings: [42]));
            $result = $connection->insertResult(
                'INSERT INTO events VALUES (?)',
                [43],
                QueryOptions::make()->queryId('deduplicated-sql')->settings($conflicts)->timeout(3),
                InsertOptions::make()->deduplicated('logical-insert')->mapsAsPairs()->nullAsDefault()->skipUnknownFields(),
            );
            $this->assertSame('deduplicated-sql', $result->queryId());
            $this->assertSame(3, $result->summary()->writtenRows);
            $connection->insertResult('INSERT INTO events SELECT 1', insertOptions: InsertOptions::make()->synchronous());
            $connection->statementResult('INSERT INTO events VALUES (1)');
            $connection->unprepared('INSERT INTO events VALUES (1)');

            $this->assertSame([true, true, true, null, null], array_column($completed, 'waitedForInsert'));
            $this->assertSame('1', $received[0][1]['async_insert']);
            $this->assertSame('1', $received[0][1]['wait_for_async_insert']);
            $this->assertSame('disable', $received[0][1]['deduplicate_insert']);
            $this->assertSame('42', $received[0][0]['param_p0']);
            $this->assertSame('1', $received[1][1]['async_insert']);
            $this->assertSame('1', $received[1][1]['wait_for_async_insert']);
            $this->assertSame('logical-insert', $received[1][1]['insert_deduplication_token']);
            $this->assertSame('enable', $received[1][1]['deduplicate_insert']);
            $this->assertSame('1', $received[1][1]['deduplicate_blocks_in_dependent_materialized_views']);
            $this->assertSame('1', $received[1][1]['distributed_foreground_insert']);
            $this->assertSame('3', $received[1][1]['max_execution_time']);
            $this->assertSame('0', $received[2][1]['async_insert']);
            $this->assertSame('0', $received[3][1]['wait_for_async_insert']);
            $this->assertSame('0', $received[4][1]['wait_for_async_insert']);

            foreach ($received as [$fields, $settings]) {
                foreach (['date_time_input_format', 'input_format_null_as_default', 'input_format_skip_unknown_fields', 'input_format_json_named_tuples_as_objects', 'input_format_json_map_as_array_of_tuples', 'deduplicate_insert_select', 'insert_deduplicate', 'async_insert_deduplicate'] as $name) {
                    $this->assertArrayNotHasKey($name, $settings);
                }

                $this->assertSame('', $settings['input_format']);
            }

            $this->assertTrue($connection->hasModifiedRecords());
        }, ['settings' => $conflicts]);
    }

    public function testSqlInsertHooksAndPretendKeepTheNativeExecutionBoundary(): void
    {
        $connection = $this->connection(['host' => 'not-opened.invalid']);
        $calls = 0;
        $connection->beforeExecuting(static function (string &$sql, array &$bindings) use (&$calls): void {
            ++$calls;
            $sql = 'INSERT INTO changed VALUES (?)';
            $bindings = [42];
        });
        $logs = $connection->pretend(function (Connection $connection): void {
            $this->assertTrue($connection->insert('INSERT INTO events VALUES (?)'));
            $this->assertSame(0, $connection->insertResult('INSERT INTO events VALUES (?)')->summary()->writtenRows);
        });
        $this->assertSame(2, $calls);
        $this->assertSame(["INSERT INTO changed VALUES (CAST('42', 'Int64'))", "INSERT INTO changed VALUES (CAST('42', 'Int64'))"], array_column($logs, 'query'));
        $this->assertSame([[42], [42]], array_column($logs, 'bindings'));
        $this->assertFalse($connection->hasModifiedRecords());
        $connection->clearBeforeExecutingCallbacks();
        $this->expectException(InvalidArgumentException::class);
        $connection->insert('INSERT INTO events VALUES (?)');
    }

    public function testBuilderSqlInsertsPreserveOptionsAndOwnTheirAcknowledgementPolicy(): void
    {
        $received = [];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = [$request->post, $request->get];
            $response->header('X-ClickHouse-Summary', '{"written_rows":"7"}');
            $response->end('');
        }, function (Connection $connection) use (&$received): void {
            $completed = [];
            $events = new Dispatcher;
            $events->listen(QueryCompleted::class, static function (QueryCompleted $event) use (&$completed): void {
                $completed[] = $event;
            });
            $connection->setEventDispatcher($events);
            $hooks = 0;
            $connection->beforeExecuting(static function (string &$sql, array &$bindings) use (&$hooks): void {
                ++$hooks;
                $sql = str_replace('`events`', '`changed`', $sql);
                $bindings = [43];
            });
            $query = $connection->table('events')->queryId('values')->timeout(3)
                ->settings(['async_insert' => 0, 'wait_for_async_insert' => 0, 'date_time_input_format' => 'basic']);
            $this->assertTrue($query->insert(['id' => 42, 'created_at' => new Expression('now()')]));
            $this->assertSame('insert into `changed` (`id`, `created_at`) values ({p0:Int64}, now())', $received[0][0]['query']);
            $this->assertSame('43', $received[0][0]['param_p0']);
            $this->assertSame('1', $received[0][1]['async_insert']);
            $this->assertSame('1', $received[0][1]['wait_for_async_insert']);
            $this->assertSame('basic', $received[0][1]['date_time_input_format']);
            $this->assertSame('3', $received[0][1]['max_execution_time']);

            $connection->clearBeforeExecutingCallbacks();
            $count = $connection->table('events')->queryId('select-insert')->settings([
                'async_insert' => 1,
                'insert_deduplication_token' => 'manual-token',
                'deduplicate_insert_select' => 'disable',
            ])->beforeQuery(static function (Builder $query): void {
                $query->settings(['max_threads' => 3]);
            })->insertUsing(columns: ['id'], query: static fn (Builder $query): Builder => $query->selectRaw('?', [42]));

            $this->assertSame(7, $count);
            $this->assertSame('insert into `events` (`id`) select {p0:Int64}', $received[1][0]['query']);
            $this->assertSame('42', $received[1][0]['param_p0']);
            $this->assertSame('0', $received[1][1]['async_insert']);
            $this->assertSame('manual-token', $received[1][1]['insert_deduplication_token']);
            $this->assertSame('disable', $received[1][1]['deduplicate_insert_select']);
            $this->assertSame('3', $received[1][1]['max_threads']);
            $this->assertSame([true, true], array_column($completed, 'waitedForInsert'));
            $this->assertSame(['values', 'select-insert'], array_column($completed, 'queryId'));
            $this->assertSame(1, $hooks);

            $this->expectException(LogicException::class);
            $connection->table('events')->onCluster('cluster')->insertUsing(['id'], 'SELECT 1');
        }, ['settings' => ['async_insert' => 1, 'wait_for_async_insert' => 0]]);
    }

    public function testLightweightWritesKeepCompositeBindingsAndOverrideConflictingCompletionSettings(): void
    {
        $received = [];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = [$request->post, $request->get];
            $response->header('X-ClickHouse-Summary', '{"written_rows":"999"}');
            $response->end('');
        }, function (Connection $connection) use (&$received): void {
            $query = $connection->table('events')->queryId('update')->timeout(3)->where('tags', ['old'])
                ->settings(['update_sequential_consistency' => 0]);
            $this->assertSame(0, $query->update([
                'tags' => new Collection(['new']),
                'count' => new Expression('count + 1'),
                'copy' => $connection->query()->selectRaw('?', [[1, 2]]),
            ]));
            $this->assertSame('update `events` set `tags` = {p0:Array(String)}, `count` = count + 1, `copy` = (select {p1:Array(Int64)}) where `tags` = {p2:Array(String)}', $received[0][0]['query']);
            $this->assertSame("['new']", $received[0][0]['param_p0']);
            $this->assertSame('[1,2]', $received[0][0]['param_p1']);
            $this->assertSame("['old']", $received[0][0]['param_p2']);
            $this->assertSame('1', $received[0][1]['update_sequential_consistency']);
            $this->assertSame('update', $received[0][1]['query_id']);
            $this->assertSame('3', $received[0][1]['max_execution_time']);
            $this->assertSame(['update_sequential_consistency' => 0], $query->getQueryOptions()->settings);

            $this->assertSame(0, $connection->table('events')->queryId('delete')->where('tags', ['old'])
                ->beforeQuery(static function (Builder $query): void {
                    $query->settings(['lightweight_delete_mode' => 'lightweight_update_force', 'lightweight_deletes_sync' => 0]);
                })->delete());
            $this->assertSame('alter_update', $received[1][1]['lightweight_delete_mode']);
            $this->assertSame('2', $received[1][1]['lightweight_deletes_sync']);
            $this->assertSame('delete', $received[1][1]['query_id']);
            $this->assertSame("['old']", $received[1][0]['param_p0']);
            $this->assertTrue($connection->hasModifiedRecords());
        }, ['settings' => ['update_sequential_consistency' => 0, 'lightweight_delete_mode' => 'lightweight_update', 'lightweight_deletes_sync' => 0]]);
    }

    public function testAnUnansweredInsertOnAReusedConnectionIsNeverResent(): void
    {
        $requests = 0;
        $this->withServer(static function (Request $request, Response $response) use (&$requests): void {
            ++$requests;
            $response->close();
        }, function (Connection $connection) use (&$requests): void {
            try {
                $connection->insertResult('INSERT INTO events VALUES (42)');
                $this->fail('A lost insert response must not be reported as success.');
            } catch (QueryException $exception) {
                $this->assertInstanceOf(AmbiguousWriteException::class, $exception->getPrevious());
            }

            $this->assertSame(1, $requests);
        });
    }

    #[DataProvider('sqlInsertFailures')]
    public function testSqlInsertsNeverReplayAndReportOnlyTheirTerminalFailure(bool $serverFailure, bool $deduplicated): void
    {
        $requests = 0;
        $this->withServer(static function (Request $request, Response $response) use (&$requests, $serverFailure): void {
            ++$requests;
            $response->write($serverFailure ? '{"exception":"Code: 159. Time limit exceeded."}' . "\n" : '{"progress":{"written_rows":"1"}}' . "\n");
            $response->close();
        }, function (Connection $connection) use (&$requests, $serverFailure, $deduplicated): void {
            $events = new Dispatcher;
            $completed = [];
            $failed = [];
            $events->listen(QueryCompleted::class, static function (QueryCompleted $event) use (&$completed): void {
                $completed[] = $event;
            });
            $events->listen(QueryFailed::class, static function (QueryFailed $event) use (&$failed): void {
                $failed[] = $event;
            });
            $connection->setEventDispatcher($events);

            try {
                $connection->insertResult('INSERT INTO events VALUES (?)', [42], QueryOptions::make()->queryId('failed-insert'), $deduplicated ? InsertOptions::make()->deduplicated('stable-token') : null);
                $this->fail('A lost insert response must not be reported as success.');
            } catch (QueryException $exception) {
                $this->assertSame('failed-insert', $exception->queryId);
                $this->assertSame([42], $exception->getBindings());
                $this->assertSame("INSERT INTO events VALUES (CAST('42', 'Int64'))", $exception->getRawSql());
                $this->assertInstanceOf($serverFailure ? ClickHouseException::class : AmbiguousWriteException::class, $exception->getPrevious());
                $this->assertSame($serverFailure ? 159 : CURLE_PARTIAL_FILE, $exception->getCode());
            }

            $this->assertSame(1, $requests);
            $this->assertSame(1, $connection->getErrorCount());
            $this->assertSame([], $completed);
            $this->assertCount(1, $failed);
        });
    }

    /**
     * Cover terminal server and transport failures with and without an explicit token.
     */
    public static function sqlInsertFailures(): iterable
    {
        yield 'ordinary loss' => [false, false];
        yield 'deduplicated loss' => [false, true];
        yield 'server failure' => [true, true];
    }

    public function testOrdinaryReadsReuseOneLazyTransportAndPreserveNativeValues(): void
    {
        $requests = [];
        $this->withServer(static function (Request $request, Response $response) use (&$requests): void {
            $requests[] = [$request->server['remote_port'], $request->rawContent(), $request->get];
            $response->end('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["42"]}' . "\n");
        }, function (Connection $connection) use (&$requests): void {
            $this->assertTrue($connection->ping());
            $this->assertSame([], $requests);
            $this->assertSame([true, [1, 2]], $connection->prepareBindings([true, [1, 2]]));
            $this->assertSame('42', $connection->scalar('SELECT 42'));
            $this->assertSame('42', $connection->table('events')->first()->id);
            $this->assertSame('26.11.17.11', $connection->getServerVersion());
            $this->assertCount(2, $requests);
            $this->assertSame($requests[0][0], $requests[1][0]);
            $this->assertSame('SELECT 42', $requests[0][1]);
            $this->assertSame('JSONCompactEachRowWithProgress', $requests[0][2]['output_format']);
            $this->assertSame('1', $requests[0][2]['cancel_http_readonly_queries_on_client_close']);
            $connection->resetForPool();
            $connection->select('SELECT 42');
            $this->assertSame($requests[0][0], $requests[2][0]);
        });
    }

    public function testHooksChangeBindingsBeforeCompilationAndPretendNeverOpensAnEndpoint(): void
    {
        $connection = $this->connection(['host' => 'not-opened.invalid']);
        $calls = 0;
        $connection->beforeExecuting(static function (string &$sql, array &$bindings) use (&$calls): void {
            ++$calls;
            $sql = 'SELECT ? AS changed';
            $bindings = [42];
        });
        $logs = $connection->pretend(static function (Connection $connection): void {
            $connection->select('SELECT ?', [[]]);
            iterator_to_array($connection->cursor('SELECT ?', [[]]));
            $connection->statement('SELECT ?', [[]]);
            $connection->unprepared('SELECT {value:String}');
        });
        $this->assertSame(4, $calls);
        $this->assertCount(4, $logs);

        foreach ($logs as $log) {
            $this->assertSame("SELECT CAST('42', 'Int64') AS changed", $log['query']);
            $this->assertSame([42], $log['bindings']);
        }

        $this->assertFalse($connection->hasModifiedRecords());
        $connection->clearBeforeExecutingCallbacks();
        $this->expectException(InvalidArgumentException::class);
        $connection->select('SELECT ?');
    }

    public function testStreamingDefersHooksAndLogsOnlySuccessfulExhaustion(): void
    {
        $requests = 0;
        $this->withServer(static function (Request $request, Response $response) use (&$requests): void {
            ++$requests;
            $response->end('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["42"]}' . "\n");
        }, function (Connection $connection) use (&$requests): void {
            $executed = [];
            $events = new Dispatcher;
            $events->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$executed): void {
                $executed[] = $event;
            });
            $connection->setEventDispatcher($events);
            $connection->enableQueryLog();
            $hooks = 0;
            $connection->beforeExecuting(static function () use (&$hooks): void {
                ++$hooks;
            });
            $stream = $connection->selectStream('SELECT 42', options: QueryOptions::make()->queryId('stream-id'));
            $this->assertSame('stream-id', $stream->queryId());
            $this->assertSame(0, $requests);
            $this->assertSame(0, $hooks);
            $iterator = $stream->getIterator();

            try {
                $iterator->rewind();
                $this->assertSame('42', $iterator->current()->id);
                $this->assertSame(1, $hooks);
                $this->assertFalse($stream->completed());
                $this->assertSame([], $executed);
                $this->assertSame([], $connection->getQueryLog());
                $iterator->next();
                $this->assertFalse($iterator->valid());
                $this->assertTrue($stream->completed());
                $this->assertCount(1, $executed);
                $this->assertCount(1, $connection->getQueryLog());
            } finally {
                $stream->close();
            }
        });
    }

    #[DataProvider('builderStreamMethods')]
    public function testBuilderStreamCaptureIsSeparateFromDeferredExecution(string $method): void
    {
        $received = [];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = [$request->post, $request->get];
            $response->end($request->get['output_format'] === 'Parquet'
                ? "\x00\xffexport"
                : '{"meta":[{"name":"value","type":"String"}]}' . "\n" . '{"row":["value"]}' . "\n");
        }, function (Connection $connection) use ($method, &$received): void {
            $value = new class implements Stringable {
                public int $calls = 0;

                /**
                 * Count normalization at the actual execution boundary.
                 */
                public function __toString(): string
                {
                    ++$this->calls;

                    return 'value';
                }
            };
            $beforeQuery = 0;
            $beforeExecuting = 0;
            $connection->beforeExecuting(static function () use (&$beforeExecuting): void {
                ++$beforeExecuting;
            });
            $connection->enableQueryLog();
            $builder = $connection->table('original')->selectRaw('? as value', [$value])
                ->queryId('snapshot')->settings(['max_threads' => 2])
                ->beforeQuery(static function (Builder $query) use (&$beforeQuery): void {
                    ++$beforeQuery;
                    $query->where('tenant_id', 7);
                });
            $stream = $method === 'streamFormat' ? $builder->streamFormat('Parquet') : $builder->{$method}();
            $this->assertSame($method === 'cursor' ? 0 : 1, $beforeQuery);
            $this->assertSame(0, $beforeExecuting);
            $this->assertSame(0, $value->calls);
            $this->assertSame([], $received);
            $builder->from('later')->queryId('later')->settings(['max_threads' => 4]);

            $rows = $connection->session(static fn (): array => iterator_to_array($stream));

            $this->assertSame(1, $beforeQuery);
            $this->assertSame(1, $beforeExecuting);
            $this->assertSame(1, $value->calls);
            $this->assertCount(1, $received);
            [$fields, $settings] = $received[0];
            $this->assertSame('select {p0:String} as value from `' . ($method === 'cursor' ? 'later' : 'original')
                . '` where `tenant_id` = {p1:Int64}', $fields['query']);
            $this->assertSame('value', $fields['param_p0']);
            $this->assertSame('7', $fields['param_p1']);
            $this->assertSame($method === 'cursor' ? 'later' : 'snapshot', $settings['query_id']);
            $this->assertSame($method === 'cursor' ? '4' : '2', $settings['max_threads']);
            $this->assertArrayHasKey('session_id', $settings);
            $this->assertCount(1, $connection->getQueryLog());
            $this->assertSame([$value, 7], $connection->getQueryLog()[0]['bindings']);

            if ($method === 'streamFormat') {
                $this->assertSame("\x00\xffexport", implode('', $rows));
            } else {
                $this->assertSame('value', $rows[0]->value);
            }
        });
    }

    /**
     * Supply terminal streams and a deferred cursor.
     */
    public static function builderStreamMethods(): iterable
    {
        yield 'rows' => ['stream'];
        yield 'raw' => ['streamFormat'];
        yield 'cursor' => ['cursor'];
    }

    public function testClosingStopsBufferedRowsAndProgressWithoutReportingSuccess(): void
    {
        $this->withServer(static function (Request $request, Response $response): void {
            $response->end('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n"
                . '{"row":["1"]}' . "\n" . '{"progress":{"read_rows":"2"}}' . "\n" . '{"row":["2"]}' . "\n");
        }, function (Connection $connection): void {
            $progress = 0;
            $connection->enableQueryLog();
            $stream = $connection->selectStream('SELECT id', options: QueryOptions::make()->onProgress(static function () use (&$progress): void {
                ++$progress;
            }));
            $iterator = $stream->getIterator();
            $iterator->rewind();
            $this->assertSame('1', $iterator->current()->id);
            $stream->close();

            try {
                $iterator->next();
                $this->fail('A closed iterator must not yield a buffered row.');
            } catch (StreamClosedException) {
                $this->assertSame(0, $progress);
                $this->assertSame(0, $connection->getErrorCount());
                $this->assertSame([], $connection->getQueryLog());
                $this->assertFalse($stream->completed());
            }
        });
    }

    public function testCompletionMetadataSurvivesNestedQueriesInFrameworkListeners(): void
    {
        $this->withServer(static function (Request $request, Response $response): void {
            $response->header('X-ClickHouse-Format', 'JSONCompactEachRowWithProgress');
            $response->header('X-ClickHouse-Server-Display-Name', 'analytics-node');
            $response->header('X-ClickHouse-Timezone', 'UTC');
            $response->header('X-ClickHouse-Summary', '{"read_rows":"1","memory_usage":"4096"}');
            $response->end('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n"
                . '{"row":["42"]}' . "\n" . '{"totals":["42"]}' . "\n"
                . '{"progress":{"read_rows":"3"}}' . "\n");
        }, function (Connection $connection): void {
            $events = new Dispatcher;
            $order = [];
            $completed = [];
            $events->listen(QueryExecuted::class, static function (QueryExecuted $event) use ($connection, &$order): void {
                $order[] = $event->sql;

                if ($event->sql === 'SELECT outer') {
                    $connection->statementResult('SELECT inner', options: QueryOptions::make()->queryId('inner'));
                }
            });
            $events->listen(QueryCompleted::class, static function (QueryCompleted $event) use (&$order, &$completed): void {
                $order[] = $event->queryId;
                $completed[$event->queryId] = $event;
            });
            $connection->setEventDispatcher($events);
            $result = $connection->selectResult('SELECT outer', options: QueryOptions::make()->queryId('outer')->settings(['max_threads' => 3]));

            $this->assertSame(['SELECT outer', 'SELECT inner', 'inner', 'outer'], $order);
            $this->assertSame('read', $completed['outer']->readWriteType);
            $this->assertSame('write', $completed['inner']->readWriteType);
            $this->assertSame('analytics', $completed['outer']->connectionName);
            $this->assertStringStartsWith('http://127.0.0.1:', $completed['outer']->endpoint);
            $this->assertSame(3, $completed['outer']->summary->readRows);
            $this->assertSame(4096, $completed['outer']->summary->memoryUsage);
            $this->assertSame(3, $completed['outer']->progress->readRows);
            $this->assertSame($result->totals(), $completed['outer']->totals);
            $this->assertSame('42', $completed['outer']->totals->id);
            $this->assertContains('max_threads', $completed['outer']->settingNames);
            $this->assertNotContains('max_threads', $completed['inner']->settingNames);
            $this->assertContains('output_format', $completed['outer']->settingNames);
            $this->assertSame('JSONCompactEachRowWithProgress', $completed['outer']->format);
            $this->assertSame('analytics-node', $completed['outer']->serverDisplayName);
            $this->assertSame('UTC', $completed['outer']->timezone);
            $this->assertNull($completed['outer']->waitedForInsert);
        });
    }

    public function testStreamRawAndUnpreparedCompletionFollowFrameworkEvents(): void
    {
        $this->withServer(static function (Request $request, Response $response): void {
            $response->end($request->get['output_format'] === 'Parquet'
                ? "\0export"
                : '{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["42"]}' . "\n");
        }, function (Connection $connection): void {
            $events = new Dispatcher;
            $order = [];
            $events->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$order): void {
                $order[] = 'framework';
            });
            $events->listen(QueryCompleted::class, static function (QueryCompleted $event) use (&$order): void {
                $order[] = $event->readWriteType;
            });
            $connection->setEventDispatcher($events);

            foreach ([$connection->selectStream('SELECT 42'), $connection->streamFormat('SELECT 42', 'Parquet')] as $stream) {
                $order = [];
                $iterator = $stream->getIterator();

                try {
                    $iterator->rewind();
                    $this->assertSame([], $order);
                    $iterator->next();
                    $this->assertFalse($iterator->valid());
                    $this->assertSame(['framework', 'read'], $order);
                } finally {
                    $stream->close();
                }
            }

            $order = [];
            $connection->unprepared('CREATE VIEW v AS SELECT {id:UInt64}');
            $this->assertSame(['framework', 'write'], $order);
        });
    }

    public function testPretendAbandonmentAndFailureDoNotDispatchCompletion(): void
    {
        $this->withServer(static function (Request $request, Response $response): void {
            $response->end($request->rawContent() === 'SELECT failure'
                ? '{"exception":"Code: 159. Execution timed out."}' . "\n"
                : '{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["42"]}' . "\n");
        }, function (Connection $connection): void {
            $events = new Dispatcher;
            $completed = [];
            $events->listen(QueryCompleted::class, static function (QueryCompleted $event) use (&$completed): void {
                $completed[] = $event;
            });
            $connection->setEventDispatcher($events);
            $connection->pretend(static function (Connection $connection): void {
                $connection->select('SELECT pretend');
                iterator_to_array($connection->selectStream('SELECT pretend'));
                $connection->statement('SELECT pretend');
            });
            $stream = $connection->selectStream('SELECT 42');
            $iterator = $stream->getIterator();
            $iterator->rewind();
            $stream->close();

            try {
                $connection->select('SELECT failure');
                $this->fail('A server exception must propagate.');
            } catch (QueryException $exception) {
                $this->assertSame(159, $exception->getCode());
            }

            $this->assertSame([], $completed);
        });
    }

    public function testQueryExceptionMaskingPreservesBindingsAndResolvedDiagnostics(): void
    {
        $this->withServer(static function (Request $request, Response $response): void {
            $response->end('{"exception":"Code: 159. Execution timed out."}' . "\n");
        }, function (Connection $connection): void {
            foreach (['select', 'selectStream'] as $method) {
                $sql = 'SELECT {value:String}';
                $bindings = ['value' => 'private-value'];
                $thrown = null;

                try {
                    $result = $connection->{$method}($sql, $bindings);

                    if ($method === 'selectStream') {
                        iterator_to_array($result);
                    }
                } catch (QueryException $exception) {
                    $thrown = $exception;
                }

                $this->assertInstanceOf(QueryException::class, $thrown);
                $this->assertSame($sql, $thrown->getSql());
                $this->assertSame($bindings, $thrown->getBindings());
                $this->assertStringContainsString('private-value', $thrown->getRawSql());
                $this->assertStringContainsString('SQL: ' . $sql . ')', $thrown->getMessage());
                $this->assertStringNotContainsString('private-value', $thrown->getMessage());
            }
        });
    }

    public function testCompletionListenerFailuresAreNotDatabaseFailures(): void
    {
        $this->withServer(static function (Request $request, Response $response): void {
            $response->end('');
        }, function (Connection $connection): void {
            $events = new Dispatcher;
            $failure = new ConnectionException('Listener failure.', 'application');
            $failed = [];
            $events->listen(QueryCompleted::class, static fn () => throw $failure);
            $events->listen(QueryFailed::class, static function (QueryFailed $event) use (&$failed): void {
                $failed[] = $event;
            });
            $connection->setEventDispatcher($events);
            $connection->enableQueryLog();

            foreach ([false, true] as $streaming) {
                try {
                    $streaming ? iterator_to_array($connection->selectStream('SELECT 1')) : $connection->select('SELECT 1');
                    $this->fail('The listener failure must propagate unchanged.');
                } catch (ConnectionException $exception) {
                    $this->assertSame($failure, $exception);
                }
            }

            $this->assertSame(0, $connection->getErrorCount());
            $this->assertSame([], $failed);
            $this->assertCount(2, $connection->getQueryLog());
        });
    }

    public function testApplicationProgressExceptionsKeepTheirIdentity(): void
    {
        $this->withServer(static function (Request $request, Response $response): void {
            $response->end('{"progress":{"read_rows":"1"}}' . "\n");
        }, function (Connection $connection): void {
            $failure = new ConnectionException('Application callback failure.', 'http://application.invalid/', code: CURLE_RECV_ERROR);

            try {
                $connection->selectResult('SELECT 1', options: QueryOptions::make()->onProgress(static fn () => throw $failure));
                $this->fail('The callback exception must propagate unchanged.');
            } catch (ConnectionException $exception) {
                $this->assertSame($failure, $exception);
                $this->assertSame(1, $connection->getErrorCount());
            }
        });
    }

    #[DataProvider('protocolFailures')]
    public function testProtocolFailuresStayCodeZeroAndNeverAuthorizeRetry(bool $summaryHeader, bool $streaming): void
    {
        $queries = 0;
        $controls = 0;
        $this->withServer(static function (Request $request, Response $response) use ($summaryHeader, &$queries, &$controls): void {
            if (str_starts_with($request->post['query'] ?? '', 'KILL QUERY')) {
                ++$controls;
                $response->end('');

                return;
            }

            ++$queries;

            if ($summaryHeader) {
                $response->header('X-ClickHouse-Summary', '{');
            }

            $response->end('{"unknown":1}' . "\n");
        }, function (Connection $connection) use ($summaryHeader, $streaming, &$queries, &$controls): void {
            try {
                $streaming ? iterator_to_array($connection->selectStream('SELECT 1')) : $connection->select('SELECT 1');
                $this->fail('A malformed response must remain a terminal protocol failure.');
            } catch (QueryException $exception) {
                $this->assertSame(0, $exception->getCode());
                $this->assertInstanceOf(ConnectionException::class, $failure = $exception->getPrevious());
                $this->assertSame(0, $failure->getCode());
                $this->assertSame(1, $queries);
                $this->assertSame(1, $connection->getErrorCount());

                if ($summaryHeader) {
                    $this->assertSame('The ClickHouse response contains an invalid summary header.', $failure->getMessage());
                    $this->assertInstanceOf(JsonException::class, $failure->getPrevious());
                    $this->assertSame(1, $controls);
                } else {
                    $this->assertSame('Unknown ClickHouse response packet.', $failure->getMessage());
                    $this->assertNull($failure->getPrevious());
                }
            }
        });
    }

    /**
     * Cover response decoding at buffered and streaming execution boundaries.
     */
    public static function protocolFailures(): iterable
    {
        yield 'buffered summary' => [true, false];
        yield 'streamed summary' => [true, true];
        yield 'buffered packet' => [false, false];
        yield 'streamed packet' => [false, true];
    }

    #[DataProvider('readRetryPolicies')]
    public function testReadRetryStopsAtTheOperationObservationBoundary(bool $streaming, bool $row, bool $progress, bool $retry, bool $streamEngine, bool $raw, int $attempts): void
    {
        $received = [];
        $controls = 0;
        $this->withServer(static function (Request $request, Response $response) use (&$received, &$controls, $row, $progress): void {
            if (str_starts_with($request->post['query'] ?? '', 'KILL QUERY')) {
                ++$controls;
                $response->end('');

                return;
            }

            $received[] = [$request->post, $request->get];

            if (count($received) === 1) {
                $response->write('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n"
                    . ($row ? '{"row":["1"]}' . "\n" : '')
                    . ($progress ? '{"progress":{"read_rows":"1"}}' . "\n" : ''));
                $response->close();

                return;
            }

            $response->end('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["2"]}' . "\n");
        }, function (Connection $connection) use (&$received, &$controls, $streaming, $progress, $retry, $streamEngine, $raw, $attempts): void {
            $value = new class implements Stringable {
                public int $calls = 0;

                /**
                 * Count each conversion of the caller-owned value.
                 */
                public function __toString(): string
                {
                    ++$this->calls;

                    return 'value';
                }
            };
            $hooks = 0;
            $progressCalls = 0;
            $connection->beforeExecuting(static function () use (&$hooks): void {
                ++$hooks;
            });
            $completed = [];
            $failed = [];
            $events = new Dispatcher;
            $events->listen(QueryCompleted::class, static function (QueryCompleted $event) use (&$completed): void {
                $completed[] = $event;
            });
            $events->listen(QueryFailed::class, static function (QueryFailed $event) use (&$failed): void {
                $failed[] = $event;
            });
            $connection->setEventDispatcher($events);
            $options = QueryOptions::make()->queryId('retried-read')->retryOnConnectionLoss($retry)->allowStreamLikeDirectSelect($streamEngine);

            if ($progress) {
                $options = $options->onProgress(static function () use (&$progressCalls): void {
                    ++$progressCalls;
                });
            }

            try {
                if ($raw) {
                    iterator_to_array($connection->streamFormat('SELECT ?', 'TabSeparated', [$value], options: $options));
                } elseif ($streaming) {
                    $rows = iterator_to_array($connection->selectStream('SELECT ?', [$value], options: $options));
                } else {
                    $rows = $connection->selectResult('SELECT ?', [$value], options: $options)->rows()->all();
                }

                $this->assertSame(2, $attempts, 'Only a permitted retry may recover from the first transfer loss.');
                $this->assertSame(['2'], array_column($rows, 'id'));
                $this->assertCount(1, $completed);
                $this->assertSame('retried-read', $completed[0]->queryId);
                $this->assertSame([], $failed);
                $this->assertSame('1', $received[1][1]['replace_running_query']);
                $this->assertSame($received[0][0], $received[1][0]);
                $this->assertSame($received[0][1]['query_id'], $received[1][1]['query_id']);
            } catch (QueryException $exception) {
                $this->assertSame(1, $attempts, 'This read was eligible for one retry.');
                $this->assertSame(CURLE_PARTIAL_FILE, $exception->getCode());
                $this->assertCount(1, $failed);
                $this->assertSame([], $completed);
            }

            $this->assertCount($attempts, $received);
            $this->assertSame(1, $controls);
            $this->assertSame(1, $value->calls);
            $this->assertSame(1, $hooks);
            $this->assertSame(1, $connection->getErrorCount());
            $this->assertSame((int) ($progress && ! $raw), $progressCalls);
        });
    }

    /**
     * Cover safe replay and each read-specific reason not to replay.
     */
    public static function readRetryPolicies(): iterable
    {
        yield 'buffered rows are unobserved' => [false, true, false, true, false, false, 2];
        yield 'stream before its first row' => [true, false, false, true, false, false, 2];
        yield 'stream after its first row' => [true, true, false, true, false, false, 1];
        yield 'buffered progress observed' => [false, false, true, true, false, false, 1];
        yield 'streamed progress observed' => [true, false, true, true, false, false, 1];
        yield 'explicit replay opt-out' => [false, false, false, false, false, false, 1];
        yield 'stream engine read' => [false, false, false, true, true, false, 1];
        yield 'raw export' => [true, false, false, true, false, true, 1];
    }

    #[DataProvider('terminalReadFailures')]
    public function testSecondReadFailureOwnsExceptionContextAndCountsBothAttempts(bool $serverFailure): void
    {
        $requests = [];
        $controls = 0;
        $this->withServer(static function (Request $request, Response $response) use ($serverFailure, &$requests, &$controls): void {
            if (str_starts_with($request->post['query'] ?? '', 'KILL QUERY')) {
                ++$controls;
                $response->end('');

                return;
            }

            $requests[] = [$request->post, $request->get];

            if (count($requests) === 2 && $serverFailure) {
                $response->end('{"exception":"Code: 60. Second attempt failed."}' . "\n");
            } else {
                $response->write('{"meta":[{"name":"value","type":"String"}]}' . "\n");
                $response->close();
            }
        }, function (Connection $connection) use ($serverFailure, &$requests, &$controls): void {
            $value = new class implements Stringable {
                public int $calls = 0;

                public string $value = 'original';

                /**
                 * Expose subsequent mutation without changing the resolved snapshot.
                 */
                public function __toString(): string
                {
                    ++$this->calls;

                    return $this->value;
                }
            };
            $failed = [];
            $completed = [];
            $events = new Dispatcher;
            $events->listen(QueryFailed::class, static function (QueryFailed $event) use (&$failed): void {
                $failed[] = $event;
            });
            $events->listen(QueryCompleted::class, static function (QueryCompleted $event) use (&$completed): void {
                $completed[] = $event;
            });
            $connection->setEventDispatcher($events);

            try {
                $connection->selectResult('SELECT ?', [$value], options: QueryOptions::make()->queryId('twice'));
                $this->fail('The second failure must be terminal.');
            } catch (QueryException $exception) {
                $this->assertSame($serverFailure ? 60 : CURLE_PARTIAL_FILE, $exception->getCode());
                $this->assertInstanceOf($serverFailure ? ClickHouseException::class : ConnectionException::class, $exception->getPrevious());
                $this->assertSame('twice', $exception->queryId);
                $this->assertSame([$value], $exception->getBindings());
                $value->value = 'mutated';
                $connection->disconnect();
                $this->assertSame("SELECT 'original'", $exception->getRawSql());
                $this->assertStringContainsString('Query ID: twice, SQL: SELECT ?)', $exception->getMessage());
                $this->assertSame(1, $value->calls);
            }

            $this->assertCount(2, $requests);
            $this->assertSame($requests[0][0], $requests[1][0]);
            $this->assertSame('1', $requests[1][1]['replace_running_query']);
            $this->assertSame($serverFailure ? 1 : 2, $controls);
            $this->assertSame(2, $connection->getErrorCount());
            $this->assertCount(1, $failed);
            $this->assertSame([], $completed);
        });
    }

    /**
     * Cover a repeated transfer loss and a terminal server failure after reconnect.
     */
    public static function terminalReadFailures(): iterable
    {
        yield 'second transfer loss' => [false];
        yield 'second server failure' => [true];
    }

    #[DataProvider('externalSourceKinds')]
    public function testExternalTableReplayFollowsTheSourceContract(string $kind): void
    {
        $requests = [];
        $this->withServer(static function (Request $request, Response $response) use (&$requests): void {
            if (str_starts_with($request->post['query'] ?? '', 'KILL QUERY')) {
                $response->end('');

                return;
            }

            $requests[] = [$request->post, $request->rawContent()];

            if (count($requests) === 1) {
                $response->write('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n");
                $response->close();
            } else {
                $response->end('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["42"]}' . "\n");
            }
        }, function (Connection $connection) use ($kind, &$requests): void {
            $calls = 0;
            $factory = static function () use (&$calls): iterable {
                ++$calls;
                yield ['id' => 42];
            };
            $source = match ($kind) {
                'array' => [['id' => 42]],
                'factory' => $factory,
                'generator' => $factory(),
            };
            $table = ExternalTable::fromRows('targets', ['id' => 'UInt64'], $source);

            try {
                $rows = $connection->table('targets')->externalTable($table)->get();
                $this->assertNotSame('generator', $kind, 'A single-use source must not enable replay.');
                $this->assertSame('42', $rows->first()->id);
            } catch (QueryException $exception) {
                $this->assertSame('generator', $kind);
                $this->assertSame(CURLE_PARTIAL_FILE, $exception->getCode());
            }

            $this->assertCount($kind === 'generator' ? 1 : 2, $requests);
            $this->assertSame(match ($kind) {
                'array' => 0, 'factory' => 2, 'generator' => 1
            }, $calls);
            $this->assertSame(1, $connection->getErrorCount());

            foreach ($requests as [$fields, $body]) {
                $this->assertSame('select * from `targets`', $fields['query']);
                $this->assertSame('JSONEachRow', $fields['targets_format']);
                $this->assertSame('id UInt64', $fields['targets_structure']);
                $this->assertStringContainsString('{"id":42}' . "\n", $body);
            }
        });
    }

    /**
     * Supply snapshotted, replay-factory, and single-use external sources.
     */
    public static function externalSourceKinds(): iterable
    {
        foreach (['array', 'factory', 'generator'] as $kind) {
            yield $kind => [$kind];
        }
    }

    public function testNestedReadRetryDoesNotCloseTheOuterStreamsTransportOrCancelOwner(): void
    {
        $releaseOuter = new Channel(1);
        $innerRequests = 0;
        $killed = [];

        try {
            $this->withServer(static function (Request $request, Response $response) use ($releaseOuter, &$innerRequests, &$killed): void {
                if (str_starts_with($request->post['query'] ?? '', 'KILL QUERY')) {
                    $killed[] = $request->post['param_p0'];
                    $response->end('');

                    return;
                }

                if ($request->get['query_id'] === 'outer') {
                    $response->write('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["1"]}' . "\n");
                    $releaseOuter->pop(5);
                    $response->close();

                    return;
                }

                if (++$innerRequests === 1) {
                    $response->write('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n");
                    $response->close();

                    return;
                }

                $response->end('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["2"]}' . "\n");
            }, function (Connection $connection) use ($releaseOuter, &$innerRequests, &$killed): void {
                $outer = $connection->selectStream('SELECT outer', options: QueryOptions::make()->queryId('outer'));
                $iterator = $outer->getIterator();

                try {
                    $iterator->rewind();
                    $this->assertSame('1', $iterator->current()->id);
                    $inner = $connection->selectResult('SELECT inner', options: QueryOptions::make()->queryId('inner'));
                    $this->assertSame('2', $inner->rows()->first()->id);
                    $this->assertSame(2, $innerRequests);
                    $this->assertSame(['inner'], $killed);
                    $this->assertSame('1', $iterator->current()->id);
                    $outer->close();
                    $this->assertSame(['inner', 'outer'], $killed);
                    $this->assertFalse($outer->completed());
                    $this->assertSame(1, $connection->getErrorCount());
                } finally {
                    $releaseOuter->push(true, 1);
                    $outer->close();
                }
            });
        } finally {
            $releaseOuter->close();
        }
    }

    public function testLateServerErrorsCaptureLogicalBindingsAndEmitOnlyFailure(): void
    {
        $this->withServer(static function (Request $request, Response $response): void {
            $response->end('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n"
                . '{"row":["42"]}' . "\n" . '{"exception":"Code: 159. Query time limit exceeded."}' . "\n");
        }, function (Connection $connection): void {
            $events = new Dispatcher;
            $failed = [];
            $executed = [];
            $events->listen(QueryFailed::class, static function (QueryFailed $event) use (&$failed): void {
                $failed[] = $event;
            });
            $events->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$executed): void {
                $executed[] = $event;
            });
            $connection->setEventDispatcher($events);

            try {
                $connection->selectResult('SELECT ?', [[1, 2]], options: QueryOptions::make()->queryId('failed-query'));
                $this->fail('An exception packet must not become a successful partial result.');
            } catch (QueryException $exception) {
                $this->assertSame('SELECT ?', $exception->getSql());
                $this->assertSame([[1, 2]], $exception->getBindings());
                $this->assertSame('failed-query', $exception->queryId);
                $this->assertSame("SELECT CAST([CAST('1', 'Int64'), CAST('2', 'Int64')], 'Array(Int64)')", $exception->getRawSql());
                $this->assertInstanceOf(ClickHouseException::class, $exception->getPrevious());
                $this->assertSame(159, $exception->getPrevious()->getCode());
                $this->assertSame(1, $connection->getErrorCount());
                $this->assertCount(1, $failed);
                $this->assertSame([], $executed);
            }
        });
    }

    public function testSessionsShareAnIdCheckEstablishedStateAndClearBeforeTheNextQuery(): void
    {
        $received = [];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = [$request->rawContent(), $request->get];
            $response->end('');
        }, function (Connection $connection) use (&$received): void {
            $this->assertSame('done', $connection->session(function (Connection $connection): string {
                $connection->statement('CREATE TEMPORARY TABLE ids (id UInt64)');
                $connection->session(static fn (Connection $connection) => $connection->select('SELECT id FROM ids'));

                return 'done';
            }));
            $connection->select('SELECT 1');
            $this->assertArrayNotHasKey('session_check', $received[0][1]);
            $this->assertSame($received[0][1]['session_id'], $received[1][1]['session_id']);
            $this->assertSame('1', $received[1][1]['session_check']);
            $this->assertArrayNotHasKey('session_id', $received[2][1]);
            $this->assertTrue($connection->hasModifiedRecords());
            $this->assertFalse($connection->inTransaction());
        });
    }

    public function testRawExportsKeepBinaryBytesAndUnpreparedSqlKeepsPlaceholderText(): void
    {
        $received = [];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = [$request->rawContent(), $request->get];
            $response->end($request->get['output_format'] === 'Parquet' ? "\0\xffexport" : '');
        }, function (Connection $connection) use (&$received): void {
            $stream = $connection->streamFormat('SELECT 1', 'Parquet');
            $this->assertSame("\0\xffexport", implode('', iterator_to_array($stream)));
            $this->assertTrue($stream->completed());
            $this->assertSame('0', $received[0][1]['http_write_exception_in_output_format']);
            $sql = 'CREATE VIEW example AS SELECT {value:String}, ?';
            $this->assertTrue($connection->unprepared($sql));
            $this->assertSame($sql, $received[1][0]);
        });
    }

    public function testResetClosesARetainedIteratorWithoutFalseCompletion(): void
    {
        $this->withServer(static function (Request $request, Response $response): void {
            $response->end('{"meta":[{"name":"id","type":"UInt64"}]}' . "\n" . '{"row":["1"]}' . "\n" . '{"row":["2"]}' . "\n");
        }, function (Connection $connection): void {
            $stream = $connection->selectStream('SELECT id');
            $iterator = $stream->getIterator();
            $iterator->rewind();
            $connection->resetForPool();
            $this->assertTrue($connection->isReusable());
            $this->assertFalse($stream->completed());

            try {
                $iterator->next();
                $this->fail('Pool release must stop the retained execution.');
            } catch (StreamClosedException) {
                $this->assertSame(0, $connection->getErrorCount());
            } finally {
                $stream->close();
            }
        });
    }

    public function testUnsupportedFetchModesFailBeforeOpening(): void
    {
        $connection = $this->connection(['host' => 'not-opened.invalid']);
        $this->expectException(LogicException::class);
        $connection->select('SELECT 1', fetchUsing: [1]);
    }

    public function testUrlDerivedDatabasePropagatesToConnectionAndLeasedConnections(): void
    {
        $config = [
            'name' => 'analytics',
            'driver' => 'clickhouse',
            'url' => 'clickhouse://default:@not-opened.invalid:8123/url_analytics',
        ];
        $connection = new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder
        );

        $this->assertSame('url_analytics', $connection->getDatabaseName());
        $this->assertSame('url_analytics', $connection->getConfig('database'));
        $leased = $connection->newLeasedConnection(static fn (): Connection => $connection);
        $this->assertSame('url_analytics', $leased->getDatabaseName());
    }

    public function testLeasesReportReadEndpointsWithoutBorrowingATransport(): void
    {
        foreach ([[], ['host' => 'reader.invalid']] as $read) {
            $connection = $this->connection(['read' => $read]);
            $leased = $connection->newLeasedConnection(static fn (): never => self::fail('Borrowed a transport.'));

            $this->assertSame($read !== [], $leased->hasReadEndpoint());
            $connection->disconnect();
            $this->assertSame($read !== [], $connection->hasReadEndpoint());
            $leased->useWriteConnectionExclusively();
            $this->assertFalse($leased->hasReadEndpoint());
        }
    }

    public function testUnpreparedForwardsQueryOptionsSettings(): void
    {
        $received = [];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = $request->get;
            $response->end('');
        }, function (Connection $connection) use (&$received): void {
            $this->assertTrue($connection->unprepared(
                'CREATE TABLE events (id UInt64) ENGINE = Memory',
                QueryOptions::make()->settings(['alter_sync' => 2, ...Connection::DDL_COMPLETION_SETTINGS]),
            ));
            $this->assertSame('2', $received[0]['alter_sync'] ?? null);
            $this->assertSame('none', $received[0]['distributed_ddl_output_mode'] ?? null);
            $this->assertSame('-1', $received[0]['distributed_ddl_task_timeout'] ?? null);
            $this->assertSame('1', $received[0]['database_replicated_enforce_synchronous_settings'] ?? null);
        });
    }

    /**
     * Create the real connection without opening its endpoint.
     */
    protected function connection(array $overrides = []): Connection
    {
        $config = array_replace([
            'name' => 'analytics',
            'driver' => 'clickhouse',
            'host' => '127.0.0.1',
            'port' => 8123,
            'database' => 'analytics',
            'username' => 'default',
            'password' => '',
            'connect_timeout' => 2,
            'timeout' => 5,
        ], $overrides);

        return new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder
        );
    }

    /**
     * Run bounded real-curl requests against a test-owned HTTP peer.
     *
     * @param Closure(Request, Response): void $handler
     * @param Closure(Connection): void $test
     */
    protected function withServer(Closure $handler, Closure $test, array $config = []): void
    {
        $server = new Server('127.0.0.1', 0);
        $server->handle('/', static function (Request $request, Response $response) use ($handler): void {
            if ($request->rawContent() === 'SELECT version() FORMAT TabSeparatedRaw') {
                $response->end("26.11.17.11\n");

                return;
            }

            $handler($request, $response);
        });
        $serverId = Coroutine::create(static fn (): bool => $server->start());
        $connection = $this->connection(array_replace($config, ['port' => $server->port]));

        try {
            $test($connection);
        } finally {
            try {
                $connection->disconnect();
            } finally {
                $server->shutdown();

                if (Coroutine::exists($serverId)) {
                    $this->assertTrue(Coroutine::join([$serverId], 5));
                }
            }
        }
    }
}
