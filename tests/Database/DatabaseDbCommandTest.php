<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Config\Repository;
use Hypervel\Console\OutputStyle;
use Hypervel\Console\View\Components\Factory;
use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\Console\DbCommand;
use Hypervel\Database\DatabaseCliManager;
use Hypervel\Tests\Concerns\InteractsWithExceptionTraces;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use UnexpectedValueException;

use function array_merge;
use function array_replace;

class DatabaseDbCommandTest extends TestCase
{
    use InteractsWithExceptionTraces;
    use VerifiesDoubles;

    public function testDbCommandReadAndWriteOptionsUsePooledConnectionBranches(): void
    {
        $connections = [
            'pgsql' => [
                'driver' => 'pgsql',
                'host' => 'pooler-host',
                'port' => 6432,
                'migrations_connection' => 'pgsql-direct',
                'read' => [
                    'host' => ['read-pooler-host', 'read-pooler-host-2'],
                    'port' => 6433,
                ],
                'write' => ['host' => 'write-pooler-host', 'port' => 6434],
            ],
        ];

        $readConnection = $this->getConnection($connections, ['connection' => 'pgsql', '--read' => true]);
        $writeConnection = $this->getConnection($connections, ['connection' => 'pgsql', '--write' => true]);

        $this->assertSame('read-pooler-host', $readConnection['host']);
        $this->assertSame(6433, $readConnection['port']);
        $this->assertSame('write-pooler-host', $writeConnection['host']);
        $this->assertSame(6434, $writeConnection['port']);
    }

    public function testReadOptionMergesFirstListConfigAndStripsReadWriteConfig(): void
    {
        $connection = $this->getConnection([
            'mysql' => $this->mysqlConfig([
                'read' => [
                    ['host' => 'read-one', 'username' => 'reader-one'],
                    ['host' => 'read-two', 'username' => 'reader-two'],
                ],
                'write' => [
                    ['host' => 'write-one'],
                ],
            ]),
        ], [
            'connection' => 'mysql',
            '--read' => true,
        ]);

        $this->assertSame('read-one', $connection['host']);
        $this->assertSame('reader-one', $connection['username']);
        $this->assertArrayNotHasKey('read', $connection);
        $this->assertArrayNotHasKey('write', $connection);
    }

    public function testWriteOptionMergesFirstListConfigAndStripsReadWriteConfig(): void
    {
        $connection = $this->getConnection([
            'mysql' => $this->mysqlConfig([
                'read' => [
                    ['host' => 'read-one'],
                ],
                'write' => [
                    ['host' => 'write-one', 'username' => 'writer-one'],
                    ['host' => 'write-two', 'username' => 'writer-two'],
                ],
            ]),
        ], [
            'connection' => 'mysql',
            '--write' => true,
        ]);

        $this->assertSame('write-one', $connection['host']);
        $this->assertSame('writer-one', $connection['username']);
        $this->assertArrayNotHasKey('read', $connection);
        $this->assertArrayNotHasKey('write', $connection);
    }

    public function testEmptyReadConfigReturnsBaseConfigWithoutReadWriteConfig(): void
    {
        $connection = $this->getConnection([
            'mysql' => $this->mysqlConfig([
                'read' => [],
                'write' => [
                    'host' => 'write-one',
                ],
            ]),
        ], [
            'connection' => 'mysql',
            '--read' => true,
        ]);

        $this->assertSame('write-host', $connection['host']);
        $this->assertArrayNotHasKey('read', $connection);
        $this->assertArrayNotHasKey('write', $connection);
    }

    public function testDefaultConnectionIsReadFromConfigRepository(): void
    {
        $connection = $this->getConnection([
            'mysql' => ['driver' => 'mysql', 'host' => 'write-host'],
        ]);

        $this->assertSame('write-host', $connection['host']);
    }

    #[DataProvider('hostConfigurations')]
    public function testHostListsAreNormalizedAfterRoleSelection(array $configuration, array $input, string $expected): void
    {
        $connection = $this->getConnection([
            'mysql' => ['driver' => 'mysql'] + $configuration,
        ], $input);

        $this->assertSame($expected, $connection['host']);
    }

    /**
     * Provide base and role host lists.
     */
    public static function hostConfigurations(): array
    {
        return [
            'filtered hosts' => [['host' => [1 => 'first', 'second']], [], 'first'],
            'empty read override' => [['write' => [], 'host' => ['first', 'second'], 'read' => []], ['--read' => true], 'first'],
        ];
    }

    public function testSocketReplacesTheInheritedHostList(): void
    {
        $connection = $this->getConnection(['mysql' => [
            'driver' => 'mysql', 'database' => 'app', 'host' => 'primary',
            'read' => ['host' => [], 'unix_socket' => '/tmp/read.sock'], 'write' => [],
        ]], ['--read' => true]);

        $this->assertContains('--socket=/tmp/read.sock', (new DbCommand)->commandArguments($connection));
    }

    public function testUnknownConnectionUsesTheCommandSpecificError(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessageIs('Invalid database connection [missing].');

        $this->getConnection([], ['connection' => 'missing']);
    }

    public function testUrlConfigIsParsedBeforeReadWriteMerge(): void
    {
        $connection = $this->getConnection([
            'mysql' => [
                'url' => 'mysql://root:secret@write-host/app?strict=true',
                'write' => [],
                'read' => [
                    'host' => ['read-one', 'read-two'],
                ],
            ],
        ], [
            'connection' => 'mysql',
            '--read' => true,
        ]);

        $this->assertSame('mysql', $connection['driver']);
        $this->assertSame('app', $connection['database']);
        $this->assertSame('read-one', $connection['host']);
        $this->assertSame('root', $connection['username']);
        $this->assertSame('secret', $connection['password']);
        $this->assertTrue($connection['strict']);
        $this->assertArrayNotHasKey('read', $connection);
        $this->assertArrayNotHasKey('write', $connection);
    }

    #[DataProvider('roleUrls')]
    public function testRoleUrlOverridesBaseUrlAndRoleFields(
        string $role,
        array $override,
        string $password = 'role-secret',
    ): void {
        $connection = $this->getConnection([
            'mysql' => $this->mysqlConfig([
                'url' => 'mysql://base-user:base-secret@base-host:3306/base_database?charset=latin1',
                $role => $override,
            ]),
        ], ['--' . $role => true]);

        $this->assertSame('mysql', $connection['driver']);
        $this->assertSame('role-host', $connection['host']);
        $this->assertSame(3307, $connection['port']);
        $this->assertSame('role_database', $connection['database']);
        $this->assertSame('role-user', $connection['username']);
        $this->assertSame($password, $connection['password']);
        $this->assertSame('utf8mb4', $connection['charset']);
        $this->assertArrayNotHasKey('url', $connection);
        $this->assertArrayNotHasKey('read', $connection);
        $this->assertArrayNotHasKey('write', $connection);
    }

    /**
     * Provide associative and list-valued role overrides with their own URLs.
     */
    public static function roleUrls(): array
    {
        $override = [
            'url' => 'mysql://role-user:role-secret@role-host:3307/role_database?charset=utf8mb4',
            'host' => 'record-host',
            'port' => 3308,
            'database' => 'record_database',
            'username' => 'record-user',
            'password' => 'record-secret',
            'charset' => 'ascii',
        ];

        return [
            'associative read' => ['read', $override],
            'first write record' => ['write', [$override, ['url' => 'mysql://ignored/app']]],
            'literal numeric password' => [
                'read',
                array_replace($override, [
                    'url' => 'mysql://role-user:123456@role-host:3307/role_database?charset=utf8mb4',
                ]),
                '123456',
            ],
        ];
    }

    public function testPartialRoleUrlPreservesInheritedValues(): void
    {
        $connection = $this->getConnection([
            'mysql' => $this->mysqlConfig([
                'url' => 'mysql://base-user:base-secret@base-host:3306/base_database?charset=utf8mb4',
                'read' => ['url' => 'mysql://read-host'],
            ]),
        ], ['--read' => true]);

        $this->assertSame('read-host', $connection['host']);
        $this->assertSame(3306, $connection['port']);
        $this->assertSame('base_database', $connection['database']);
        $this->assertSame('base-user', $connection['username']);
        $this->assertSame('base-secret', $connection['password']);
        $this->assertSame('utf8mb4', $connection['charset']);
        $this->assertArrayNotHasKey('url', $connection);
    }

    public function testRoleUrlHostListUsesTheFirstHost(): void
    {
        $connection = $this->getConnection([
            'mysql' => $this->mysqlConfig([
                'read' => ['url' => 'mysql://url-host/app?host[]=read-one&host[]=read-two'],
            ]),
        ], ['--read' => true]);

        $this->assertSame('read-one', $connection['host']);
    }

    #[TestWith(['read'])]
    #[TestWith(['write'])]
    public function testMalformedRoleUrlFailsEvenIfUnselected(string $role): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The database configuration URL is malformed.');

        $this->getConnection([
            'mysql' => $this->mysqlConfig([
                $role => ['url' => 'mysql://host:invalid/app'],
            ]),
        ], ['--read' => true]);
    }

    #[TestWith([[]])]
    #[TestWith([['--read' => true, '--write' => true]])]
    public function testSplitRequiresOneRoleEvenWithABaseHost(array $options): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Specify exactly one of --read or --write for database connection [mysql].');

        $this->getConnection(['mysql' => $this->mysqlConfig(['host' => 'third-host'])], $options);
    }

    public function testReadAndWriteAreMutuallyExclusiveEvenWithoutASplit(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('--read or --write');

        $this->getConnection(['mysql' => ['driver' => 'mysql', 'host' => 'primary']], ['--read' => true, '--write' => true]);
    }

    #[DataProvider('mysqlDrivers')]
    public function testMysqlClientsUseTheExistingArguments(string $driver): void
    {
        $command = new DbCommand;
        $connection = $this->mysqlConfig(['driver' => $driver]);

        $this->assertSame($driver, $command->getCommand($connection));
        $this->assertSame([
            '--host=write-host', '--port=3306', '--user=root', 'app',
        ], $command->commandArguments($connection));
        $this->assertSame([], $command->commandEnvironment($connection));
    }

    #[DataProvider('mysqlDrivers')]
    public function testMysqlClientsIncludeConfiguredOptionalArguments(string $driver): void
    {
        $command = new DbCommand;
        $connection = $this->mysqlConfig([
            'driver' => $driver,
            'password' => 'secret',
            'unix_socket' => '/tmp/mysql.sock',
            'charset' => 'utf8mb4',
        ]);

        // Like the connector, the client connects through the socket rather than the TCP host.
        $this->assertSame([
            '--host=localhost', '--protocol=SOCKET', '--socket=/tmp/mysql.sock',
            '--user=root', '--default-character-set=utf8mb4', 'app',
        ], $command->commandArguments($connection));
        $this->assertSame(['MYSQL_PWD' => 'secret'], $command->commandEnvironment($connection));
    }

    #[DataProvider('mysqlDrivers')]
    public function testMysqlClientsPreserveZeroPassword(string $driver): void
    {
        $command = new DbCommand;
        $connection = $this->mysqlConfig(['driver' => $driver, 'password' => '0']);

        $this->assertSame([
            '--host=write-host', '--port=3306', '--user=root', 'app',
        ], $command->commandArguments($connection));
        $this->assertSame(['MYSQL_PWD' => '0'], $command->commandEnvironment($connection));
    }

    #[DataProvider('mysqlDrivers')]
    public function testMysqlClientsOmitAbsentOptions(string $driver): void
    {
        $command = new DbCommand;
        $connection = $this->mysqlConfig(['driver' => $driver]);
        unset($connection['port'], $connection['username'], $connection['password']);

        $this->assertSame(['--host=write-host', 'app'], $command->commandArguments($connection));
        $this->assertSame([], $command->commandEnvironment($connection));
    }

    /**
     * Provide the drivers that share MySQL client argument formatting.
     */
    public static function mysqlDrivers(): array
    {
        return [['mysql'], ['mariadb']];
    }

    public function testPostgresUsesEnvironmentVariablesWithoutChangingArguments(): void
    {
        $command = new DbCommand;
        $connection = $this->mysqlConfig([
            'driver' => 'pgsql', 'port' => 5432, 'password' => 'secret',
        ]);

        $this->assertSame('psql', $command->getCommand($connection));
        $this->assertSame(['app'], $command->commandArguments($connection));
        $this->assertSame([
            'PGUSER' => 'root',
            'PGHOST' => 'write-host',
            'PGPORT' => 5432,
            'PGPASSWORD' => 'secret',
        ], $command->commandEnvironment($connection));
        $this->assertSame(['app'], $command->commandArguments($connection));
    }

    public function testPostgresUsesThePoolerRouteAndTlsSettings(): void
    {
        $command = new DbCommand;
        $connection = [
            'driver' => 'pgsql', 'database' => 'app', 'port' => 5432,
            'connect_via_database' => 'alias', 'connect_via_port' => 6432,
            'sslmode' => 'verify-full', 'sslrootcert' => 'ca.pem',
        ];

        $this->assertSame(['alias'], $command->commandArguments($connection));
        $this->assertSame([
            'PGPORT' => 6432, 'PGSSLMODE' => 'verify-full', 'PGSSLROOTCERT' => 'ca.pem',
        ], $command->commandEnvironment($connection));
    }

    public function testPostgresPreservesZeroCredentials(): void
    {
        $connection = $this->mysqlConfig([
            'driver' => 'pgsql', 'port' => 5432, 'username' => '0', 'password' => '0',
        ]);

        $this->assertSame([
            'PGUSER' => '0',
            'PGHOST' => 'write-host',
            'PGPORT' => 5432,
            'PGPASSWORD' => '0',
        ], (new DbCommand)->commandEnvironment($connection));
    }

    public function testPostgresAcceptsOmittedCredentials(): void
    {
        $connection = $this->mysqlConfig(['driver' => 'pgsql', 'port' => 5432]);
        unset($connection['username'], $connection['password']);

        $this->assertSame([
            'PGHOST' => 'write-host',
            'PGPORT' => 5432,
        ], (new DbCommand)->commandEnvironment($connection));
    }

    public function testPostgresOmitsEmptyEnvironmentVariables(): void
    {
        $command = new DbCommand;
        $connection = $this->mysqlConfig([
            'driver' => 'pgsql', 'port' => null, 'username' => '',
        ]);
        unset($connection['host']);

        $this->assertSame([], $command->commandEnvironment($connection));
    }

    public function testSqliteConfigurationDoesNotRequireAHost(): void
    {
        $command = new DbCommand;
        $connection = ['driver' => 'sqlite', 'database' => '/tmp/app database.sqlite'];

        $this->assertSame('sqlite3', $command->getCommand($connection));
        $this->assertSame(['/tmp/app database.sqlite'], $command->commandArguments($connection));
        $this->assertNull($command->commandEnvironment($connection));
    }

    public function testUnknownDriverHasATargetedExtensionError(): void
    {
        $failure = $this->assertTraceArgumentsHide('private-password', static fn () => (new DbCommand)->getCommand([
            'driver' => 'custom', 'password' => 'private-password',
        ]));

        $this->assertInstanceOf(UnexpectedValueException::class, $failure);
        $this->assertSame('Unsupported database CLI driver [custom]. Register a resolver using DatabaseCliManager::extend().', $failure->getMessage());
    }

    #[DataProvider('connectionsWithoutAnEndpoint')]
    public function testMissingBuiltInHostReturnsFailure(array $connection, array $options): void
    {
        $command = new DbCommand;
        $application = $this->applicationWithConfig(['mysql' => $connection]);
        $application->expects('make')->with(DatabaseCliManager::class)->returns(new DatabaseCliManager);
        $command->setHypervel($application->instance());

        $input = $this->inputFor($command, $options);
        $output = new BufferedOutput;
        $style = new OutputStyle($input, $output);
        $command->setInput($input);
        $command->setOutput($style);
        (new ReflectionProperty($command, 'components'))->setValue($command, new Factory($style));

        $this->assertSame(DbCommand::FAILURE, $command->handle());
        $this->assertStringContainsString('Database connection [mysql] requires a host.', $output->fetch());
    }

    /**
     * Provide connections whose selected configuration has no host to connect to.
     */
    public static function connectionsWithoutAnEndpoint(): array
    {
        return [
            'missing mysql host' => [['driver' => 'mysql', 'database' => 'app'], []],
            'empty base hosts' => [['driver' => 'mysql', 'host' => []], []],
            'empty role hosts' => [['driver' => 'mysql', 'write' => [], 'read' => ['host' => []]], ['--read' => true]],
            'empty inherited hosts' => [['driver' => 'mysql', 'write' => [], 'host' => [], 'read' => ['username' => 'reader']], ['--read' => true]],
            'blank postgres host' => [['driver' => 'pgsql', 'host' => '', 'database' => 'app'], []],
            'blank alternate host' => [['driver' => 'mariadb', 'host' => ['primary', ''], 'database' => 'app'], []],
            'empty postgres host list' => [['driver' => 'pgsql', 'host' => [], 'database' => 'app'], []],
            'empty postgres read host list' => [['driver' => 'pgsql', 'database' => 'app', 'write' => [], 'read' => ['host' => []]], ['--read' => true]],
        ];
    }

    /**
     * Resolve a connection through the command's normal configuration path.
     */
    private function getConnection(array $connections, array $input = []): array
    {
        $command = new DbCommand;
        $command->setHypervel($this->applicationWithConfig($connections)->instance());
        $command->setInput($this->inputFor($command, $input));

        return $command->getConnection(new DatabaseCliManager);
    }

    /**
     * Create an application with the supplied connection configuration.
     */
    private function applicationWithConfig(array $connections): DoubleInterface
    {
        $application = Double::for(Application::class, override: true)->strict();
        $application->allows('make')->with('db.factory')->returns(new ConnectionFactory(new Container));
        $application->expects('make')
            ->with('config')
            ->returns(new Repository([
                'database' => [
                    'default' => 'mysql',
                    'connections' => $connections,
                ],
            ]));

        return $application;
    }

    /**
     * Bind input to the database command's definition.
     */
    private function inputFor(DbCommand $command, array $input): InputInterface
    {
        $arrayInput = new ArrayInput($input);
        $arrayInput->bind($command->getDefinition());

        return $arrayInput;
    }

    /**
     * Build a MySQL connection configuration.
     */
    private function mysqlConfig(array $overrides = []): array
    {
        return array_merge([
            'driver' => 'mysql',
            'host' => 'write-host',
            'port' => 3306,
            'database' => 'app',
            'username' => 'root',
            'password' => '',
            'read' => [
                'host' => 'read-host',
            ],
            'write' => [
                'host' => 'write-host',
            ],
        ], $overrides);
    }
}
