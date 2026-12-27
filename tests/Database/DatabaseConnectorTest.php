<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Connectors\Connector;
use Hypervel\Database\Connectors\MariaDbConnector;
use Hypervel\Database\Connectors\MySqlConnector;
use Hypervel\Database\Connectors\PostgresConnector;
use Hypervel\Database\Connectors\SQLiteConnector;
use Hypervel\Database\SQLiteDatabaseDoesNotExistException;
use Hypervel\Foundation\Application;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDO;
use Pdo\Mysql;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Process\Process;
use Throwable;

use function basename;
use function bin2hex;
use function defined;
use function dirname;
use function extension_loaded;
use function json_decode;
use function random_bytes;
use function str_replace;
use function sys_get_temp_dir;

class DatabaseConnectorTest extends TestCase
{
    use VerifiesDoubles;

    public function testOptionResolution(): void
    {
        $connector = new Connector;
        $connector->setDefaultOptions([0 => 'foo', 1 => 'bar']);
        $this->assertEquals([0 => 'baz', 1 => 'bar', 2 => 'boom'], $connector->getOptions(['options' => [0 => 'baz', 2 => 'boom']]));
    }

    #[TestWith([PDO::ERRMODE_WARNING])]
    #[TestWith([PDO::ERRMODE_SILENT])]
    public function testConnectionsRejectNonExceptionErrorModes(int $mode): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Database connection [options] must use PDO::ERRMODE_EXCEPTION.');

        (new SQLiteConnector)->connect([
            'database' => ':memory:',
            'options' => [PDO::ATTR_ERRMODE => $mode],
        ]);
    }

    #[RequiresPhpExtension('pdo_mysql')]
    #[DataProvider('mySqlConnectProvider')]
    public function testMySqlConnectCallsCreateConnectionWithProperArguments(string $dsn, array $config): void
    {
        $connector = $this->getMockBuilder(MySqlConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo();
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $connection->expects('exec')->with('use `bar`;')->returns(0);
        $connection->expects('exec')->with("SET NAMES 'utf8' COLLATE 'utf8_unicode_ci', SESSION sql_mode='';")->returns(0);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public static function mySqlConnectProvider()
    {
        return [
            ['mysql:host=foo;dbname=bar;charset=utf8', ['host' => 'foo', 'database' => 'bar', 'collation' => 'utf8_unicode_ci', 'charset' => 'utf8', 'modes' => []]],
            ['mysql:host=foo;port=111;dbname=bar;charset=utf8', ['host' => 'foo', 'database' => 'bar', 'port' => 111, 'collation' => 'utf8_unicode_ci', 'charset' => 'utf8', 'modes' => []]],
            ['mysql:unix_socket=baz;dbname=bar;charset=utf8', ['host' => 'foo', 'database' => 'bar', 'port' => 111, 'unix_socket' => 'baz', 'collation' => 'utf8_unicode_ci', 'charset' => 'utf8', 'modes' => []]],
        ];
    }

    #[RequiresPhpExtension('pdo_mysql')]
    public function testMySqlDsnOmitsTheCharsetWhenNoneIsConfigured(): void
    {
        $connector = $this->getMockBuilder(MySqlConnector::class)->onlyMethods(['createConnection'])->getMock();
        $connection = $this->versionedPdo();
        $config = ['host' => 'foo', 'database' => 'bar', 'use_db_after_connecting' => false, 'modes' => []];
        $connector->expects($this->once())->method('createConnection')->with('mysql:host=foo;dbname=bar', $config)->willReturn($connection);
        $connection->expects('exec')->with("SET SESSION sql_mode='';")->returns(0);

        $this->assertSame($connection, $connector->connect($config));
    }

    public function testTheEmulatePreparesSettingAppliesUnlessThePdoOptionIsExplicit(): void
    {
        $connector = new Connector;

        $this->assertFalse($connector->getOptions([])[PDO::ATTR_EMULATE_PREPARES]);
        $this->assertTrue($connector->getOptions(['emulate_prepares' => true])[PDO::ATTR_EMULATE_PREPARES]);
        $this->assertFalse($connector->getOptions([
            'emulate_prepares' => true,
            'options' => [PDO::ATTR_EMULATE_PREPARES => false],
        ])[PDO::ATTR_EMULATE_PREPARES]);
        $this->assertTrue($connector->getOptions([
            'emulate_prepares' => false,
            'options' => [PDO::ATTR_EMULATE_PREPARES => true],
        ])[PDO::ATTR_EMULATE_PREPARES]);

        $connector->setDefaultOptions([PDO::ATTR_EMULATE_PREPARES => true]);

        $this->assertTrue($connector->getOptions([])[PDO::ATTR_EMULATE_PREPARES]);
        $this->assertFalse($connector->getOptions(['emulate_prepares' => false])[PDO::ATTR_EMULATE_PREPARES]);
    }

    public function testPostgresDoesNotEmulatePreparesByDefault(): void
    {
        $connector = new PostgresConnector;

        $this->assertFalse($connector->getOptions([])[PDO::ATTR_EMULATE_PREPARES]);
        $this->assertTrue($connector->getOptions(['emulate_prepares' => true])[PDO::ATTR_EMULATE_PREPARES]);
    }

    #[RequiresPhpExtension('pdo_mysql')]
    public function testMySqlAndMariaDbEmulatePreparesAndRejectMultipleStatementsByDefault(): void
    {
        foreach ([new MySqlConnector, new MariaDbConnector] as $connector) {
            $this->assertTrue($connector->getOptions([])[PDO::ATTR_EMULATE_PREPARES]);
            $this->assertFalse($connector->getOptions([])[Mysql::ATTR_MULTI_STATEMENTS]);
            $this->assertTrue($connector->getOptions([
                'options' => [Mysql::ATTR_MULTI_STATEMENTS => true],
            ])[Mysql::ATTR_MULTI_STATEMENTS]);
        }
    }

    public function testPostgresConnectTimeoutUsesCeilingUnlessThePdoOptionIsExplicit(): void
    {
        $this->assertConnectTimeoutUsesCeilingUnlessThePdoOptionIsExplicit(new PostgresConnector);
    }

    #[RequiresPhpExtension('pdo_mysql')]
    public function testMySqlAndMariaDbConnectTimeoutsUseCeilingUnlessThePdoOptionIsExplicit(): void
    {
        $this->assertConnectTimeoutUsesCeilingUnlessThePdoOptionIsExplicit(new MySqlConnector);
        $this->assertConnectTimeoutUsesCeilingUnlessThePdoOptionIsExplicit(new MariaDbConnector);
    }

    /**
     * Assert that a connector rounds the connect timeout up and yields to an explicit PDO timeout.
     */
    protected function assertConnectTimeoutUsesCeilingUnlessThePdoOptionIsExplicit(Connector $connector): void
    {
        $this->assertSame(2, $connector->getOptions([
            'connect_timeout' => 1.25,
        ])[PDO::ATTR_TIMEOUT]);

        $this->assertSame(7, $connector->getOptions([
            'connect_timeout' => 1.25,
            'options' => [PDO::ATTR_TIMEOUT => 7],
        ])[PDO::ATTR_TIMEOUT]);
    }

    #[TestWith(['pgsql'])]
    #[TestWith(['mysql'])]
    public function testConnectionCancellationEscapesWithoutRetrying(string $driver): void
    {
        $result = $this->runUnresponsiveConnection($driver, 'cancel', true);

        $this->assertSame(CanceledException::class, $result['exception']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testPostgresConnectionTimeoutStopsAnUnresponsiveHandshake(bool $hooked): void
    {
        $result = $this->runUnresponsiveConnection('pgsql', 'timeout', $hooked);

        $this->assertSame(PDOException::class, $result['exception']);
        // Swoole's hooked connect reports libpq's partial message, without the native "timeout expired".
        $this->assertStringStartsWith('SQLSTATE[08006]', $result['message']);
        $this->assertGreaterThanOrEqual(0.8, $result['elapsed']);
        $this->assertLessThan(4.0, $result['elapsed']);
    }

    /**
     * Exercise native connection setup in a process with a hard deadline.
     *
     * @return array{exception: ?class-string<Throwable>, message: ?string, elapsed: float}
     */
    protected function runUnresponsiveConnection(string $driver, string $operation, bool $hooked): array
    {
        if ($driver === 'pgsql') {
            if (! defined('SWOOLE_HOOK_PDO_PGSQL')) {
                $this->markTestSkipped('Swoole PostgreSQL support is required.');
            }
        } elseif (! extension_loaded('pdo_' . $driver)) {
            $this->markTestSkipped('The PDO ' . $driver . ' extension is required.');
        }

        $process = new Process([
            PHP_BINARY,
            __DIR__ . '/Fixtures/ConnectToUnresponsiveServer.php',
            dirname(__DIR__, 2) . '/vendor/autoload.php',
            $driver,
            $operation,
            $hooked ? 'yes' : 'no',
        ]);
        $process->setTimeout(5.0);
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    #[RequiresPhpExtension('pdo_mysql')]
    public function testMySqlEscapesBackticksInTheSelectedDatabaseName(): void
    {
        $config = ['host' => 'foo', 'database' => 'app`tenant', 'modes' => []];
        $connector = $this->getMockBuilder(MySqlConnector::class)->onlyMethods(['createConnection'])->getMock();
        $connection = $this->versionedPdo();
        $connector->expects($this->once())->method('createConnection')->willReturn($connection);
        $connection->expects('exec')->with('use `app``tenant`;')->returns(0);
        $connection->expects('exec')->with("SET SESSION sql_mode='';")->returns(0);

        $this->assertSame($connection, $connector->connect($config));
    }

    #[RequiresPhpExtension('pdo_mysql')]
    public function testMySqlConnectCallsCreateConnectionWithIsolationLevel(): void
    {
        $dsn = 'mysql:host=foo;dbname=bar;charset=utf8';
        $config = ['host' => 'foo', 'database' => 'bar', 'collation' => 'utf8_unicode_ci', 'charset' => 'utf8', 'isolation_level' => 'REPEATABLE READ', 'modes' => []];

        $connector = $this->getMockBuilder(MySqlConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo();
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $connection->expects('exec')->with('use `bar`;')->returns(0);
        $connection->expects('exec')->with('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ;')->returns(0);
        $connection->expects('exec')->with("SET NAMES 'utf8' COLLATE 'utf8_unicode_ci', SESSION sql_mode='';")->returns(0);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    #[RequiresPhpExtension('pdo_mysql')]
    public function testMySqlLockTimeoutIsCombinedWithConnectionSettings(): void
    {
        $config = [
            'host' => 'foo',
            'database' => 'bar',
            'charset' => 'utf8',
            'lock_timeout' => 2,
            'strict' => false,
        ];

        $connector = $this->getMockBuilder(MySqlConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo();
        $connector->expects($this->once())->method('getOptions')->with($this->equalTo($config))->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->willReturn($connection);
        $connection->expects('exec')->with('use `bar`;')->returns(0);
        $connection->expects('exec')->with("SET NAMES 'utf8', SESSION innodb_lock_wait_timeout=2, SESSION lock_wait_timeout=2, SESSION sql_mode='NO_ENGINE_SUBSTITUTION';")->returns(0);

        $this->assertSame($connection, $connector->connect($config));
    }

    #[RequiresPhpExtension('pdo_mysql')]
    public function testMySqlRejectsInvalidLockTimeout(): void
    {
        $config = ['host' => 'foo', 'database' => '', 'lock_timeout' => 0];
        $connector = $this->getMockBuilder(MySqlConnector::class)->onlyMethods(['createConnection'])->getMock();
        $connector->expects($this->never())->method('createConnection');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Database connection [lock_timeout] must be a positive integer.');

        $connector->connect($config);
    }

    #[RequiresPhpExtension('pdo_mysql')]
    #[TestWith([MySqlConnector::class, '11.8.2-MariaDB', 'mariadb'])]
    #[TestWith([MariaDbConnector::class, '8.4.0', 'mysql'])]
    public function testDriverMustMatchTheServerGreeting(string $connectorClass, string $server, string $driver): void
    {
        $connector = $this->getMockBuilder($connectorClass)->onlyMethods(['createConnection'])->getMock();
        $connector->expects($this->once())->method('createConnection')->willReturn($this->versionedPdo($server));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("does not match the server greeting [{$driver}]. Check the driver or configure the proxy");

        $connector->connect(['host' => 'localhost', 'database' => 'app', 'strict' => true]);
    }

    #[RequiresPhpExtension('pdo_mysql')]
    #[TestWith([MySqlConnector::class, '8.0.34-PlanetScale', '8.4'])]
    #[TestWith([MariaDbConnector::class, '11.8.1-MariaDB', '11.8.2'])]
    public function testRejectsUnsupportedMySqlFamilyVersions(string $connectorClass, string $server, string $minimum): void
    {
        $this->assertRejectsUnsupportedVersion($connectorClass, $server, $minimum);
    }

    #[TestWith([PostgresConnector::class, '16.8 (Debian)', '17'])]
    #[TestWith([SQLiteConnector::class, '3.40.0', '3.40.1'])]
    public function testRejectsUnsupportedPostgresAndSqliteVersions(string $connectorClass, string $server, string $minimum): void
    {
        $this->assertRejectsUnsupportedVersion($connectorClass, $server, $minimum);
    }

    private function assertRejectsUnsupportedVersion(string $connectorClass, string $server, string $minimum): void
    {
        $connector = $this->getMockBuilder($connectorClass)->onlyMethods(['createConnection'])->getMock();
        $connector->expects($this->once())->method('createConnection')->willReturn($this->versionedPdo($server));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("requires version {$minimum} or later. PDO reported [");

        $connector->connect(['host' => 'localhost', 'database' => ':memory:', 'strict' => true]);
    }

    public function testCannotOverrideTheReportedVersion(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Remove [version]');

        (new SQLiteConnector)->connect(['database' => ':memory:', 'version' => '3.48']);
    }

    #[RequiresPhpExtension('pdo_mysql')]
    public function testMySqlAndMariaDbRequireAnExplicitSqlModeConfiguration(): void
    {
        foreach ([MySqlConnector::class => 'MySQL', MariaDbConnector::class => 'MariaDB'] as $connectorClass => $driver) {
            $connector = $this->getMockBuilder($connectorClass)->onlyMethods(['createConnection'])->getMock();
            $connector->expects($this->once())->method('createConnection')->willReturn($this->versionedPdo($driver === 'MariaDB' ? '11.8.2-MariaDB' : '8.4.0-Vitess'));

            try {
                $connector->connect(['host' => 'localhost', 'database' => '']);
                $this->fail('Expected missing SQL mode configuration to be rejected.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame("{$driver} connections must configure [strict] or [modes] so SQL literals can be escaped correctly.", $exception->getMessage());
            }
        }
    }

    private function versionedPdo(string $version = '8.4.0'): PDO&DoubleInterface
    {
        $connection = Double::for(PDO::class)->strict();
        $connection->expects('getAttribute')->with(PDO::ATTR_SERVER_VERSION)->returns($version);

        return $connection;
    }

    public function testPostgresConnectCallsCreateConnectionWithProperArguments(): void
    {
        $dsn = 'pgsql:host=foo;dbname=\'bar\';port=111;client_encoding=\'utf8\'';
        $config = ['host' => 'foo', 'database' => 'bar', 'port' => 111, 'charset' => 'utf8'];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testPostgresLockTimeoutIsBakedIntoDsn(): void
    {
        $dsn = "pgsql:host=foo;dbname='bar';options='-c lock_timeout=2s'";
        $config = ['host' => 'foo', 'database' => 'bar', 'lock_timeout' => 2];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($this->equalTo($config))->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($this->equalTo($dsn), $this->equalTo($config), $this->equalTo(['options']))->willReturn($connection);

        $this->assertSame($connection, $connector->connect($config));
    }

    public function testPostgresRejectsInvalidLockTimeout(): void
    {
        $config = ['host' => 'foo', 'database' => 'bar', 'lock_timeout' => '2'];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection'])->getMock();
        $connector->expects($this->never())->method('createConnection');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Database connection [lock_timeout] must be a positive integer.');

        $connector->connect($config);
    }

    /**
     * @param string $expectedSearchPath Quoted search path (output of quoteSearchPath)
     */
    #[DataProvider('provideSearchPaths')]
    public function testPostgresSearchPathIsSet(array|string $searchPath, string $expectedSearchPath): void
    {
        $config = ['host' => 'foo', 'database' => 'bar', 'search_path' => $searchPath, 'charset' => 'utf8'];
        // libpq first unquotes the connection value; the server then splits
        // the options arguments, requiring a second escaping layer for spaces.
        $escaped = str_replace(' ', '\\\ ', $expectedSearchPath);
        $dsn = "pgsql:host=foo;dbname='bar';client_encoding='utf8';options='-c search_path={$escaped}'";

        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    /**
     * Provide search paths and their quoted identifiers.
     */
    public static function provideSearchPaths(): array
    {
        return [
            'all-lowercase' => [
                'public',
                '"public"',
            ],
            'case-sensitive' => [
                'Public',
                '"Public"',
            ],
            'special characters' => [
                '¡foo_bar-Baz!.Áüõß',
                '"¡foo_bar-Baz!.Áüõß"',
            ],
            'single-quoted' => [
                "'public'",
                '"public"',
            ],
            'double-quoted' => [
                '"public"',
                '"public"',
            ],
            'variable' => [
                '$user',
                '"$user"',
            ],
            'delimit space' => [
                'public user',
                '"public", "user"',
            ],
            'delimit newline' => [
                "public\nuser\r\n\ttest",
                '"public", "user", "test"',
            ],
            'delimit comma' => [
                'public,user',
                '"public", "user"',
            ],
            'delimit comma and space' => [
                'public, user',
                '"public", "user"',
            ],
            'single-quoted many' => [
                "'public', 'user'",
                '"public", "user"',
            ],
            'double-quoted many' => [
                '"public", "user"',
                '"public", "user"',
            ],
            'quoted space is unsupported in string' => [
                '"public user"',
                '"public", "user"',
            ],
            'array' => [
                ['public', 'user'],
                '"public", "user"',
            ],
            'array with variable' => [
                ['public', '$user'],
                '"public", "$user"',
            ],
            'array with embedded quote' => [
                ['team"reports'],
                '"team""reports"',
            ],
            'array with delimiter characters' => [
                ['public', '"user"', "'test'", 'spaced schema'],
                '"public", "user", "test", "spaced schema"',
            ],
        ];
    }

    public function testPostgresSearchPathFallbackToConfigKeySchema(): void
    {
        $config = ['host' => 'foo', 'database' => 'bar', 'schema' => ['public', '"user"'], 'charset' => 'utf8'];
        $dsn = 'pgsql:host=foo;dbname=\'bar\';client_encoding=\'utf8\';options=\'-c search_path="public",\\\ "user"\'';

        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testPostgresApplicationNameIsSet(): void
    {
        $dsn = 'pgsql:host=foo;dbname=\'bar\';client_encoding=\'utf8\';application_name=\'Hypervel App\'';
        $config = ['host' => 'foo', 'database' => 'bar', 'charset' => 'utf8', 'application_name' => 'Hypervel App'];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testPostgresKeepaliveOptionsAreSet(): void
    {
        $dsn = 'pgsql:host=foo;dbname=\'bar\';port=111;keepalives=1;keepalives_idle=600;keepalives_interval=30;keepalives_count=5';
        $config = ['host' => 'foo', 'database' => 'bar', 'port' => 111, 'keepalives' => 1, 'keepalives_idle' => 600, 'keepalives_interval' => 30, 'keepalives_count' => 5];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testPostgresKeepaliveOptionsAreOmittedWhenNotConfigured(): void
    {
        $dsn = 'pgsql:host=foo;dbname=\'bar\';port=111;keepalives_idle=600';
        $config = ['host' => 'foo', 'database' => 'bar', 'port' => 111, 'keepalives_idle' => 600];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testPostgresServerOptionsAreSet(): void
    {
        $dsn = 'pgsql:host=foo;dbname=\'bar\';port=111;options=\'-c statement_timeout=5s -c search_path=public\'';
        $config = ['host' => 'foo', 'database' => 'bar', 'port' => 111, 'server_options' => ['statement_timeout' => '5s', 'search_path' => 'public']];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testPostgresServerOptionsAreOmittedWhenNotConfigured(): void
    {
        $dsn = 'pgsql:host=foo;dbname=\'bar\';port=111';
        $config = ['host' => 'foo', 'database' => 'bar', 'port' => 111, 'server_options' => []];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testPostgresServerOptionValuesAreEscaped(): void
    {
        $dsn = 'pgsql:host=foo;dbname=\'bar\';port=111;options=\'-c application_name=my\\\ app -c custom.tag=o\\\'clock\'';
        $config = ['host' => 'foo', 'database' => 'bar', 'port' => 111, 'server_options' => ['application_name' => 'my app', 'custom.tag' => "o'clock"]];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testPostgresConnectionValuesAreQuoted(): void
    {
        $config = [
            'database' => "team's\\database",
            'application_name' => "team's\\app",
            'charset' => 'utf8',
            'sslcert' => '/tmp/client cert.pem',
            'sslkey' => '/tmp/client key.pem',
            'sslrootcert' => '/tmp/root ca.pem',
        ];
        $dsn = <<<'DSN'
            pgsql:dbname='team\'s\\database';client_encoding='utf8';application_name='team\'s\\app';sslcert='/tmp/client cert.pem';sslkey='/tmp/client key.pem';sslrootcert='/tmp/root ca.pem'
            DSN;
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection'])->getMock();
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, $connector->getOptions($config))->willReturn($connection);

        $this->assertSame($connection, $connector->connect($config));
    }

    public function testPostgresApplicationUseAlternativeDatabaseName(): void
    {
        $dsn = 'pgsql:dbname=\'baz\'';
        $config = ['database' => 'bar', 'connect_via_database' => 'baz'];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testPostgresApplicationUseAlternativeDatabaseNameAndPort(): void
    {
        $dsn = 'pgsql:dbname=\'baz\';port=2345';
        $config = ['database' => 'bar', 'connect_via_database' => 'baz', 'port' => 5432, 'connect_via_port' => 2345];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testPostgresConnectorReadsIsolationLevelFromConfig(): void
    {
        $dsn = 'pgsql:host=foo;dbname=\'bar\';port=111;options=\'-c default_transaction_isolation=SERIALIZABLE\'';
        $config = ['host' => 'foo', 'database' => 'bar', 'port' => 111, 'isolation_level' => 'SERIALIZABLE'];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testPostgresIsolationLevelWithSpaceIsBackslashEscaped(): void
    {
        $dsn = 'pgsql:host=foo;dbname=\'bar\';options=\'-c default_transaction_isolation=read\\\ committed\'';
        $config = ['host' => 'foo', 'database' => 'bar', 'isolation_level' => 'read committed'];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($this->equalTo($config))->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($this->equalTo($dsn), $this->equalTo($config), $this->equalTo(['options']))->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testPostgresTimezoneIsBakedIntoDsn(): void
    {
        $dsn = 'pgsql:host=foo;dbname=\'bar\';options=\'-c TimeZone=UTC\'';
        $config = ['host' => 'foo', 'database' => 'bar', 'timezone' => 'UTC'];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($this->equalTo($config))->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($this->equalTo($dsn), $this->equalTo($config), $this->equalTo(['options']))->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testPostgresSynchronousCommitIsBakedIntoDsn(): void
    {
        $dsn = 'pgsql:host=foo;dbname=\'bar\';options=\'-c synchronous_commit=off\'';
        $config = ['host' => 'foo', 'database' => 'bar', 'synchronous_commit' => 'off'];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($this->equalTo($config))->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($this->equalTo($dsn), $this->equalTo($config), $this->equalTo(['options']))->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testPostgresCombinesMultipleStartupParamsInDsn(): void
    {
        $dsn = 'pgsql:host=foo;dbname=\'bar\';options=\'-c statement_timeout=5s -c TimeZone=Asia/Tokyo -c search_path="public" -c TimeZone=UTC -c default_transaction_isolation=SERIALIZABLE -c lock_timeout=2s -c synchronous_commit=on\'';
        $config = [
            'host' => 'foo',
            'server_options' => ['statement_timeout' => '5s', 'TimeZone' => 'Asia/Tokyo'],
            'database' => 'bar',
            'search_path' => 'public',
            'timezone' => 'UTC',
            'isolation_level' => 'SERIALIZABLE',
            'lock_timeout' => 2,
            'synchronous_commit' => 'on',
        ];
        $connector = $this->getMockBuilder(PostgresConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('17.0 (Debian)');
        $connector->expects($this->once())->method('getOptions')->with($this->equalTo($config))->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($this->equalTo($dsn), $this->equalTo($config), $this->equalTo(['options']))->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testSQLiteMemoryDatabasesMayBeConnectedTo(): void
    {
        $dsn = 'sqlite::memory:';
        $config = ['database' => ':memory:'];
        $connector = $this->getMockBuilder(SQLiteConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('3.40.1');
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testSQLiteRejectsLockTimeout(): void
    {
        $config = ['database' => ':memory:', 'lock_timeout' => 2];
        $connector = $this->getMockBuilder(SQLiteConnector::class)->onlyMethods(['createConnection'])->getMock();
        $connector->expects($this->never())->method('createConnection');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('SQLite connections use [busy_timeout] instead of [lock_timeout].');

        $connector->connect($config);
    }

    /**
     * Reject missing SQLite paths when no application root exists.
     */
    #[DataProvider('missingSQLitePathProvider')]
    public function testSQLiteRejectsMissingPathsWithoutAnApplicationRoot(bool $absolute): void
    {
        $database = 'missing-' . bin2hex(random_bytes(16)) . '.sqlite';

        if ($absolute) {
            $database = sys_get_temp_dir() . '/' . $database;
        }

        $process = new Process([
            PHP_BINARY,
            '-r',
            <<<'PHP'
                require $argv[1];

                $container = new \Hypervel\Container\Container;
                \Hypervel\Container\Container::setInstance($container);

                $connector = new class extends \Hypervel\Database\Connectors\SQLiteConnector {
                    public function createConnection(string $dsn, array $config, array $options): \PDO
                    {
                        throw new \LogicException('The missing path unexpectedly reached connection creation.');
                    }
                };

                try {
                    $connector->connect(['database' => $argv[2]]);
                    $exception = null;
                } catch (\Throwable $throwable) {
                    $exception = $throwable;
                }

                echo json_encode([
                    'base_path_defined' => defined('BASE_PATH'),
                    'application_bound' => $container->has(\Hypervel\Contracts\Foundation\Application::class),
                    'exception' => $exception === null ? null : $exception::class,
                    'path' => $exception instanceof \Hypervel\Database\SQLiteDatabaseDoesNotExistException
                        ? $exception->path
                        : null,
                ], JSON_THROW_ON_ERROR);
                PHP,
            dirname(__DIR__, 2) . '/vendor/autoload.php',
            $database,
        ]);
        $process->mustRun();

        $this->assertSame([
            'base_path_defined' => false,
            'application_bound' => false,
            'exception' => SQLiteDatabaseDoesNotExistException::class,
            'path' => $database,
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * Provide missing absolute and relative SQLite paths.
     */
    public static function missingSQLitePathProvider(): array
    {
        return [
            'absolute' => [true],
            'relative' => [false],
        ];
    }

    /**
     * Resolve relative SQLite paths against the application root.
     */
    public function testSQLiteRelativePathResolvesAgainstApplicationRoot(): void
    {
        new Application(__DIR__);

        $config = ['database' => basename(__FILE__)];
        $dsn = 'sqlite:' . __FILE__;
        $connector = $this->getMockBuilder(SQLiteConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('3.40.1');
        $connector->expects($this->once())->method('getOptions')->with($this->equalTo($config))->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($this->equalTo($dsn), $this->equalTo($config), $this->equalTo(['options']))->willReturn($connection);

        $this->assertTrue(Application::getInstance()->has(ApplicationContract::class));
        $this->assertSame($connection, $connector->connect($config));
    }

    public function testSQLiteNamedMemoryDatabasesMayBeConnectedTo(): void
    {
        $dsn = 'sqlite:file:mydb?mode=memory&cache=shared';
        $config = ['database' => 'file:mydb?mode=memory&cache=shared'];
        $connector = $this->getMockBuilder(SQLiteConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('3.40.1');
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testSQLiteFileUriDatabasesMayBeConnectedTo(): void
    {
        $dsn = 'sqlite:file:/tmp/database.sqlite?mode=rw';
        $config = ['database' => 'file:/tmp/database.sqlite?mode=rw'];
        $connector = $this->getMockBuilder(SQLiteConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('3.40.1');
        $connector->expects($this->once())->method('getOptions')->with($this->equalTo($config))->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($this->equalTo($dsn), $this->equalTo($config), $this->equalTo(['options']))->willReturn($connection);

        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }

    public function testSQLiteFileDatabasesMayBeConnectedTo(): void
    {
        $dsn = 'sqlite:' . __DIR__;
        $config = ['database' => __DIR__];
        $connector = $this->getMockBuilder(SQLiteConnector::class)->onlyMethods(['createConnection', 'getOptions'])->getMock();
        $connection = $this->versionedPdo('3.40.1');
        $connector->expects($this->once())->method('getOptions')->with($config)->willReturn(['options']);
        $connector->expects($this->once())->method('createConnection')->with($dsn, $config, ['options'])->willReturn($connection);
        $result = $connector->connect($config);

        $this->assertSame($result, $connection);
    }
}
