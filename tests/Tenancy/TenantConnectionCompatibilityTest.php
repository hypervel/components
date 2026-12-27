<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Connection;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\MySqlConnection;
use Hypervel\Tenancy\Database\TenantConnectionCompatibility;
use Hypervel\Tenancy\Models\Tenant;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Swoole\Coroutine\CanceledException;

class TenantConnectionCompatibilityTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Reject separate private in-memory SQLite databases.
     */
    public function testItRejectsSeparatePrivateSqliteDatabases(): void
    {
        $this->configureConnections(
            ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        );

        $errors = $this->checker()->errors('Workflow', 'workflow-check');

        $this->assertSame([
            'Workflow database connection [workflow-check] and tenant connection [tenant-check] differ in [write endpoint].',
        ], $errors);
    }

    /**
     * Report the exact configured location property that differs.
     *
     * @param array<string, mixed> $tenant
     * @param array<string, mixed> $workflow
     */
    #[DataProvider('configuredLocationMismatchProvider')]
    public function testItReportsTheExactConfiguredLocationMismatch(
        array $tenant,
        array $workflow,
        string $property,
    ): void {
        $this->configureConnections($tenant, $workflow);

        $this->assertSame([
            "Workflow database connection [workflow-check] and tenant connection [tenant-check] differ in [{$property}].",
        ], $this->checker()->errors('Workflow', 'workflow-check'));
    }

    /**
     * Provide configured authoritative-location mismatches.
     *
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, string}>
     */
    public static function configuredLocationMismatchProvider(): iterable
    {
        yield 'driver' => [
            ['driver' => 'mysql', 'host' => 'database.internal', 'database' => 'application'],
            ['driver' => 'pgsql', 'host' => 'database.internal', 'database' => 'application'],
            'database driver',
        ];
        yield 'endpoint' => [
            ['driver' => 'mysql', 'host' => 'first.internal', 'database' => 'application'],
            ['driver' => 'mysql', 'host' => 'second.internal', 'database' => 'application'],
            'write endpoint',
        ];
        yield 'database' => [
            ['driver' => 'mysql', 'host' => 'database.internal', 'database' => 'tenant'],
            ['driver' => 'mysql', 'host' => 'database.internal', 'database' => 'workflow'],
            'database',
        ];
        yield 'prefix' => [
            ['driver' => 'mysql', 'host' => 'database.internal', 'database' => 'application', 'prefix' => 'tenant_'],
            ['driver' => 'mysql', 'host' => 'database.internal', 'database' => 'application', 'prefix' => 'workflow_'],
            'table prefix',
        ];
    }

    /**
     * Accept an identical named shared-cache SQLite database.
     */
    public function testItAcceptsSharedMemorySqliteDatabases(): void
    {
        $database = 'file:workflow-check?mode=memory&cache=shared';
        $this->configureConnections(
            ['driver' => 'sqlite', 'database' => $database, 'prefix' => ''],
            ['driver' => 'sqlite', 'database' => $database, 'prefix' => ''],
        );

        $this->assertSame([], $this->checker()->errors('Workflow', 'workflow-check'));
    }

    /**
     * Compare the live MySQL database selected by both write sessions.
     */
    public function testItChecksLiveMysqlDatabaseSelection(): void
    {
        $configuration = [
            'driver' => 'mysql',
            'host' => 'database.internal',
            'port' => 3306,
            'database' => 'application',
            'prefix' => '',
        ];
        $this->configureConnections($configuration, $configuration);
        $database = Double::for(DatabaseManager::class)->strict();
        $workflow = $this->serverConnection('', [
            'database_name' => 'workflow',
        ]);
        $tenant = $this->serverConnection('', [
            'database_name' => 'application',
        ]);
        $database->expects('connection')
            ->with('workflow-check')
            ->returns($workflow);
        $database->expects('connection')
            ->with('tenant-check')
            ->returns($tenant);

        $this->assertSame([
            'The Workflow and tenant connections use different MySQL or MariaDB databases.',
        ], $this->checker($database)->errors('Workflow', 'workflow-check'));
    }

    /**
     * Fail closed when a live database identity cannot be read.
     */
    public function testItRejectsAnIncompleteLiveDatabaseIdentity(): void
    {
        $configuration = [
            'driver' => 'mysql',
            'host' => 'database.internal',
            'port' => 3306,
            'database' => 'application',
            'prefix' => '',
        ];
        $this->configureConnections($configuration, $configuration);
        $database = Double::for(DatabaseManager::class)->strict();
        $workflow = Double::for(Connection::class)->strict();
        $tenant = Double::for(Connection::class)->strict();
        $workflow->expects('withoutPretending')
            ->resolves(static fn (Closure $callback): mixed => $callback());
        $workflow->expects('selectOne')
            ->returns(null);
        $database->expects('connection')
            ->with('workflow-check')
            ->returns($workflow);
        $database->expects('connection')
            ->with('tenant-check')
            ->returns($tenant);

        $this->assertSame([
            'Workflow database connection [workflow-check] and tenant connection [tenant-check] could not be inspected through their authoritative write sessions: The MySQL identity query returned an incomplete result.',
        ], $this->checker($database)->errors('Workflow', 'workflow-check'));
    }

    public function testCancellationPropagatesDuringLiveConnectionInspection(): void
    {
        $configuration = ['driver' => 'mysql', 'host' => 'db', 'database' => 'app'];
        $this->configureConnections($configuration, $configuration);
        $database = Double::for(DatabaseManager::class)->strict();
        $cancelled = new CanceledException('Connection cancelled');
        $database->expects('connection')->with('workflow-check')->throws($cancelled);

        $this->expectExceptionObject($cancelled);
        $this->checker($database)->errors('Workflow', 'workflow-check');
    }

    /**
     * Compare PostgreSQL cluster lineage, database, schema, and prefix.
     */
    public function testItChecksLivePostgresIdentity(): void
    {
        $configuration = [
            'driver' => 'pgsql',
            'host' => 'database.internal',
            'port' => 5432,
            'database' => 'application',
            'prefix' => '',
        ];
        $this->configureConnections($configuration, $configuration);
        $database = Double::for(DatabaseManager::class)->strict();
        $workflow = $this->serverConnection('workflow_', [
            'database_name' => 'application',
            'schema_name' => 'workflow',
            'system_identifier' => 'first',
        ]);
        $tenant = $this->serverConnection('', [
            'database_name' => 'application',
            'schema_name' => 'public',
            'system_identifier' => 'second',
        ]);
        $database->expects('connection')
            ->with('workflow-check')
            ->returns($workflow);
        $database->expects('connection')
            ->with('tenant-check')
            ->returns($tenant);

        $this->assertSame([
            'The Workflow and tenant connections belong to different PostgreSQL cluster lineages.',
            'The Workflow and tenant connections use different PostgreSQL schemas.',
            'The Workflow and tenant connections use different table prefixes.',
        ], $this->checker($database)->errors('Workflow', 'workflow-check'));
    }

    public function testSharesDatabasePropagatesLiveInspectionFailuresInsteadOfTreatingThemAsGlobal(): void
    {
        $configuration = [
            'driver' => 'pgsql',
            'host' => 'database.internal',
            'port' => 5432,
            'database' => 'application',
            'prefix' => '',
        ];
        $this->configureConnections($configuration, $configuration);

        $this->assertTrue($this->checker()->sharesDatabase('tenant-check'));

        $differentDatabase = $configuration;
        $differentDatabase['database'] = 'analytics';
        config()->set('database.connections.analytics-check', $differentDatabase);
        $this->assertFalse($this->checker()->sharesDatabase('analytics-check'));

        $failure = new RuntimeException('connection refused');
        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('connection')
            ->with('workflow-check')
            ->throws($failure);

        try {
            $this->checker($database)->sharesDatabase('workflow-check');
            $this->fail('Expected live inspection failure to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    public function testItNormalizesConnectionRoleSuffixes(): void
    {
        $configuration = [
            'driver' => 'pgsql',
            'host' => 'database.internal',
            'port' => 5432,
            'database' => 'application',
            'prefix' => '',
        ];
        $this->configureConnections($configuration, $configuration);

        $this->assertTrue($this->checker()->sharesDatabase('tenant-check::write'));
        $this->assertTrue($this->checker()->sharesDatabase('tenant-check::read'));
        $this->assertSame([], $this->checker()->errors('Workflow', 'tenant-check::write'));
        $this->assertThrows(
            fn (): array => $this->checker()->errors('Workflow', 'tenant-check::read'),
            InvalidArgumentException::class,
        );
    }

    public function testWriteOverridesWinOverParentUrlInConfiguredComparison(): void
    {
        $this->configureConnections(
            ['driver' => 'sqlite', 'database' => '/tmp/shared-url-check.sqlite', 'prefix' => ''],
            [
                'url' => 'sqlite:///tmp/different-url-check.sqlite',
                'read' => ['database' => '/tmp/replica-url-check.sqlite'],
                'write' => ['database' => '/tmp/shared-url-check.sqlite'],
                'prefix' => '',
            ],
        );

        $this->assertTrue($this->checker()->sharesDatabase('workflow-check'));
        $this->assertSame([], $this->checker()->errors('Workflow', 'workflow-check'));
    }

    public function testPostgresConnectViaOverridesMatchDirectPoolerAndLogicalEndpointsAndIgnoreUnixSocket(): void
    {
        $base = [
            'driver' => 'pgsql',
            'host' => 'database.internal',
            'port' => 5432,
            'database' => 'application',
            'prefix' => '',
        ];
        $pooled = [
            ...$base,
            'connect_via_port' => 6432,
            'connect_via_database' => 'app_pool',
            'unix_socket' => '/tmp/ignored-by-pgsql.sock',
        ];
        $directPooler = [
            ...$base,
            'port' => 6432,
            'database' => 'app_pool',
        ];

        $this->configureConnections($pooled, $directPooler);
        config()->set([
            'database.connections.direct-logical' => $base,
            'database.connections.partial-overlap' => [...$directPooler, 'host' => ['database.internal', 'standby.internal']],
            'database.connections.unrelated-pgsql' => [...$base, 'port' => 5433, 'database' => 'analytics'],
        ]);

        $database = Double::for(DatabaseManager::class)->strict();
        $identity = [
            'database_name' => 'application',
            'schema_name' => 'public',
            'system_identifier' => 'cluster-1',
        ];
        $database->expects('connection')->with('workflow-check')->returns($this->serverConnection('', $identity));
        $database->expects('connection')->with('direct-logical')->returns($this->serverConnection('', $identity));
        $database->expects('connection')->with('tenant-check')->times(2)->returns(
            $this->serverConnection('', $identity),
            $this->serverConnection('', $identity),
        );

        $checker = $this->checker($database);
        $this->assertSame([], $checker->errors('Workflow', 'workflow-check'));
        $this->assertSame([], $checker->errors('Workflow', 'direct-logical'));
        // An unmatched second writer fails configured validation before opening any connection.
        $this->assertSame([
            'Workflow database connection [partial-overlap] and tenant connection [tenant-check] differ in [write endpoint].',
        ], $checker->errors('Workflow', 'partial-overlap'));
        $this->assertSame([
            'Workflow database connection [unrelated-pgsql] and tenant connection [tenant-check] differ in [write endpoint].',
        ], $checker->errors('Workflow', 'unrelated-pgsql'));
    }

    public function testLiveIdentityChecksRunWithoutPretendingAndRestorePretendMode(): void
    {
        $configuration = [
            'driver' => 'mysql',
            'host' => 'database.internal',
            'port' => 3306,
            'database' => 'application',
            'prefix' => '',
        ];
        $this->configureConnections($configuration, $configuration);

        $pdo = new PDO('sqlite::memory:');
        $makeConnection = static fn (): Connection => new class($pdo, 'application', '', $configuration) extends MySqlConnection {
            public function selectOne(string $query, array $bindings = [], bool $useReadPdo = true): mixed
            {
                return $this->pretending() ? null : (object) ['database_name' => 'application'];
            }
        };
        $tenant = $makeConnection();
        $workflow = $makeConnection();

        $database = Double::for(DatabaseManager::class)->strict();
        $database->expects('connection')->with('workflow-check')->returns($workflow);
        $database->expects('connection')->with('tenant-check')->returns($tenant);

        $shared = null;
        $stillPretending = false;

        $tenant->pretend(function (Connection $connection) use ($database, &$shared, &$stillPretending): void {
            $shared = $this->checker($database)->sharesDatabase('workflow-check');
            $stillPretending = $connection->pretending();
        });

        $this->assertTrue($shared);
        $this->assertTrue($stillPretending);
        $this->assertFalse($tenant->pretending());
    }

    /**
     * Configure dedicated tenant and Workflow connections.
     *
     * @param array<string, mixed> $tenant
     * @param array<string, mixed> $workflow
     */
    protected function configureConnections(
        array $tenant,
        array $workflow,
    ): void {
        config()->set('database.default', 'tenant-check');
        config()->set('database.connections.tenant-check', $tenant);
        config()->set('database.connections.workflow-check', $workflow);
        config()->set('tenancy.tenant_model', Tenant::class);
    }

    /**
     * Create the connection compatibility check.
     */
    protected function checker(
        ?DatabaseManager $database = null,
    ): TenantConnectionCompatibility {
        return new TenantConnectionCompatibility(
            $database ?? Double::for(DatabaseManager::class)->strict(),
            $this->app->make(Repository::class),
            $this->app->make(ConnectionFactory::class),
        );
    }

    /**
     * Create one live server-connection mock.
     *
     * @param array<string, string> $identity
     */
    protected function serverConnection(
        string $prefix,
        array $identity,
    ): Connection {
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('withoutPretending')
            ->resolves(static fn (Closure $callback): mixed => $callback());
        $connection->expects('selectOne')
            ->returns((object) $identity);
        $connection->expects('getTablePrefix')
            ->returns($prefix);

        return $connection;
    }
}
