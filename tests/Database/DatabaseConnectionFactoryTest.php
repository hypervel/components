<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Closure;
use Generator;
use Hypervel\Container\Container;
use Hypervel\Database\Capsule\Manager as DB;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\Connectors\ConnectorInterface;
use Hypervel\Database\QueryException;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Tests\Concerns\InteractsWithExceptionTraces;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use stdClass;

use function array_column;
use function count;

class DatabaseConnectionFactoryTest extends TestCase
{
    use InteractsWithExceptionTraces;
    use VerifiesDoubles;

    protected DB $db;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->db = new DB;

        $this->db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        $this->db->addConnection([
            'url' => 'sqlite:///:memory:',
        ], 'url');

        $this->db->addConnection([
            'driver' => 'sqlite',
            'read' => [
                'database' => ':memory:',
            ],
            'write' => [
                'database' => ':memory:',
            ],
        ], 'read_write');

        $this->db->setAsGlobal();
    }

    public function testConnectionCanBeCreated(): void
    {
        $this->assertInstanceOf(PDO::class, $this->db->getConnection()->getPdo());
        $this->assertInstanceOf(PDO::class, $this->db->getConnection()->getReadPdo());
        $this->assertInstanceOf(PDO::class, $this->db->getConnection('read_write')->getPdo());
        $this->assertInstanceOf(PDO::class, $this->db->getConnection('read_write')->getReadPdo());
        $this->assertInstanceOf(PDO::class, $this->db->getConnection('url')->getPdo());
        $this->assertInstanceOf(PDO::class, $this->db->getConnection('url')->getReadPdo());
    }

    public function testConnectionFromUrlHasProperConfig(): void
    {
        $this->db->addConnection([
            'url' => 'mysql://root:pass@db/local?strict=true',
            'unix_socket' => '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => false,
            'engine' => null,
        ], 'url-config');

        $this->assertEquals([
            'name' => 'url-config',
            'driver' => 'mysql',
            'database' => 'local',
            'host' => 'db',
            'username' => 'root',
            'password' => 'pass',
            'unix_socket' => '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
        ], $this->db->getConnection('url-config')->getConfig());
    }

    public function testParseConfigParsesUrlAndAddsDefaults(): void
    {
        $factory = new ConnectionFactory(new Container);

        $config = $factory->parseConfig([
            'url' => 'mysql://root:pass@db/local?strict=true',
            'prefix_indexes' => true,
        ], 'url-config');

        $this->assertSame('url-config', $config['name']);
        $this->assertSame('mysql', $config['driver']);
        $this->assertSame('local', $config['database']);
        $this->assertSame('db', $config['host']);
        $this->assertSame('root', $config['username']);
        $this->assertSame('pass', $config['password']);
        $this->assertSame('', $config['prefix']);
        $this->assertTrue($config['strict']);
        $this->assertTrue($config['prefix_indexes']);
    }

    public function testEndpointsResolveEveryCandidateIncludingInheritedSettingsAndUrlOverrides(): void
    {
        $factory = new ConnectionFactory(new Container);
        $config = ['url' => 'mysql://writer/app', 'host' => ''];
        $endpoints = $factory->endpoints($config, 'primary');

        $this->assertSame($endpoints['read'], $endpoints['write']);
        $this->assertSame('primary', $endpoints['write'][0]['name']);
        $this->assertSame('writer', $endpoints['write'][0]['host']);

        $split = $factory->endpoints($config + [
            'write' => [],
            'read' => [['host' => 'first'], ['url' => 'mysql://second/app']],
        ], 'primary');

        $this->assertSame($endpoints['write'], $split['write']);
        $this->assertSame(['first', 'second'], array_column($split['read'], 'host'));
    }

    #[TestWith(['pgsql', ''])]
    #[TestWith(['mysql', ['primary', '   ']])]
    #[TestWith(['mariadb', ['primary', false]])]
    public function testRejectsInvalidHostsBeforeSelectingAReplica(string $driver, array|string $host): void
    {
        $factory = new ConnectionFactory(new Container);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[orders] requires a host');
        $factory->make([
            'driver' => $driver,
            'database' => 'orders',
            'write' => ['host' => 'primary'],
            'read' => [['host' => 'replica'], ['host' => $host]],
        ], 'orders');
    }

    #[TestWith(['mysql', ['port' => null], 'port'])]
    #[TestWith(['mariadb', ['port' => 0], 'port'])]
    #[TestWith(['pgsql', ['port' => '65536', 'connect_via_port' => null], 'port'])]
    #[TestWith(['pgsql', ['host' => '/tmp', 'connect_via_port' => ''], 'connect_via_port'])]
    #[TestWith(['pgsql', ['connect_via_database' => ' '], 'connect_via_database'])]
    #[TestWith(['pgsql', ['sslmode' => ''], 'sslmode'])]
    #[TestWith(['pgsql', ['sslrootcert' => false], 'sslrootcert'])]
    public function testRejectsInvalidEndpointOptionsBeforeConnecting(string $driver, array $options, string $setting): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("[orders] requires a valid [{$setting}]");

        (new ConnectionFactory(new Container))->make($options + [
            'driver' => $driver, 'database' => 'orders', 'host' => 'server',
        ], 'orders');
    }

    public function testRoleOverridesAndSocketSelectionPrecedeHostValidation(): void
    {
        $factory = new ConnectionFactory(new Container);
        $endpoints = $factory->endpoints([
            'driver' => 'mysql',
            'host' => '',
            'port' => 'unused',
            'write' => ['unix_socket' => '/tmp/mysql.sock'],
            'read' => ['host' => '0', 'port' => '06379'],
        ]);

        $this->assertSame('/tmp/mysql.sock', $endpoints['write'][0]['unix_socket']);
        $this->assertSame('0', $endpoints['read'][0]['host']);
    }

    public function testInheritedHostsCannotRetryTheSameSocket(): void
    {
        $container = new Container;
        $connector = Double::for(ConnectorInterface::class)->strict();
        $connector->expects('connect')->throws(new PDOException('Socket unavailable'));
        $container->instance('db.connector.mysql', $connector);

        $connection = (new ConnectionFactory($container))->make([
            'driver' => 'mysql', 'database' => 'app', 'host' => ['primary', 'secondary'],
            'write' => ['unix_socket' => '/tmp/mysql.sock'], 'read' => [],
        ]);

        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('Socket unavailable');
        $connection->getPdo();
    }

    #[TestWith(['  '])]
    #[TestWith([true])]
    public function testInvalidSocketCannotSelectAnotherTransport(mixed $socket): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[orders] requires a nonblank unix_socket path');
        (new ConnectionFactory(new Container))->endpoints([
            'driver' => 'mariadb', 'host' => 'primary', 'unix_socket' => $socket,
        ], 'orders');
    }

    public function testExtensionEndpointsInheritWritersForReadsAndBaseSettingsForWrites(): void
    {
        $factory = new ConnectionFactory(new Container);
        $factory->extend('analytics', static fn () => throw new LogicException('Inspecting endpoints must not open a connection.'));
        $config = ['driver' => 'http', 'host' => 'primary'];
        $replicas = [['host' => 'first'], ['host' => 'second']];

        $writers = $factory->endpoints($config + ['write' => $replicas], 'analytics');
        $this->assertSame(['first', 'second'], array_column($writers['read'], 'host'));

        $this->assertSame($writers, $factory->endpoints($config + ['write' => $replicas, 'read' => []], 'analytics'));

        $readers = $factory->endpoints($config + ['read' => $replicas], 'analytics');
        $this->assertSame([$factory->parseConfig($config, 'analytics')], $readers['write']);
    }

    public function testExtensionRoleUrlCannotChangeTheDeclaredDriver(): void
    {
        $factory = new ConnectionFactory(new Container);
        $factory->extend('clickhouse', static fn () => throw new LogicException('Inspecting endpoints must not open a connection.'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The [read] driver [mysql] must match the connection driver [clickhouse]');

        $factory->endpoints(['driver' => 'clickhouse', 'read' => ['url' => 'mysql://replica/analytics']], 'analytics');
    }

    public function testHasReadConfigRequiresNonNullReadConfig(): void
    {
        $factory = new ConnectionFactory(new Container);

        $this->assertTrue($factory->hasReadConfig(['read' => []]));
        $this->assertFalse($factory->hasReadConfig(['read' => null]));
        $this->assertFalse($factory->hasReadConfig([]));
    }

    public function testConfigForReadDerivesSingleRoleReadConfig(): void
    {
        $factory = new ConnectionFactory(new Container);

        $config = $factory->configForRead([
            'driver' => 'mysql',
            'name' => 'mysql',
            'database' => 'app',
            'host' => 'write-host',
            'username' => 'root',
            'password' => '',
            'prefix' => 'app_',
            'read' => [
                'host' => ['read-one', 'read-two'],
                'username' => 'reader',
            ],
            'write' => [
                'host' => 'write-host',
            ],
        ]);

        $this->assertSame('mysql', $config['name']);
        $this->assertSame('mysql', $config['driver']);
        $this->assertSame('app', $config['database']);
        $this->assertSame('reader', $config['username']);
        $this->assertSame(['read-one', 'read-two'], $config['host']);
        $this->assertSame('app_', $config['prefix']);
        $this->assertSame(ConnectionName::READ, $config[Connection::READ_WRITE_TYPE_CONFIG_KEY]);
        $this->assertArrayNotHasKey('read', $config);
        $this->assertArrayNotHasKey('write', $config);
    }

    public function testConfigForReadParsesNestedReadUrl(): void
    {
        $factory = new ConnectionFactory(new Container);

        $config = $factory->configForRead([
            'driver' => 'mysql',
            'name' => 'mysql',
            'database' => 'write_database',
            'host' => 'write-host',
            'username' => 'writer',
            'password' => '',
            'read' => [
                'url' => 'mysql://reader:secret@read-host/read_database?strict=true',
            ],
            'write' => [
                'host' => 'write-host',
            ],
        ]);

        $this->assertSame('mysql', $config['name']);
        $this->assertSame('mysql', $config['driver']);
        $this->assertSame('read_database', $config['database']);
        $this->assertSame('read-host', $config['host']);
        $this->assertSame('reader', $config['username']);
        $this->assertSame('secret', $config['password']);
        $this->assertSame('', $config['prefix']);
        $this->assertTrue($config['strict']);
        $this->assertSame(ConnectionName::READ, $config[Connection::READ_WRITE_TYPE_CONFIG_KEY]);
        $this->assertArrayNotHasKey('url', $config);
        $this->assertArrayNotHasKey('read', $config);
        $this->assertArrayNotHasKey('write', $config);
    }

    public function testReadAndWriteConfigsParseTheirNestedUrls(): void
    {
        $factory = new ConnectionFactory(new Container);
        $config = [
            'driver' => 'mysql',
            'name' => 'mysql',
            'database' => 'primary_database',
            'host' => 'primary-host',
            'username' => 'primary',
            'password' => '',
            'prefix' => 'app_',
            'read' => [
                'url' => 'mysql2://reader:read-secret@read-host/read_database?strict=true',
            ],
            'write' => [
                'url' => 'mysql://writer:write-secret@write-host/write_database?charset=utf8mb4',
            ],
        ];

        $connection = $factory->make($config);
        $readConfig = (new ReflectionProperty(Connection::class, 'readConnectionConfig'))->getValue($connection);
        $writeConfig = $connection->getConfig();

        $this->assertSame('read_database', $readConfig['database']);
        $this->assertSame('read-host', $readConfig['host']);
        $this->assertSame('reader', $readConfig['username']);
        $this->assertSame('read-secret', $readConfig['password']);
        $this->assertTrue($readConfig['strict']);
        $this->assertSame('write_database', $writeConfig['database']);
        $this->assertSame('write-host', $writeConfig['host']);
        $this->assertSame('writer', $writeConfig['username']);
        $this->assertSame('write-secret', $writeConfig['password']);
        $this->assertSame('utf8mb4', $writeConfig['charset']);

        foreach ([$readConfig, $writeConfig] as $endpointConfig) {
            $this->assertSame('mysql', $endpointConfig['name']);
            $this->assertSame('app_', $endpointConfig['prefix']);
            $this->assertArrayNotHasKey('url', $endpointConfig);
            $this->assertArrayNotHasKey('read', $endpointConfig);
            $this->assertArrayNotHasKey('write', $endpointConfig);
        }
    }

    public function testEndpointConfigsPreserveInheritedValuesForPartialOverrides(): void
    {
        $factory = new ConnectionFactory(new Container);
        $config = [
            'driver' => 'mysql',
            'name' => 'mysql',
            'database' => 'primary_database',
            'host' => 'primary-host',
            'username' => 'primary',
            'password' => 'secret',
            'prefix' => 'app_',
            'read' => ['host' => 'read-host'],
            'write' => ['host' => 'write-host'],
        ];

        $readConfig = $factory->configForRead($config);
        $writeConfig = $factory->configForWrite($config);

        $this->assertSame('read-host', $readConfig['host']);
        $this->assertSame('write-host', $writeConfig['host']);

        foreach ([$readConfig, $writeConfig] as $endpointConfig) {
            $this->assertSame('primary_database', $endpointConfig['database']);
            $this->assertSame('primary', $endpointConfig['username']);
            $this->assertSame('secret', $endpointConfig['password']);
            $this->assertSame('app_', $endpointConfig['prefix']);
        }
    }

    public function testConfigForReadTreatsEmptyReadConfigAsBaseConfigWithReadRole(): void
    {
        $factory = new ConnectionFactory(new Container);

        $config = $factory->configForRead([
            'driver' => 'sqlite',
            'name' => 'default',
            'database' => '/database.sqlite',
            'read' => [],
            'write' => [],
        ]);

        $this->assertSame('default', $config['name']);
        $this->assertSame('sqlite', $config['driver']);
        $this->assertSame('/database.sqlite', $config['database']);
        $this->assertSame('', $config['prefix']);
        $this->assertSame(ConnectionName::READ, $config[Connection::READ_WRITE_TYPE_CONFIG_KEY]);
        $this->assertArrayNotHasKey('read', $config);
        $this->assertArrayNotHasKey('write', $config);
    }

    public function testSingleConnectionNotCreatedUntilNeeded(): void
    {
        $connection = $this->db->getConnection();
        $pdo = new ReflectionProperty($connection::class, 'pdo');
        $readPdo = new ReflectionProperty($connection::class, 'readPdo');

        $this->assertNotInstanceOf(PDO::class, $pdo->getValue($connection));
        $this->assertNotInstanceOf(PDO::class, $readPdo->getValue($connection));
    }

    public function testReadWriteConnectionsNotCreatedUntilNeeded(): void
    {
        $connection = $this->db->getConnection('read_write');
        $pdo = new ReflectionProperty($connection::class, 'pdo');
        $readPdo = new ReflectionProperty($connection::class, 'readPdo');

        $this->assertNotInstanceOf(PDO::class, $pdo->getValue($connection));
        $this->assertNotInstanceOf(PDO::class, $readPdo->getValue($connection));
    }

    public function testReadWriteConnectionSetsReadConnectionConfig(): void
    {
        $connection = $this->db->getConnection('read_write');

        $readConnectionConfig = new ReflectionProperty($connection::class, 'readConnectionConfig');

        $config = $readConnectionConfig->getValue($connection);

        $this->assertNotEmpty($config);
        $this->assertArrayHasKey('database', $config);
        $this->assertSame(':memory:', $config['database']);
    }

    public function testEndpointDefaultsApplyAfterMergingAndParsingUrls(): void
    {
        $factory = new ConnectionFactory(new Container);
        $connection = $factory->make([
            'driver' => 'mysql',
            'database' => 'app',
            'host' => 'primary',
            'prefix' => 'app_',
            'read' => ['url' => 'mysql://replica/app?prefix=null'],
            'write' => ['prefix' => null, 'name' => null],
        ], 'primary');

        $this->assertSame('primary', $connection->getName());
        $this->assertSame('', $connection->getTablePrefix());
        $this->assertSame('', (new ReflectionProperty(Connection::class, 'readConnectionConfig'))->getValue($connection)['prefix']);
    }

    #[TestWith(['read'])]
    #[TestWith(['write'])]
    public function testSplitRequiresBothRoles(string $role): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('both [read] and [write]');

        (new ConnectionFactory(new Container))->make([
            'driver' => 'sqlite',
            'database' => '/base.sqlite',
            $role => ['database' => '/other.sqlite'],
        ]);
    }

    public function testEndpointUrlsCannotSupplyTheBaseDriver(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('driver or URL');

        (new ConnectionFactory(new Container))->make([
            'read' => ['url' => 'mysql://replica/app'],
            'write' => ['url' => 'mysql://primary/app'],
        ]);
    }

    #[TestWith(['read', [['host' => 'first-reader'], ['url' => 'mariadb://second-reader/app']], 'mariadb'])]
    #[TestWith(['write', ['driver' => 'mariadb'], 'mariadb'])]
    #[TestWith(['read', ['driver' => null], 'null'])]
    public function testReadWriteConnectionsRejectMixedDriversBeforeEndpointSelection(string $role, array $endpoints, string $driver): void
    {
        $factory = new AlternatingReadConnectionFactory(new Container);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains("The [{$role}] driver [{$driver}] must match the connection driver [mysql]");

        $factory->make([
            'url' => 'mysql2://primary/app',
            'read' => ['host' => 'replica'],
            'write' => ['host' => 'primary'],
            $role => $endpoints,
        ]);
    }

    public function testQueryExceptionReportsTheReplicaUsedByTheReadConnection(): void
    {
        $replicas = [
            ['host' => 'first-reader', 'port' => 5432, 'options' => [PDO::ATTR_EMULATE_PREPARES => true]],
            ['host' => 'second-reader', 'port' => 5433, 'options' => [PDO::ATTR_EMULATE_PREPARES => false]],
        ];
        $query = 'SELECT * FROM doesnt_exist_table';
        $container = new Container;
        $pdo = Double::for(PDO::class)->strict();
        $pdo->expects('prepare')->with($query)->throws(new PDOException('Query failed'));
        $connectedConfig = null;
        $connector = Double::for(ConnectorInterface::class)->strict();
        $connector->expects('connect')->with(Argument::capture($connectedConfig))->returns($pdo);
        $container->instance('db.connector.pgsql', $connector);
        $factory = Double::for(new AlternatingReadConnectionFactory($container))->passthru();
        $connection = $factory->make([
            'driver' => 'pgsql',
            'database' => 'app',
            'write' => ['host' => 'primary'],
            'read' => $replicas,
        ], 'read-options');

        $this->assertSame($pdo, $connection->getReadPdo());
        $this->assertSame('first-reader', $connectedConfig['host']);
        $this->assertTrue($connectedConfig['options'][PDO::ATTR_EMULATE_PREPARES]);
        $this->assertSame(['true', 'false'], $connection->prepareBindings([true, false]));
        $factory->received('selectEndpoint')->with(Argument::any(), 'read')->times(1);

        try {
            $connection->select($query);
            $this->fail('Expected the read query to fail.');
        } catch (QueryException $exception) {
            $this->assertSame($connectedConfig['host'], $exception->getConnectionDetails()['host']);
            $this->assertSame($connectedConfig['port'], $exception->getConnectionDetails()['port']);
        }
    }

    public function testIfDriverIsntSetExceptionIsThrown(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Specify a driver or URL on the database connection.'));

        $container = new Container;
        $factory = new ConnectionFactory($container);
        $factory->createConnector(['foo']);
    }

    public function testExceptionIsThrownOnUnsupportedDriver(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Unsupported driver [foo]'));

        $container = Double::for(Container::class, override: true)->strict();
        $container->expects('bound')->returns(false);
        $factory = new ConnectionFactory($container->instance());
        $factory->createConnector(['driver' => 'foo']);
    }

    public function testConnectionConfigIsHiddenFromExceptionTraces(): void
    {
        $factory = new ConnectionFactory(new Container);
        $config = ['host' => '127.0.0.1', 'database' => 'app', 'password' => 'secret-password'];

        $this->assertTraceArgumentsHide('secret-password', fn () => $factory->make(['driver' => 'foo'] + $config));
        $this->assertTraceArgumentsHide(
            'secret-password',
            fn () => $factory->make(['driver' => 'mysql', 'lock_timeout' => 0] + $config)->getPdo(),
        );
        $this->assertTraceArgumentsHide(
            'secret-password',
            fn () => $factory->make(['url' => 'foo://root:secret-password@127.0.0.1/app']),
        );
    }

    public function testCustomConnectorsCanBeResolvedViaContainer(): void
    {
        $connector = Double::for(ConnectorInterface::class)->strict();
        $container = Double::for(Container::class, override: true)->strict();
        $container->expects('bound')->with('db.connector.foo')->returns(true);
        $container->expects('make')->with('db.connector.foo')->returns($connector);
        $factory = new ConnectionFactory($container->instance());

        $this->assertSame($connector, $factory->createConnector(['driver' => 'foo']));
    }

    public function testSqliteForeignKeyConstraints(): void
    {
        $this->db->addConnection([
            'url' => 'sqlite:///:memory:?foreign_key_constraints=true',
        ], 'constraints_set');

        $this->assertEquals(0, $this->db->getConnection()->select('PRAGMA foreign_keys')[0]->foreign_keys);

        $this->assertEquals(1, $this->db->getConnection('constraints_set')->select('PRAGMA foreign_keys')[0]->foreign_keys);
    }

    public function testSqliteBusyTimeout(): void
    {
        $this->db->addConnection([
            'url' => 'sqlite:///:memory:?busy_timeout=1234',
        ], 'busy_timeout_set');

        // Can't compare to 0, default value may be something else
        $this->assertNotSame(1234, $this->db->getConnection()->select('PRAGMA busy_timeout')[0]->timeout);

        $this->assertSame(1234, $this->db->getConnection('busy_timeout_set')->select('PRAGMA busy_timeout')[0]->timeout);
    }

    public function testSqliteSynchronous(): void
    {
        $this->db->addConnection([
            'url' => 'sqlite:///:memory:?synchronous=NORMAL',
        ], 'synchronous_set');

        $this->assertSame(2, $this->db->getConnection()->select('PRAGMA synchronous')[0]->synchronous);

        $this->assertSame(1, $this->db->getConnection('synchronous_set')->select('PRAGMA synchronous')[0]->synchronous);
    }

    public function testExtendWithDriverName(): void
    {
        $factory = new ConnectionFactory(new Container);
        $custom = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:');

        $factory->extend('sqlite', function (array $config, ?string $name) use ($custom): SQLiteConnection {
            return $custom;
        });

        $result = $factory->make(['driver' => 'sqlite', 'database' => ':memory:'], 'default');

        $this->assertSame($custom, $result);
    }

    public function testExtendWithConnectionName(): void
    {
        $factory = new ConnectionFactory(new Container);
        $custom = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:');

        $factory->extend('my-connection', function (array $config, ?string $name) use ($custom): SQLiteConnection {
            return $custom;
        });

        $result = $factory->make(['driver' => 'sqlite', 'database' => ':memory:'], 'my-connection');

        $this->assertSame($custom, $result);
    }

    public function testDriverExtensionTakesPrecedenceOverBuiltInDrivers(): void
    {
        $factory = new ConnectionFactory(new Container);
        $custom = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:');

        $factory->extend('sqlite', function () use ($custom): SQLiteConnection {
            return $custom;
        });

        $result = $factory->make(['driver' => 'sqlite', 'database' => ':memory:'], 'default');

        // Should use the extension, not the built-in SQLiteConnection creation
        $this->assertSame($custom, $result);
    }

    public function testConnectionNameExtensionTakesPrecedenceOverDriverExtension(): void
    {
        $factory = new ConnectionFactory(new Container);
        $connectionSpecific = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:');
        $driverLevel = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:');

        $factory->extend('my-conn', function () use ($connectionSpecific): SQLiteConnection {
            return $connectionSpecific;
        });
        $factory->extend('sqlite', function () use ($driverLevel): SQLiteConnection {
            return $driverLevel;
        });

        $result = $factory->make(['driver' => 'sqlite', 'database' => ':memory:'], 'my-conn');

        $this->assertSame($connectionSpecific, $result);
        $this->assertNotSame($driverLevel, $result);
    }

    public function testForgetExtensionRemovesExtension(): void
    {
        $factory = new ConnectionFactory(new Container);
        $custom = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:');

        $factory->extend('sqlite', function () use ($custom): SQLiteConnection {
            return $custom;
        });

        // Verify extension is active
        $this->assertSame($custom, $factory->make(['driver' => 'sqlite', 'database' => ':memory:'], 'default'));

        // Forget it
        $factory->forgetExtension('sqlite');

        // Normal creation should resume — result is a new SQLiteConnection, not our custom one
        $result = $factory->make(['driver' => 'sqlite', 'database' => ':memory:'], 'default');
        $this->assertNotSame($custom, $result);
        $this->assertInstanceOf(SQLiteConnection::class, $result);
    }

    public function testExtensionCallbackReceivesConfigAndName(): void
    {
        $factory = new ConnectionFactory(new Container);
        $receivedConfig = null;
        $receivedName = null;

        $factory->extend('sqlite', function (array $config, ?string $name) use (&$receivedConfig, &$receivedName): SQLiteConnection {
            $receivedConfig = $config;
            $receivedName = $name;

            return new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:');
        });

        $factory->make(['driver' => 'sqlite', 'database' => ':memory:'], 'my-conn');

        $this->assertSame('my-conn', $receivedName);
        $this->assertSame('sqlite', $receivedConfig['driver']);
        $this->assertSame(':memory:', $receivedConfig['database']);
        // parseConfig adds prefix and name
        $this->assertArrayHasKey('prefix', $receivedConfig);
        $this->assertSame('my-conn', $receivedConfig['name']);
    }

    public function testConfigFirstExtensionCreatesNeutralConnectionWithoutResolvingAConnector(): void
    {
        $container = Double::for(Container::class, override: true)->strict();
        $factory = new ConnectionFactory($container->instance());
        $receivedConfig = null;

        $factory->extend('http', function (array $config, ?string $name) use (&$receivedConfig): FactoryNonPdoConnection {
            $receivedConfig = $config;

            return new FactoryNonPdoConnection(
                $config['database'] ?? '',
                $config['prefix'],
                $config,
            );
        });

        $result = $factory->make([
            'driver' => 'http',
            'endpoint' => 'https://database.test',
        ], 'analytics');

        $this->assertInstanceOf(FactoryNonPdoConnection::class, $result);
        $this->assertSame('analytics', $result->getName());
        $this->assertSame('https://database.test', $result->getConfig('endpoint'));
        $this->assertSame('analytics', $receivedConfig['name']);
        $this->assertSame('http', $receivedConfig['driver']);
        $this->assertSame('https://database.test', $receivedConfig['endpoint']);
        $this->assertSame('', $receivedConfig['prefix']);
        $container->unused();
    }

    public function testConfigFirstExtensionReceivesLiteralUrlCredentials(): void
    {
        $factory = new ConnectionFactory(new Container);
        $factory->extend('http', static fn (array $config): FactoryNonPdoConnection => new FactoryNonPdoConnection(
            $config['database'],
            $config['prefix'],
            $config,
        ));

        $connection = $factory->make([
            'url' => 'http://0:18446744073709551615@true:8123/analytics',
            'username' => 'base-user',
            'password' => 'base-password',
        ], 'analytics');

        $this->assertInstanceOf(FactoryNonPdoConnection::class, $connection);
        $this->assertSame('0', $connection->getConfig('username'));
        $this->assertSame('18446744073709551615', $connection->getConfig('password'));
        $this->assertSame('true', $connection->getConfig('host'));
        $this->assertSame(8123, $connection->getConfig('port'));
    }

    public function testConnectionExtensionMustReturnANeutralConnection(): void
    {
        $factory = new ConnectionFactory(new Container);
        $factory->extend('http', static fn (): object => new stdClass);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Database connection extensions must return a Connection instance.');

        $factory->make(['driver' => 'http'], 'analytics');
    }

    public function testSharedInMemorySqliteUsesTheSamePdoSubclassAndWriteConfigForEveryGeneration(): void
    {
        $factory = new ConnectionFactory(new Container);
        $resolvedConfigs = [];
        Connection::resolverFor('sqlite', function (PDO|Closure $connection, string $database, string $prefix, array $config) use (&$resolvedConfigs): FactorySqliteConnection {
            $resolvedConfigs[] = $config;

            return new FactorySqliteConnection($connection, $database, $prefix, $config);
        });
        $config = [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'read' => ['database' => '/ignored.sqlite'],
            'write' => ['database' => ':memory:'],
        ];

        $initial = $factory->makeSharedInMemorySqliteConnection($config, 'memory');
        $pdo = $initial->getPdo();
        $replacement = $factory->makeSqliteFromSharedPdo($pdo, $config, 'memory');

        $this->assertInstanceOf(FactorySqliteConnection::class, $initial);
        $this->assertInstanceOf(FactorySqliteConnection::class, $replacement);
        $this->assertSame($pdo, $replacement->getPdo());
        $this->assertCount(2, $resolvedConfigs);
        $this->assertSame($resolvedConfigs[0], $resolvedConfigs[1]);
        $this->assertArrayNotHasKey('read', $resolvedConfigs[0]);
        $this->assertArrayNotHasKey('write', $resolvedConfigs[0]);

        $initial->refreshFrom($replacement);

        $this->assertSame($pdo, $initial->getPdo());
    }

    public function testSharedInMemorySqliteRejectsConfigFirstExtensionsBeforeConnectionCreation(): void
    {
        $factory = new ConnectionFactory(new Container);
        $factory->extend('sqlite', static fn (): FactoryNonPdoConnection => new FactoryNonPdoConnection);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(
            "Pooled in-memory SQLite connections cannot use config-first extensions. Use Connection::resolverFor('sqlite', ...) to register a PDO connection subclass."
        );

        $factory->makeSharedInMemorySqliteConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ], 'memory');
    }

    public function testSharedInMemorySqliteRejectsNameSpecificExtensionsBeforeConnectionCreation(): void
    {
        $factory = new ConnectionFactory(new Container);
        $factory->extend('memory', static fn (): FactoryNonPdoConnection => new FactoryNonPdoConnection);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(
            "Pooled in-memory SQLite connections cannot use config-first extensions. Use Connection::resolverFor('sqlite', ...) to register a PDO connection subclass."
        );

        $factory->makeSharedInMemorySqliteConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ], 'memory');
    }

    public function testSqlitePdoResolverMustReturnAPdoConnection(): void
    {
        $factory = new ConnectionFactory(new Container);
        Connection::resolverFor('sqlite', static fn (): FactoryNonPdoConnection => new FactoryNonPdoConnection);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('PDO connection resolvers must return a PdoConnection instance.');

        $factory->makeSharedInMemorySqliteConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ], 'memory');
    }
}

class FactorySqliteConnection extends SQLiteConnection
{
}

class AlternatingReadConnectionFactory extends ConnectionFactory
{
    protected int $readSelection = 0;

    /**
     * Select consecutive read records to expose repeated endpoint selection.
     */
    protected function selectEndpoint(array $endpoints, string $role): array
    {
        return $role === 'read' && isset($endpoints[$role][0])
            ? $endpoints[$role][$this->readSelection++ % count($endpoints[$role])]
            : parent::selectEndpoint($endpoints, $role);
    }
}

class FactoryNonPdoConnection extends Connection
{
    protected bool $driverResourcesPresent = true;

    /**
     * Run a select statement against the database.
     */
    public function select(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array
    {
        return [];
    }

    /**
     * Run a select statement and return a generator for the results.
     */
    public function cursor(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): Generator
    {
        yield from [];
    }

    /**
     * Execute an SQL statement.
     */
    public function statement(string $query, array $bindings = []): bool
    {
        return true;
    }

    /**
     * Run an SQL statement and get the number of affected rows.
     */
    public function affectingStatement(string $query, array $bindings = []): int
    {
        return 0;
    }

    /**
     * Run an unprepared query against the database.
     */
    public function unprepared(string $query): bool
    {
        return true;
    }

    /**
     * Determine whether the connection is responsive.
     */
    public function ping(): bool
    {
        return $this->driverResourcesPresent;
    }

    /**
     * Determine whether the driver is in a transaction.
     */
    public function inTransaction(): bool
    {
        return false;
    }

    /**
     * Get the database server version.
     */
    public function getServerVersion(): string
    {
        return '1.0';
    }

    /**
     * Get the default driver name.
     */
    protected function getDefaultDriverName(): string
    {
        return 'http';
    }

    /**
     * Escape a string for SQL.
     */
    protected function escapeString(string $value): string
    {
        return "'{$value}'";
    }

    /**
     * Determine whether driver resources are present.
     */
    protected function hasDriverResources(): bool
    {
        return $this->driverResourcesPresent;
    }

    /**
     * Disconnect the driver resources.
     */
    protected function disconnectDriverResources(): void
    {
        $this->forgetDriverResources();
    }

    /**
     * Forget the driver resources.
     */
    protected function forgetDriverResources(): void
    {
        $this->driverResourcesPresent = false;
    }

    /**
     * Replace the driver resources from a fresh connection.
     */
    protected function replaceDriverResources(Connection $fresh): void
    {
        /** @var self $fresh */
        $driverResourcesPresent = $fresh->driverResourcesPresent;

        try {
            $this->disconnectDriverResources();
        } finally {
            $this->driverResourcesPresent = $driverResourcesPresent;
        }
    }
}
