<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Watchers;

use Hypervel\Database\BinaryParameter;
use Hypervel\Database\Connection;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Redactor;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\Storage\EntryModel;
use Hypervel\Telescope\Watchers\QueryWatcher;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Di\Fixtures\ProxySources;
use Hypervel\Tests\Telescope\FeatureTestCase;
use Hypervel\Tests\Telescope\Fixtures\ProxyFrameQueryWatcher;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use ReflectionClass;
use TypeError;

use function array_column;
use function array_fill;
use function array_map;
use function count;
use function dirname;
use function ftell;
use function implode;
use function is_resource;
use function range;
use function sprintf;
use function strlen;

#[WithConfig('telescope.watchers', [
    QueryWatcher::class => [
        'enabled' => true,
        'slow' => 0.2,
    ],
])]
class QueryWatcherTest extends FeatureTestCase
{
    protected string $directory;

    /**
     * Prepare an isolated proxy directory.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = ParallelTesting::tempDir('QueryWatcherTest');
        $files = new Filesystem;
        $files->deleteDirectory($this->directory);
        $files->ensureDirectoryExists($this->directory);
    }

    /**
     * Remove temporary proxy files.
     */
    protected function tearDown(): void
    {
        try {
            (new Filesystem)->deleteDirectory($this->directory);
        } finally {
            parent::tearDown();
        }
    }

    public function testQueryWatcherRegistersDatabaseQueries(): void
    {
        EntryModel::count();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::QUERY, $entry->type);
        $this->assertSame('select count(*) as "aggregate" from "telescope_entries"', $entry->content['sql']);
        $this->assertSame('testing', $entry->content['connection']);
        $this->assertSame('sqlite', $entry->content['driver']);
    }

    public function testQueryWatcherIgnoresPretendingQueriesAndStillRecordsLiveReads(): void
    {
        $preview = DB::pretend(static function (): void {
            DB::select('select 1 as pretended');
            DB::withoutPretending(static fn (): int => EntryModel::count());
        });

        $this->assertSame([
            'select 1 as pretended',
            'select count(*) as "aggregate" from "telescope_entries"',
        ], array_column($preview, 'query'));

        $entries = $this->loadTelescopeEntries();

        $this->assertCount(1, $entries);
        $this->assertSame('select count(*) as "aggregate" from "telescope_entries"', $entries->first()->content['sql']);
    }

    public function testQueryWatcherCanTagSlowQueries(): void
    {
        $bindings = array_map(
            static fn (int $record): string => sprintf('tag-%012d', $record),
            range(1, 300),
        );

        $event = new QueryExecuted(
            'insert into "telescope_monitoring" ("tag") values ' . implode(', ', array_fill(0, count($bindings), '(?)')),
            $bindings,
            500,
            DB::connection(),
        );

        $this->app->make(QueryWatcher::class)->recordQuery($event);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::QUERY, $entry->type);
        $this->assertGreaterThan(300 * 16, strlen($entry->content['sql']));
        $this->assertSame('testing', $entry->content['connection']);
        $this->assertTrue($entry->content['slow']);
    }

    public function testQueryWatcherRecordsQueriesLoggedWithoutATime(): void
    {
        DB::connection()->logQuery('select 1', []);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('select 1', $entry->content['sql']);
        $this->assertSame('0.00', $entry->content['time']);
        $this->assertFalse($entry->content['slow']);
    }

    public function testQueryWatcherCanPrepareBindings(): void
    {
        EntryModel::where('type', 'query')
            ->where('should_display_on_index', true)
            ->whereNull('family_hash')
            ->where('sequence', '>', 100)
            ->where('created_at', '<', CarbonImmutable::parse('2019-01-01'))
            ->update([
                'content' => null,
                'should_display_on_index' => false,
            ]);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::QUERY, $entry->type);
        $this->assertSame(
            <<<'SQL'
update "telescope_entries" set "content" = null, "should_display_on_index" = 0 where "type" = 'query' and "should_display_on_index" = 1 and "family_hash" is null and "sequence" > 100 and "created_at" < '2019-01-01 00:00:00'
SQL,
            $entry->content['sql']
        );

        $this->assertSame('testing', $entry->content['connection']);
    }

    public function testQueryWatcherCanPrepareNamedBindings(): void
    {
        // using the "sequence"-condition twice is intentional
        // to test whether named parameters can be used multiple times.

        DB::statement(
            <<<'SQL'
update "telescope_entries" set "content" = :content, "should_display_on_index" = :index_new where "type" = :type and "should_display_on_index" = :index_old and "family_hash" is null and "sequence" > :sequence and "sequence" > :sequence and "created_at" < :created_at
SQL,
            [
                'sequence' => 100,
                'index_old' => 1,
                'type' => 'query',
                'created_at' => CarbonImmutable::parse('2019-01-01'),
                'index_new' => 0,
                'content' => null,
            ]
        );

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::QUERY, $entry->type);
        $this->assertSame(
            <<<'SQL'
update "telescope_entries" set "content" = null, "should_display_on_index" = 0 where "type" = 'query' and "should_display_on_index" = 1 and "family_hash" is null and "sequence" > 100 and "sequence" > 100 and "created_at" < '2019-01-01 00:00:00'
SQL,
            $entry->content['sql']
        );

        $this->assertSame('testing', $entry->content['connection']);
    }

    public function testQueryWatcherUsesTheConnectionsEscapingContract(): void
    {
        [$event, $connection] = $this->queryEvent(
            'select * from records where external_id = ?',
            ['=ABC001'],
        );
        $connection->expects('escape')
            ->with('=ABC001')
            ->returns('FILEMAKER_STRING[=ABC001]');

        $sql = $this->app->make(QueryWatcher::class)->replaceBindings($event);

        $this->assertSame(
            'select * from records where external_id = FILEMAKER_STRING[=ABC001]',
            $sql,
        );
    }

    public function testQueryWatcherRendersBinaryParametersWithDriverEscaping(): void
    {
        $event = new QueryExecuted(
            'select ?',
            [new BinaryParameter("\x00\xFF\x01\x02")],
            500,
            DB::connection(),
        );

        $this->assertSame(
            "select x'00ff0102'",
            $this->app->make(QueryWatcher::class)->replaceBindings($event),
        );
    }

    public function testQueryWatcherRendersResourceIdentitiesWithoutConsumingLiveResource(): void
    {
        $liveResource = fopen('php://memory', 'r');
        $closedResource = fopen('php://memory', 'r');
        $liveResourceIdentity = (string) $liveResource;
        $closedResourceIdentity = (string) $closedResource;

        fclose($closedResource);

        try {
            $event = new QueryExecuted(
                'select ?, ?',
                [$liveResource, $closedResource],
                500,
                DB::connection(),
            );

            $this->assertSame(
                "select '{$liveResourceIdentity}', '{$closedResourceIdentity}'",
                $this->app->make(QueryWatcher::class)->replaceBindings($event),
            );
            $this->assertTrue(is_resource($liveResource));
            $this->assertSame(0, ftell($liveResource));
        } finally {
            fclose($liveResource);
        }
    }

    public function testQueryWatcherSubstitutesEscapedBindingsLiterally(): void
    {
        $binding = <<<'TEXT'
O'Reilly \ café $1 \1
TEXT;
        $quotedBinding = <<<'TEXT'
'O''Reilly \\ café $1 \1'
TEXT;
        [$event, $connection] = $this->queryEvent('select ?, ?', [$binding, 1.234567890123456]);
        $connection->expects('escape')
            ->with($binding)
            ->returns($quotedBinding);

        $this->assertSame(
            'select ' . $quotedBinding . ', 1.234567890123456',
            $this->app->make(QueryWatcher::class)->replaceBindings($event),
        );
    }

    public function testQueryWatcherMatchesCompleteLiteralNamedBindings(): void
    {
        [$event] = $this->queryEvent(
            'select :id, :id2, :id, :i.d, :iXd',
            [
                'id' => 1,
                'id2' => 2,
                'i.d' => 3,
            ],
        );

        $this->assertSame(
            'select 1, 2, 1, 3, :iXd',
            $this->app->make(QueryWatcher::class)->replaceBindings($event),
        );
    }

    public function testQueryWatcherDoesNotReplacePostgresTypeCasts(): void
    {
        [$event] = $this->queryEvent(
            'select :payload::jsonb, :jsonb',
            ['payload' => 42, 'jsonb' => 43],
        );

        $this->assertSame(
            'select 42::jsonb, 43',
            $this->app->make(QueryWatcher::class)->replaceBindings($event),
        );
    }

    public function testQueryWatcherDoesNotReplacePostgresJsonKeyOperators(): void
    {
        [$event] = $this->queryEvent(
            'select * from "users" where coalesce(("options")::jsonb ?? \'languages\', false) and "id" = ?',
            [42],
        );

        $this->assertSame(
            'select * from "users" where coalesce(("options")::jsonb ?? \'languages\', false) and "id" = 42',
            $this->app->make(QueryWatcher::class)->replaceBindings($event),
        );
    }

    public function testQueryWatcherRedactsBindingsTheConnectionCannotEscape(): void
    {
        $event = new QueryExecuted(
            'select ? as null_byte, ? as invalid_utf8',
            ["before\0after", "\xC3\x28"],
            500,
            DB::connection(),
        );

        $this->app->make(QueryWatcher::class)->recordQuery($event);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(
            'select [REDACTED: UNESCAPABLE BINDING] as null_byte, [REDACTED: UNESCAPABLE BINDING] as invalid_utf8',
            $entry->content['sql'],
        );
    }

    public function testQueryWatcherDoesNotHideBrokenDriverErrors(): void
    {
        [$event, $connection] = $this->queryEvent('select ?', ['value']);
        $failure = new TypeError('Broken driver.');
        $connection->expects('escape')->throws($failure);

        try {
            $this->app->make(QueryWatcher::class)->replaceBindings($event);
            $this->fail('A broken driver error should remain visible.');
        } catch (TypeError $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    public function testQueryWatcherUsesConfiguredPackageAndPathStackFilters(): void
    {
        $watcher = new class($this->app->make(Redactor::class), $this->app->make(PackageManifest::class), ['ignore_packages' => true, 'ignore_paths' => ['/custom/path']]) extends QueryWatcher {
            public function stackTraceIgnoredPaths(): array
            {
                return $this->ignoredPaths();
            }
        };

        $this->assertSame([
            dirname(__DIR__, 3) . '/vendor/',
            '/custom/path',
        ], $watcher->stackTraceIgnoredPaths());

        $watcher->setOptions([
            'ignore_packages' => false,
            'ignore_paths' => ['/custom/path'],
        ]);

        $this->assertSame([
            dirname(__DIR__, 3) . '/vendor/hypervel',
            '/custom/path',
        ], $watcher->stackTraceIgnoredPaths());
    }

    public function testQueryWatcherClassifiesGeneratedProxyFramesByTheirSourceFile(): void
    {
        // This repository keeps framework sources in src/, where applications have vendor/.
        $repositoryPath = dirname(__DIR__, 3);
        $sourceFile = (new ReflectionClass(ProxyFrameQueryWatcher::class))->getFileName();
        $watcher = new ProxyFrameQueryWatcher($this->app->make(Redactor::class), $this->app->make(PackageManifest::class), [
            'ignore_paths' => [
                $repositoryPath . '/src',
                $repositoryPath . '/vendor',
                $sourceFile,
            ],
        ]);

        $proxyFile = $this->directory . '/QueryWatcher.proxy.php';
        (new Filesystem)->put($proxyFile, '<?php return static fn (callable $callback) => $callback();');
        $proxy = require $proxyFile;

        ProxySources::with([$proxyFile => $sourceFile], function () use ($watcher, $proxy): void {
            $caller = $watcher->callerFromProxy($proxy);

            $this->assertSame(__FILE__, $caller['file']);
        });
    }

    /**
     * Create a query event and its test connection.
     *
     * @return array{QueryExecuted, Connection&DoubleInterface}
     */
    private function queryEvent(string $sql, array $bindings): array
    {
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getName')->returns('filemaker');
        $connection->expects('prepareBindings')->with($bindings)->returns($bindings);

        return [new QueryExecuted($sql, $bindings, 500, $connection), $connection];
    }
}
