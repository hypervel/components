<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Database\Connection;
use Hypervel\Database\Connectors\ConnectorInterface;
use Hypervel\Doctor\Diagnostics\DatabaseConnectionIsReachable;
use Hypervel\Doctor\Results\Link;
use Hypervel\Support\Facades\DB;
use Hypervel\Tests\Doctor\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;

use function array_keys;

class DatabaseConnectionIsReachableTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('databaseConfigurations')]
    public function testChecksTheDefaultDatabaseConnection(array $configuration): void
    {
        config([
            'database.default' => 'testing',
            'database.connections.testing' => $configuration,
            'database.connections.unused' => [
                'driver' => 'unsupported',
            ],
        ]);

        $result = $this->app->makeTransient(DatabaseConnectionIsReachable::class)->check();

        $this->assertSame('pass', $result->status->value, $result->details ?? '');
        $this->assertSame('database-connection-is-reachable.reachable', $result->code);
        $this->assertSame('The application can connect to the default database connection.', $result->summary);
    }

    /**
     * Provide named and URL-configured SQLite connections.
     */
    public static function databaseConfigurations(): array
    {
        return [
            'aliased connection' => [['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']],
            'URL configuration' => [['url' => 'sqlite:///:memory:']],
        ];
    }

    public function testReportsAnUndefinedDefaultConnection(): void
    {
        config(['database.default' => 'typo']);
        $result = $this->app->makeTransient(DatabaseConnectionIsReachable::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertSame('The default database connection [typo] is not configured.', $result->summary);
        $this->assertStringContainsString('DB_CONNECTION', $result->remediation);
        $this->assertEquals([Link::docs('database', 'configuration')], $result->links);
    }

    #[DataProvider('pdoTimeouts')]
    public function testAddsABoundedPdoTimeoutToTransientProbes(?int $timeout): void
    {
        $probe = new stdClass;
        $probe->configuration = null;

        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql' => [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => '5432',
                'database' => 'hypervel',
                'username' => 'root',
                'password' => '',
                'charset' => 'utf8',
                'prefix' => '',
                'search_path' => 'public',
                'options' => $timeout === null ? [] : [PDO::ATTR_TIMEOUT => $timeout],
            ],
        ]);

        $this->app->bind('db.connector.pgsql', fn (): ConnectorInterface => new class($probe) implements ConnectorInterface {
            /**
             * Capture the connector configuration.
             */
            public function __construct(private stdClass $probe)
            {
            }

            /**
             * Open a local PDO connection for the probe.
             *
             * @param array<string, mixed> $config
             */
            public function connect(array $config): PDO
            {
                $this->probe->configuration = $config;

                return new PDO('sqlite::memory:');
            }
        });

        $result = $this->app->makeTransient(DatabaseConnectionIsReachable::class)->check();

        $this->assertSame('pass', $result->status->value, $result->details ?? '');
        $this->assertIsArray($probe->configuration);
        $this->assertArrayNotHasKey('connect_timeout', $probe->configuration);
        $this->assertSame($timeout ?? 2, $probe->configuration['options'][PDO::ATTR_TIMEOUT]);
    }

    /**
     * Provide default and explicit PDO timeouts.
     */
    public static function pdoTimeouts(): array
    {
        return [[null], [7]];
    }

    public function testLinksToDatabaseConfigurationWhenTheConnectionCannotBeReached(): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql' => [
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'database' => 'hypervel',
            ],
        ]);

        $this->app->bind('db.connector.pgsql', fn (): ConnectorInterface => new class implements ConnectorInterface {
            /**
             * Simulate an unavailable database.
             *
             * @param array<string, mixed> $config
             */
            public function connect(array $config): PDO
            {
                throw new RuntimeException('Database unavailable.');
            }
        });

        $result = $this->app->makeTransient(DatabaseConnectionIsReachable::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertSame('Database unavailable.', $result->details);
        $this->assertEquals([Link::docs('database', 'configuration')], $result->links);
    }

    #[TestWith([['host' => ['offline', 'healthy']], '[host 1]'])]
    #[TestWith([['write' => [], 'read' => ['host' => ['healthy', 'offline']]], '[read record 1 host 2]'])]
    public function testHealthyHostCannotHideAnUnavailableHost(array $settings, string $label): void
    {
        config([
            'database.default' => 'testing',
            'database.connections.testing' => $settings + ['driver' => 'pgsql', 'database' => 'app', 'host' => 'primary'],
        ]);

        $connector = Double::for(ConnectorInterface::class)->strict();
        $connector->allows('connect')->resolves(static function (array $config): PDO {
            if ($config['host'] === 'offline') {
                throw new PDOException('Host unavailable.');
            }

            return new PDO('sqlite::memory:');
        });
        $this->app->instance('db.connector.pgsql', $connector->instance());

        $result = $this->app->makeTransient(DatabaseConnectionIsReachable::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertSame("{$label} Host unavailable.", $result->details);
    }

    #[DataProvider('customConnectionOutcomes')]
    public function testCustomDriverNeutralConnectionsAreProbedAndDisconnected(bool $fails): void
    {
        config([
            'database.default' => 'analytics',
            'database.connections.analytics' => ['driver' => 'custom', 'options' => 'transport-owned'],
        ]);
        $connection = Double::for(Connection::class)->strict();
        $version = $connection->expects('getServerVersion');

        if ($fails) {
            $version->throws(new RuntimeException('Custom transport unavailable.'));
        } else {
            $version->returns('1.0');
        }

        $connection->expects('disconnect');
        DB::extend('custom', function (array $configuration, string $name) use ($connection): Connection {
            $this->assertSame('analytics', $name);
            $this->assertSame('custom', $configuration['driver']);
            $this->assertSame('transport-owned', $configuration['options']);

            return $connection;
        });

        $result = $this->app->makeTransient(DatabaseConnectionIsReachable::class)->check();

        $this->assertSame($fails ? 'fail' : 'pass', $result->status->value);

        if ($fails) {
            $this->assertSame('Custom transport unavailable.', $result->details);
        }
    }

    /**
     * Provide successful and failing transport probes.
     */
    public static function customConnectionOutcomes(): array
    {
        return [[false], [true]];
    }

    public function testReportsInvalidPdoOptionsInsteadOfReplacingThem(): void
    {
        config([
            'database.default' => 'testing',
            'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'options' => false],
        ]);

        $result = $this->app->makeTransient(DatabaseConnectionIsReachable::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringContainsString('array_diff_key', $result->details);
    }

    #[DataProvider('splitConnections')]
    public function testProbesSelectableReadAndWriteRecords(string $suffix, bool $unreachable, array $expectedDatabases): void
    {
        config([
            'database.default' => 'testing' . $suffix,
            'database.connections.testing' => [
                'driver' => 'sqlite', 'database' => '/base',
                'options' => [PDO::ATTR_TIMEOUT => 7],
                'write' => ['database' => '/writer'],
                'read' => [
                    ['database' => '/reader-one'],
                    ['database' => '/reader-two', 'options' => [PDO::ATTR_CASE => PDO::CASE_LOWER]],
                ],
            ],
        ]);
        $probe = (object) ['configurations' => []];
        $this->app->bind('db.connector.sqlite', fn (): ConnectorInterface => new class($probe, $unreachable) implements ConnectorInterface {
            /**
             * Capture selected endpoint configurations.
             */
            public function __construct(private stdClass $probe, private bool $unreachable)
            {
            }

            /**
             * Connect each healthy record using a local database.
             */
            public function connect(array $config): PDO
            {
                $this->probe->configurations[$config['database']] = $config;
                if ($this->unreachable && $config['database'] === '/reader-two') {
                    throw new RuntimeException('Replica unavailable.');
                }

                return new PDO('sqlite::memory:');
            }
        });

        $result = $this->app->makeTransient(DatabaseConnectionIsReachable::class)->check();

        $this->assertSame($unreachable && $suffix !== '::write' ? 'fail' : 'pass', $result->status->value, $result->details ?? '');
        $this->assertSame($expectedDatabases, array_keys($probe->configurations));
        foreach ($probe->configurations as $database => $configuration) {
            $this->assertSame($database === '/reader-two' ? 2 : 7, $configuration['options'][PDO::ATTR_TIMEOUT]);
        }
        if ($result->status->value === 'fail') {
            $this->assertSame('[read record 2] Replica unavailable.', $result->details);
        }
    }

    /**
     * Provide default and explicit role selections with a failing replica.
     */
    public static function splitConnections(): array
    {
        return [
            'healthy split' => ['', false, ['/writer', '/reader-one', '/reader-two']],
            'unreachable replica' => ['', true, ['/writer', '/reader-one', '/reader-two']],
            'explicit read' => ['::read', true, ['/reader-one', '/reader-two']],
            'explicit write' => ['::write', true, ['/writer']],
        ];
    }

    #[TestWith([''])]
    #[TestWith(['::read'])]
    #[TestWith(['::write'])]
    public function testRejectsReadRecordExtensionsOnceForEveryRole(string $suffix): void
    {
        config([
            'database.default' => 'testing' . $suffix,
            'database.connections.testing' => [
                'driver' => 'sqlite', 'database' => ':memory:',
                'write' => [],
                'read' => ['driver' => 'replica'],
            ],
        ]);
        DB::extend('replica', static fn () => throw new RuntimeException('Unexpected extension resolution.'));

        $result = $this->app->makeTransient(DatabaseConnectionIsReachable::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertSame('The [read] driver [replica] must match the connection driver [sqlite] for [testing]. Use a separate named connection for a different driver.', $result->details);
    }
}
