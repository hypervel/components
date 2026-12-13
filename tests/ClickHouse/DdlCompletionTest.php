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
use Hypervel\ClickHouse\Exceptions\QueryException;
use Hypervel\ClickHouse\Mutations\MutationResult;
use Hypervel\ClickHouse\Mutations\MutationSync;
use Hypervel\ClickHouse\Query\Builder;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Swoole\Coroutine\Http\Server;
use Swoole\Http\Request;
use Swoole\Http\Response;

use function array_column;
use function array_map;
use function count;
use function str_replace;

class DdlCompletionTest extends TestCase
{
    protected const array CONFLICTS = [
        'distributed_ddl_output_mode' => 'never_throw',
        'distributed_ddl_task_timeout' => 0,
        'database_replicated_enforce_synchronous_settings' => 0,
        'alter_sync' => 0,
        'mutations_sync' => 0,
        'update_sequential_consistency' => 0,
        'lightweight_delete_mode' => 'lightweight_update_force',
        'lightweight_deletes_sync' => 0,
    ];

    #[DataProvider('operations')]
    public function testTerminalsPinCompletionOnTheWireWithoutMutatingBuilderSettings(string $method, string $setting, int|string $value, ?MutationSync $sync): void
    {
        $received = [];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = $request->get;
            $response->end('');
        }, function (Connection $connection) use (&$received, $method, $setting, $value, $sync): void {
            foreach ([false, true] as $explicit) {
                $query = $connection->table('events')->queryId('command-' . (int) $explicit)->timeout(2);

                if ($explicit) {
                    $query->beforeQuery(static fn (Builder $query): Builder => $query->settings(self::CONFLICTS));
                }

                $result = match ($method) {
                    'update' => $query->update(['score' => 42]),
                    'delete' => $query->delete(),
                    'updateMutation' => $query->onCluster('test-cluster')->updateMutation(['score' => 42], $sync),
                    'deleteMutation' => $query->onCluster('test-cluster')->deleteMutation($sync),
                    'truncate' => $query->onCluster('test-cluster')->truncate(),
                };
                $wire = $received[(int) $explicit];

                foreach (Connection::DDL_COMPLETION_SETTINGS + [$setting => $value] as $name => $expected) {
                    $this->assertSame((string) $expected, $wire[$name], $name);
                }

                $this->assertSame('command-' . (int) $explicit, $wire['query_id']);
                $this->assertSame('2', $wire['max_execution_time']);
                $this->assertSame($explicit ? self::CONFLICTS : [], $query->getQueryOptions()->settings);
                $this->assertTrue($connection->hasModifiedRecords());

                if ($result instanceof MutationResult) {
                    $this->assertTrue($result->acknowledged());
                    $this->assertSame($sync !== MutationSync::Async, $result->waited());
                    $this->assertSame($sync, $result->synchronization());
                }
            }

            $this->assertCount(2, $received);
        });
    }

    /**
     * Cover each owning terminal and every native mutation synchronization mode.
     */
    public static function operations(): iterable
    {
        yield 'lightweight update' => ['update', 'update_sequential_consistency', 1, null];
        yield 'lightweight delete' => ['delete', 'lightweight_deletes_sync', 2, null];
        yield 'lightweight delete mode' => ['delete', 'lightweight_delete_mode', 'alter_update', null];
        yield 'truncate' => ['truncate', 'alter_sync', 2, null];

        foreach (MutationSync::cases() as $sync) {
            yield 'update ' . $sync->name => ['updateMutation', 'mutations_sync', $sync->value, $sync];
            yield 'delete ' . $sync->name => ['deleteMutation', 'mutations_sync', $sync->value, $sync];
        }
    }

    public function testSchemaStatementsPinCompletionWithoutChangingConnectionDefaults(): void
    {
        $received = [];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = [$request->rawContent(), $request->get];
            $response->end('');
        }, function (Connection $connection) use (&$received): void {
            $schema = $connection->getSchemaBuilder();
            $this->assertTrue($schema->createDatabase('tenant'));
            $schema->create('events', function (Blueprint $table): void {
                $table->uint64('id');
                $table->engine('Memory');
                $table->onCluster('test-cluster');
            });
            $schema->table('events', function (Blueprint $table): void {
                $table->string('label');
                $table->renameColumn('label', 'name');
            });
            $schema->rename('events', 'archived');
            $schema->dropIfExists('archived');
            $this->assertTrue($schema->dropDatabaseIfExists('tenant'));

            $this->assertSame([
                'create database `tenant`',
                'create table `events` on cluster `test-cluster` (`id` UInt64) engine = Memory',
                'alter table `events` add column `label` String',
                'alter table `events` rename column `label` to `name`',
                'rename table `events` to `archived`',
                'drop table if exists `archived` sync',
                'drop database if exists `tenant` sync',
            ], array_column($received, 0));

            foreach ($received as [$sql, $wire]) {
                foreach (Connection::DDL_COMPLETION_SETTINGS + ['alter_sync' => 2] as $name => $expected) {
                    $this->assertSame((string) $expected, $wire[$name], $sql . ': ' . $name);
                }
            }

            $this->assertSame(self::CONFLICTS, $connection->getConfig('settings'));
            $this->assertTrue($connection->hasModifiedRecords());
        });
    }

    public function testSchemaFailureStopsRemainingStatementsWithoutReplay(): void
    {
        $received = [];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = $request->rawContent();

            if (count($received) === 2) {
                $response->status(500);
                $response->header('X-ClickHouse-Exception-Code', '341');
                $response->end('Code: 341. Remote DDL failed.');

                return;
            }

            $response->end('');
        }, function (Connection $connection) use (&$received): void {
            try {
                $connection->getSchemaBuilder()->table('events', function (Blueprint $table): void {
                    $table->string('first');
                    $table->string('second');
                    $table->string('third');
                });
                $this->fail('A failed schema statement must stop its Blueprint.');
            } catch (QueryException $exception) {
                $this->assertSame(341, $exception->getPrevious()->getCode());
                $this->assertSame('alter table `events` add column `second` String', $exception->getSql());
            }

            $this->assertSame([
                'alter table `events` add column `first` String',
                'alter table `events` add column `second` String',
            ], $received);
            $this->assertTrue($connection->hasModifiedRecords());
        });
    }

    public function testSchemaTimeoutAppliesToEveryStatementWithoutLeakingToOtherBuilders(): void
    {
        $received = [];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = $request->get;
            $response->end('');
        }, function (Connection $connection) use (&$received): void {
            $schema = $connection->getSchemaBuilder();
            $other = $connection->getSchemaBuilder();
            $this->assertSame($schema, $schema->timeout(2));
            $schema->createDatabase('tenant');
            $schema->table('events', function (Blueprint $table): void {
                $table->string('first');
                $table->string('second');
            });
            $other->drop('other');
            $this->assertSame($schema, $schema->timeout(null));
            $schema->dropDatabaseIfExists('tenant');

            $this->assertCount(5, $received);
            $this->assertSame(['2', '2', '2', null, null], array_map(
                static fn (array $wire): ?string => $wire['max_execution_time'] ?? null,
                $received,
            ));
            $this->assertSame(5, $connection->getConfig('timeout'));
            $this->assertSame(self::CONFLICTS, $connection->getConfig('settings'));
        });
    }

    public function testSchemaMaintenancePinsOnlyItsOwningSettingAndRetainsHookChanges(): void
    {
        $received = [];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = [$request->post, $request->get];
            $response->end('');
        }, function (Connection $connection) use (&$received): void {
            $hooks = 0;
            $connection->beforeExecuting(static function (string &$sql, array &$bindings) use (&$hooks): void {
                ++$hooks;
                $sql = str_replace('`events`', '`routed_events`', $sql);
                $bindings[0] = 202610;
            });
            $schema = $connection->getSchemaBuilder()->onCluster('test-cluster')->timeout(2);

            foreach ([
                ['materializeSkipIndex', 'materialize index', 'mutations_sync', MutationSync::AllReplicas],
                ['clearSkipIndex', 'clear index', 'alter_sync', MutationSync::Async],
                ['materializeProjection', 'materialize projection', 'mutations_sync', MutationSync::CurrentReplica],
                ['clearProjection', 'clear projection', 'alter_sync', MutationSync::AllReplicas],
            ] as $index => [$method, $operation, $setting, $sync]) {
                $result = $schema->{$method}('events', 'lookup', 202609, $sync);
                [$body, $wire] = $received[$index];
                $original = 'alter table `events` on cluster `test-cluster` ' . $operation . ' `lookup` in partition ?';
                $this->assertSame($original, $result->command());
                $this->assertSame(str_replace(['`events`', '?'], ['`routed_events`', '{p0:Int64}'], $original), $body['query']);
                $this->assertSame('202610', $body['param_p0']);
                $this->assertSame($result->queryId(), $wire['query_id']);
                $this->assertSame('2', $wire['max_execution_time']);
                $this->assertTrue($result->acknowledged());
                $this->assertSame($sync !== MutationSync::Async, $result->waited());

                foreach (Connection::DDL_COMPLETION_SETTINGS + [$setting => $sync->value] as $name => $expected) {
                    $this->assertSame((string) $expected, $wire[$name]);
                }

                $other = $setting === 'alter_sync' ? 'mutations_sync' : 'alter_sync';
                $this->assertSame('0', $wire[$other]);
            }

            $this->assertSame(4, $hooks);
            $this->assertSame(self::CONFLICTS, $connection->getConfig('settings'));
        });
    }

    public function testRawSqlEscapesKeepCallerOwnedCompletionPolicy(): void
    {
        $received = [];
        $this->withServer(static function (Request $request, Response $response) use (&$received): void {
            $received[] = $request->get;
            $response->end('');
        }, function (Connection $connection) use (&$received): void {
            $connection->unprepared('TRUNCATE TABLE events');
            $connection->statementResult('ALTER TABLE events DELETE WHERE 1', options: QueryOptions::make()->settings(self::CONFLICTS));

            foreach ($received as $wire) {
                foreach (self::CONFLICTS as $name => $expected) {
                    $this->assertSame((string) $expected, $wire[$name], $name);
                }
            }

            $this->assertCount(2, $received);
        });
    }

    public function testMutationFailureIsNotReplayed(): void
    {
        $requests = 0;
        $this->withServer(static function (Request $request, Response $response) use (&$requests): void {
            ++$requests;
            $response->status(500);
            $response->header('X-ClickHouse-Exception-Code', '341');
            $response->end('Code: 341. Mutation failed.');
        }, function (Connection $connection) use (&$requests): void {
            try {
                $connection->table('events')->settings(['insert_deduplication_token' => 'not-a-mutation-retry'])->deleteMutation();
                $this->fail('A failed mutation must propagate its server error.');
            } catch (QueryException $exception) {
                $this->assertSame(341, $exception->getPrevious()->getCode());
                $this->assertSame(1, $requests);
            }
        });
    }

    /**
     * Capture real curl requests with conflicting connection defaults.
     *
     * @param Closure(Request, Response): void $handler
     * @param Closure(Connection): void $test
     */
    protected function withServer(Closure $handler, Closure $test): void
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
        $config = [
            'name' => 'analytics', 'driver' => 'clickhouse', 'host' => '127.0.0.1',
            'port' => $server->port, 'database' => 'analytics', 'username' => 'default',
            'password' => '', 'connect_timeout' => 2, 'timeout' => 5, 'settings' => self::CONFLICTS,
        ];
        $connection = new Connection($config, new EndpointSelector($config, new ConfigurationUrlParser), new RequestCompiler(new SqlLexer, new BinaryJsonEncoder), new BinaryJsonDecoder, new ValueDecoder);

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
