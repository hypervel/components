<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Generator;
use Hypervel\Database\MySqlConnection;
use Hypervel\Database\Schema\MySqlBuilder;
use Hypervel\Database\Schema\MySqlSchemaState;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Tests\TestCase;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Throwable;

use function count;
use function dirname;
use function json_decode;
use function openssl_get_cert_locations;
use function str_contains;
use function str_replace;

class DatabaseMySqlSchemaStateTest extends TestCase
{
    #[TestWith([''])]
    #[TestWith(['MYSQL40,'])]
    public function testCounterCleanupPreservesLiteralsAndAuthoredStatements(string $modePrefix): void
    {
        // Adapted native output: keep the unwrapped NBE assignment when regenerating (MariaDB MDEV-30295).
        // The prefix checks mode names with digits, such as MariaDB's MYSQL40, both outside and inside a DELIMITER section.
        $sql = str_replace(
            "= 'NO_BACKSLASH_ESCAPES'",
            "= '{$modePrefix}NO_BACKSLASH_ESCAPES'",
            file_get_contents(__DIR__ . '/Fixtures/mysql-schema-counters.sql'),
        );
        $expected = str_replace([
            ') ENGINE=InnoDB AUTO_INCREMENT=20',
            ') /*!50100 TABLESPACE `example` */ ENGINE=InnoDB AUTO_INCREMENT=60',
        ], [
            ') ENGINE=InnoDB',
            ') /*!50100 TABLESPACE `example` */ ENGINE=InnoDB',
        ], $sql);
        $files = $this->createMock(Filesystem::class);
        $files->expects($this->once())->method('get')->with('/schema.sql')->willReturn($sql);
        $files->expects($this->once())->method('put')->with('/schema.sql', $expected);
        $state = new MySqlSchemaState($this->createStub(MySqlConnection::class), $files);

        (new ReflectionMethod($state, 'removeAutoIncrementingState'))->invoke($state, '/schema.sql');
    }

    public function testCounterCleanupRejectsAnUnterminatedAuthoredSection(): void
    {
        $files = $this->createMock(Filesystem::class);
        $files->method('get')->willReturn("DELIMITER ;;\nCREATE PROCEDURE example() SELECT 'unfinished");
        $files->expects($this->never())->method('put');
        $state = new MySqlSchemaState($this->createStub(MySqlConnection::class), $files);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The schema dump has an unterminated DELIMITER section.');

        (new ReflectionMethod($state, 'removeAutoIncrementingState'))->invoke($state, '/schema.sql');
    }

    public function testDumpOutputFailureStopsTheProcess(): void
    {
        $process = new Process([PHP_BINARY, '-r', 'echo "progress"; usleep(5000000);']);
        $state = new MySqlSchemaState($this->createStub(MySqlConnection::class));
        $failure = new RuntimeException('Unable to write dump output.');
        $caught = null;

        try {
            try {
                (new ReflectionMethod($state, 'executeDumpProcess'))->invoke(
                    $state,
                    $process,
                    static fn () => throw $failure,
                    [],
                );
            } catch (Throwable $exception) {
                $caught = $exception;
            }

            $this->assertSame($failure, $caught);
            $this->assertFalse($process->isRunning());
        } finally {
            $process->stop(0);
        }
    }

    #[DataProvider('provider')]
    public function testConnectionString(string $expectedConnectionString, array $expectedVariables, array $dbConfig): void
    {
        $expectedVariables += ['HYPERVEL_LOAD_SSL_CAPATH' => '', 'HYPERVEL_LOAD_SSL_CIPHER' => ''];
        $connection = $this->createStub(MySqlConnection::class);
        $connection->method('getConfig')->willReturn($dbConfig);

        $schemaState = new MySqlSchemaState($connection);

        // test connectionString
        $method = new ReflectionMethod($schemaState::class, 'connectionString');
        $connString = $method->invoke($schemaState, false);

        $this->assertEquals($expectedConnectionString, $connString);

        // test baseVariables
        $method = new ReflectionMethod($schemaState::class, 'baseVariables');
        $variables = $method->invoke($schemaState, $dbConfig);

        $this->assertSame($expectedVariables, $variables);
    }

    public static function provider(): Generator
    {
        yield 'default' => [
            ' --user="${:HYPERVEL_LOAD_USER}" --host="${:HYPERVEL_LOAD_HOST}"', [
                'HYPERVEL_LOAD_SOCKET' => '',
                'HYPERVEL_LOAD_HOST' => '127.0.0.1',
                'HYPERVEL_LOAD_PORT' => '',
                'HYPERVEL_LOAD_USER' => 'root',
                'MYSQL_PWD' => '',
                'HYPERVEL_LOAD_DATABASE' => 'forge',
                'HYPERVEL_LOAD_SSL_CA' => '',
                'HYPERVEL_LOAD_SSL_CERT' => '',
                'HYPERVEL_LOAD_SSL_KEY' => '',
            ], [
                'username' => 'root',
                'host' => '127.0.0.1',
                'database' => 'forge',
            ],
        ];

        yield 'integer port' => [
            ' --user="${:HYPERVEL_LOAD_USER}" --host="${:HYPERVEL_LOAD_HOST}" --port="${:HYPERVEL_LOAD_PORT}"', [
                'HYPERVEL_LOAD_SOCKET' => '',
                'HYPERVEL_LOAD_HOST' => '127.0.0.1',
                'HYPERVEL_LOAD_PORT' => '3306',
                'HYPERVEL_LOAD_USER' => 'root',
                'MYSQL_PWD' => 'secret',
                'HYPERVEL_LOAD_DATABASE' => 'forge',
                'HYPERVEL_LOAD_SSL_CA' => '',
                'HYPERVEL_LOAD_SSL_CERT' => '',
                'HYPERVEL_LOAD_SSL_KEY' => '',
            ], [
                'username' => 'root',
                'password' => 'secret',
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => 'forge',
            ],
        ];

        yield 'ssl_ca' => [
            ' --user="${:HYPERVEL_LOAD_USER}" --host="${:HYPERVEL_LOAD_HOST}" --ssl-ca="${:HYPERVEL_LOAD_SSL_CA}" --ssl-mode=VERIFY_IDENTITY', [
                'HYPERVEL_LOAD_SOCKET' => '',
                'HYPERVEL_LOAD_HOST' => '',
                'HYPERVEL_LOAD_PORT' => '',
                'HYPERVEL_LOAD_USER' => 'root',
                'MYSQL_PWD' => '',
                'HYPERVEL_LOAD_DATABASE' => 'forge',
                'HYPERVEL_LOAD_SSL_CA' => 'ssl.ca',
                'HYPERVEL_LOAD_SSL_CERT' => '',
                'HYPERVEL_LOAD_SSL_KEY' => '',
            ], [
                'username' => 'root',
                'database' => 'forge',
                'options' => [
                    Mysql::ATTR_SSL_CA => 'ssl.ca',
                ],
            ],
        ];

        yield 'ssl_cert_and_key' => [
            ' --user="${:HYPERVEL_LOAD_USER}" --host="${:HYPERVEL_LOAD_HOST}" --ssl-ca="${:HYPERVEL_LOAD_SSL_CA}" --ssl-cert="${:HYPERVEL_LOAD_SSL_CERT}" --ssl-key="${:HYPERVEL_LOAD_SSL_KEY}" --ssl-mode=VERIFY_IDENTITY', [
                'HYPERVEL_LOAD_SOCKET' => '',
                'HYPERVEL_LOAD_HOST' => '',
                'HYPERVEL_LOAD_PORT' => '',
                'HYPERVEL_LOAD_USER' => 'root',
                'MYSQL_PWD' => '',
                'HYPERVEL_LOAD_DATABASE' => 'forge',
                'HYPERVEL_LOAD_SSL_CA' => 'ssl.ca',
                'HYPERVEL_LOAD_SSL_CERT' => '/path/to/client-cert.pem',
                'HYPERVEL_LOAD_SSL_KEY' => '/path/to/client-key.pem',
            ], [
                'username' => 'root',
                'database' => 'forge',
                'options' => [
                    Mysql::ATTR_SSL_CA => 'ssl.ca',
                    Mysql::ATTR_SSL_CERT => '/path/to/client-cert.pem',
                    Mysql::ATTR_SSL_KEY => '/path/to/client-key.pem',
                ],
            ],
        ];

        yield 'no_ssl' => [
            ' --user="${:HYPERVEL_LOAD_USER}" --host="${:HYPERVEL_LOAD_HOST}" --ssl-mode=DISABLED', [
                'HYPERVEL_LOAD_SOCKET' => '',
                'HYPERVEL_LOAD_HOST' => '',
                'HYPERVEL_LOAD_PORT' => '',
                'HYPERVEL_LOAD_USER' => 'root',
                'MYSQL_PWD' => '',
                'HYPERVEL_LOAD_DATABASE' => 'forge',
                'HYPERVEL_LOAD_SSL_CA' => '',
                'HYPERVEL_LOAD_SSL_CERT' => '',
                'HYPERVEL_LOAD_SSL_KEY' => '',
            ], [
                'username' => 'root',
                'database' => 'forge',
                'options' => [
                    Mysql::ATTR_SSL_VERIFY_SERVER_CERT => false,
                ],
            ],
        ];

        yield 'unix socket' => [
            ' --user="${:HYPERVEL_LOAD_USER}" --host=localhost --protocol=SOCKET --socket="${:HYPERVEL_LOAD_SOCKET}"', [
                'HYPERVEL_LOAD_SOCKET' => '/tmp/mysql.sock',
                'HYPERVEL_LOAD_HOST' => '',
                'HYPERVEL_LOAD_PORT' => '',
                'HYPERVEL_LOAD_USER' => 'root',
                'MYSQL_PWD' => '',
                'HYPERVEL_LOAD_DATABASE' => 'forge',
                'HYPERVEL_LOAD_SSL_CA' => '',
                'HYPERVEL_LOAD_SSL_CERT' => '',
                'HYPERVEL_LOAD_SSL_KEY' => '',
            ], [
                'username' => 'root',
                'database' => 'forge',
                'unix_socket' => '/tmp/mysql.sock',
            ],
        ];
    }

    public function testBaseVariablesAcceptAnOmittedUsername(): void
    {
        $state = new MySqlSchemaState($this->createStub(MySqlConnection::class));

        $variables = (new ReflectionMethod($state, 'baseVariables'))->invoke($state, ['host' => '127.0.0.1', 'database' => 'forge']);

        $this->assertSame('', $variables['HYPERVEL_LOAD_USER']);
    }

    #[DataProvider('tlsOptions')]
    public function testTlsIntentAndAdditionalOptions(array $options, string $arguments, array $variables): void
    {
        $config = ['username' => 'root', 'database' => 'app', 'options' => $options];
        $connection = $this->createStub(MySqlConnection::class);
        $connection->method('getConfig')->willReturn($config);
        $state = new MySqlSchemaState($connection);

        $command = (new ReflectionMethod($state, 'connectionString'))->invoke($state, false);
        $actualVariables = (new ReflectionMethod($state, 'baseVariables'))->invoke($state, $config);

        $this->assertSame(' --user="${:HYPERVEL_LOAD_USER}" --host="${:HYPERVEL_LOAD_HOST}"' . $arguments, $command);
        foreach ($variables as $name => $value) {
            $this->assertSame($value, $actualVariables[$name]);
        }
    }

    /**
     * Provide encryption, verification and native-client compatibility boundaries.
     */
    public static function tlsOptions(): array
    {
        return [
            'encryption without verification' => [[
                Mysql::ATTR_SSL_CA => 'unused-ca.pem',
                Mysql::ATTR_SSL_CAPATH => 'unused-certs',
                Mysql::ATTR_SSL_CERT => 'client.pem',
                Mysql::ATTR_SSL_KEY => 'client.key',
                Mysql::ATTR_SSL_CIPHER => 'ECDHE-RSA-AES256-GCM-SHA384',
                Mysql::ATTR_SSL_VERIFY_SERVER_CERT => false,
            ],
                ' --ssl-cert="${:HYPERVEL_LOAD_SSL_CERT}" --ssl-key="${:HYPERVEL_LOAD_SSL_KEY}" --ssl-cipher="${:HYPERVEL_LOAD_SSL_CIPHER}" --ssl-mode=REQUIRED', [
                    'HYPERVEL_LOAD_SSL_CA' => '',
                    'HYPERVEL_LOAD_SSL_CAPATH' => '',
                    'HYPERVEL_LOAD_SSL_CERT' => 'client.pem',
                    'HYPERVEL_LOAD_SSL_KEY' => 'client.key',
                    'HYPERVEL_LOAD_SSL_CIPHER' => 'ECDHE-RSA-AES256-GCM-SHA384',
                ],
            ],
            'CA directory and cipher' => [[
                Mysql::ATTR_SSL_CA => 'ca.pem',
                Mysql::ATTR_SSL_CAPATH => 'certificates',
                Mysql::ATTR_SSL_CIPHER => 'ECDHE-RSA-AES256-GCM-SHA384',
            ],
                ' --ssl-ca="${:HYPERVEL_LOAD_SSL_CA}" --ssl-capath="${:HYPERVEL_LOAD_SSL_CAPATH}" --ssl-cipher="${:HYPERVEL_LOAD_SSL_CIPHER}" --ssl-mode=VERIFY_IDENTITY', [
                    'HYPERVEL_LOAD_SSL_CA' => 'ca.pem',
                    'HYPERVEL_LOAD_SSL_CAPATH' => 'certificates',
                    'HYPERVEL_LOAD_SSL_CIPHER' => 'ECDHE-RSA-AES256-GCM-SHA384',
                ],
            ],
            'disabled TLS' => [[Mysql::ATTR_SSL_VERIFY_SERVER_CERT => 0], ' --ssl-mode=DISABLED', []],
        ];
    }

    public function testLoadRejectsUnverifiedTlsWithMariaDbClient(): void
    {
        $connection = $this->createStub(MySqlConnection::class);
        $connection->method('getConfig')->willReturn(['options' => [
            Mysql::ATTR_SSL_CA => 'ca.pem',
            Mysql::ATTR_SSL_VERIFY_SERVER_CERT => false,
        ]]);
        $version = $this->createMock(Process::class);
        $version->expects($this->once())->method('mustRun')->willReturnSelf();
        $version->method('getOutput')->willReturn('mysql from 11.8.3-MariaDB');
        $state = new MySqlSchemaState($connection, processFactory: function (string $command) use ($version): Process {
            $this->assertSame('mysql --version', $command);

            return $version;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The MariaDB command-line client cannot require TLS without certificate verification.');

        $state->load('/schema.sql');
    }

    #[DataProvider('trustSettings')]
    public function testTrustPathsRespectConnectionIniAndSystemPrecedence(string $iniFile, string $iniDirectory): void
    {
        $script = <<<'PHP'
            require $argv[1] . '/vendor/autoload.php';

            use Hypervel\Database\MySqlConnection;
            use Hypervel\Database\Schema\MySqlSchemaState;
            use Pdo\Mysql;

            $state = new MySqlSchemaState(new MySqlConnection(static fn () => throw new LogicException('No connection is needed.')));
            $method = new ReflectionMethod($state, 'sslOptions');
            $results = [];
            foreach ([
                'defaults' => [Mysql::ATTR_SSL_CERT => 'client.pem'],
                'connection file' => [Mysql::ATTR_SSL_CA => 'connection-ca.pem'],
                'connection directory' => [Mysql::ATTR_SSL_CAPATH => 'connection-certs'],
                'both explicit' => [Mysql::ATTR_SSL_CA => 'connection-ca.pem', Mysql::ATTR_SSL_CAPATH => 'connection-certs'],
                'plaintext' => [],
            ] as $name => $options) {
                $ssl = $method->invoke($state, ['options' => $options]);
                $results[$name] = [$ssl['requested'], $ssl['ca'], $ssl['capath']];
            }
            $locations = openssl_get_cert_locations();
            putenv($locations['default_cert_file_env'] . '=' . $argv[1] . '/missing-ca.pem');
            putenv($locations['default_cert_dir_env'] . '=' . $argv[1] . '/missing-certs');
            $ssl = $method->invoke($state, ['options' => [Mysql::ATTR_SSL_CERT => 'client.pem']]);
            $results['unavailable defaults'] = [$ssl['requested'], $ssl['ca'], $ssl['capath']];
            echo json_encode($results, JSON_THROW_ON_ERROR);
            PHP;
        $locations = openssl_get_cert_locations();
        $process = new Process([
            PHP_BINARY, '-d', 'openssl.cafile=' . $iniFile, '-d', 'openssl.capath=' . $iniDirectory,
            '-r', $script, dirname(__DIR__, 2),
        ], env: [
            $locations['default_cert_file_env'] => __FILE__,
            $locations['default_cert_dir_env'] => __DIR__,
        ], timeout: 10);
        $process->mustRun();

        $this->assertSame([
            'defaults' => [true, $iniFile ?: __FILE__, $iniDirectory ?: __DIR__],
            'connection file' => [true, 'connection-ca.pem', $iniDirectory ?: null],
            'connection directory' => [true, $iniFile ?: null, 'connection-certs'],
            'both explicit' => [true, 'connection-ca.pem', 'connection-certs'],
            'plaintext' => [false, null, null],
            'unavailable defaults' => [true, $iniFile ?: null, $iniDirectory ?: null],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * Provide isolated INI contexts for certificate-path resolution.
     */
    public static function trustSettings(): array
    {
        return [
            'system trust' => ['', ''],
            'INI trust' => ['ini-ca.pem', 'ini-certs'],
        ];
    }

    public function testDumpFailurePreservesTheClientError(): void
    {
        $process = new Process([PHP_BINARY, '-r', 'fwrite(STDERR, "Unknown database"); exit(1);']);
        $state = new MySqlSchemaState($this->createStub(MySqlConnection::class));

        try {
            (new ReflectionMethod($state, 'executeDumpProcess'))->invoke($state, $process, null, []);
            $this->fail('Expected the dump to fail.');
        } catch (ProcessFailedException $exception) {
            $this->assertSame($process, $exception->getProcess());
            $this->assertSame('Unknown database', $process->getErrorOutput());
        }
    }

    #[TestWith(['mysqldump  Ver 8.4.0 (MySQL Community Server)', false])]
    #[TestWith(['mysqldump  Ver 10.19 Distrib 11.8.2-MariaDB', true])]
    public function testDumpChoosesFlagsOnceAndPassesTheMigrationTableAsOneLiteralArgument(string $versionOutput, bool $mariaDb): void
    {
        $connection = $this->createStub(MySqlConnection::class);
        $connection->method('getConfig')->willReturn(['host' => '127.0.0.1', 'username' => 'user', 'database' => 'app']);
        $connection->method('getTablePrefix')->willReturn('prefix_');
        $migrationTable = 'archive $migrations" one';

        $version = $this->createStub(Process::class);
        $version->method('mustRun')->willReturnSelf();
        $version->method('getOutput')->willReturn($versionOutput);
        $schema = $this->createStub(Process::class);
        $schema->method('setTimeout')->willReturnSelf();
        $schema->method('mustRun')->willReturnSelf();
        $builder = $this->createStub(MySqlBuilder::class);
        $builder->method('hasTable')->willReturn(true);
        $connection->method('getSchemaBuilder')->willReturn($builder);
        $dump = $this->createMock(Process::class);
        $dump->method('setTimeout')->willReturnSelf();
        $dump->method('getOutput')->willReturn('migration rows');
        $dump->expects($this->once())->method('mustRun')->with(null, $this->callback(
            static fn (array $variables): bool => ($variables['HYPERVEL_LOAD_MIGRATION_TABLE'] ?? null) === 'prefix_' . $migrationTable,
        ))->willReturnSelf();
        $files = $this->createMock(Filesystem::class);
        $files->expects($this->once())->method('append')->with('/schema.sql', 'migration rows');

        $commands = [];
        $state = new MySqlSchemaState($connection, $files, static function (string $command) use (&$commands, $version, $schema, $dump): Process {
            $commands[] = $command;

            return match (count($commands)) {
                1 => $version,
                2 => $schema,
                3 => $dump,
            };
        });
        $state->withMigrationTable($migrationTable);

        $state->dump($connection, '/schema.sql');

        $this->assertSame('mysqldump --version', $commands[0]);
        $this->assertSame(! $mariaDb, str_contains($commands[1], ' --column-statistics=0'));
        $this->assertSame(! $mariaDb, str_contains($commands[1], ' --set-gtid-purged=OFF'));
        $this->assertSame($mariaDb, str_contains($commands[1], ' --ssl=off'));
        $this->assertStringContainsString(' "${:HYPERVEL_LOAD_MIGRATION_TABLE}" --no-create-info', $commands[2]);
    }
}
