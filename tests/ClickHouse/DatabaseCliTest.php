<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Cli\ConfigurationFactory;
use Hypervel\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\Console\DbCommand;
use Hypervel\Database\DatabaseCliManager;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use UnexpectedValueException;

use function array_map;
use function array_merge;
use function array_replace;
use function compact;
use function implode;
use function realpath;
use function strlen;
use function substr;

class DatabaseCliTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('defaultConfigurations')]
    public function testDefaultConfigurationSelectsTheBundledDocumentWithoutOpeningAConnection(array $overrides): void
    {
        $configuration = (new ConfigurationFactory)->make($this->configuration($overrides));
        $configFile = substr($configuration->arguments[0], strlen('--config-file='));

        $this->assertSame('clickhouse-client', $configuration->command);
        $this->assertSame([
            '--config-file=' . $configFile,
            '--host=unreachable.test',
            '--port=9000',
            '--database=analytics',
            '--no-secure',
        ], $configuration->arguments);
        $this->assertSame(realpath(__DIR__ . '/../../src/clickhouse/resources/clickhouse-client.xml'), realpath($configFile));
        $this->assertSame("<clickhouse/>\n", file_get_contents($configFile));
        $this->assertSame(['CLICKHOUSE_USER' => 'default', 'CLICKHOUSE_PASSWORD' => ''], $configuration->environment);
    }

    /**
     * Supply omitted and nullable optional native client configuration.
     */
    public static function defaultConfigurations(): array
    {
        return [
            'omitted' => [[]],
            'null block' => [['cli' => null]],
            'null options' => [['cli' => [
                'command' => null,
                'config_file' => null,
                'host' => null,
                'port' => null,
                'secure' => null,
                'arguments' => null,
            ]]],
        ];
    }

    public function testExplicitNativeConfigurationAndExtrasDoNotDependOnHttpOptions(): void
    {
        $arguments = [
            '--format=PrettyCompact',
            '--query=SELECT 1; SELECT 2',
            '--param_label=one two',
            '--accept-invalid-certificate',
            '--tls-sni-override=server.test',
            '--quota_key=tenant',
            '--log_comment=',
        ];
        $configuration = (new ConfigurationFactory)->make($this->configuration([
            'host' => null,
            'port' => 8443,
            'secure' => true,
            'tls' => ['certificate' => '/http-only/client.pem'],
            'cli' => [
                'command' => '/native client/clickhouse-client',
                'config_file' => '/unopened/native client.xml',
                'host' => '[::1]',
                'port' => '19000',
                'secure' => 'false',
                'arguments' => $arguments,
            ],
        ]));

        $this->assertSame('/native client/clickhouse-client', $configuration->command);
        $this->assertSame(array_merge([
            '--config-file=/unopened/native client.xml',
            '--host=[::1]',
            '--port=19000',
            '--database=analytics',
            '--no-secure',
        ], $arguments), $configuration->arguments);
    }

    #[DataProvider('securityConfigurations')]
    public function testNativePortDefaultsFollowEffectiveSecurity(array $overrides, int $port, string $security): void
    {
        $configuration = (new ConfigurationFactory)->make($this->configuration($overrides));

        $this->assertSame('--port=' . $port, $configuration->arguments[2]);
        $this->assertSame($security, $configuration->arguments[4]);
    }

    /**
     * Supply inherited, overridden, and nullable native security settings.
     */
    public static function securityConfigurations(): array
    {
        return [
            'secure connection' => [['secure' => true], 9440, '--secure'],
            'raw URL boolean' => [['secure' => 'true'], 9440, '--secure'],
            'native TLS override' => [['cli' => ['secure' => true]], 9440, '--secure'],
            'native plaintext override' => [['secure' => true, 'cli' => ['secure' => false]], 9000, '--no-secure'],
            'nullable native options' => [['secure' => true, 'cli' => ['secure' => null, 'port' => null]], 9440, '--secure'],
            'explicit TLS port' => [['cli' => ['secure' => true, 'port' => 19440]], 19440, '--secure'],
        ];
    }

    #[DataProvider('credentials')]
    public function testCredentialsRemainUnchangedInTheEnvironment(string $username, string $password): void
    {
        $configuration = (new ConfigurationFactory)->make($this->configuration(compact('username', 'password')));

        $this->assertSame(['CLICKHOUSE_USER' => $username, 'CLICKHOUSE_PASSWORD' => $password], $configuration->environment);
        $this->assertCount(5, $configuration->arguments);
        $this->assertStringNotContainsString('--user', implode(' ', $configuration->arguments));
        $this->assertStringNotContainsString('--password', implode(' ', $configuration->arguments));
    }

    /**
     * Supply credentials that must not be omitted, escaped, or interpolated.
     */
    public static function credentials(): array
    {
        return [
            ['default', ''],
            ['0', '0'],
            ['null', '<xml>&"quotes"\' and $shell; text'],
            ['reader', "line one\nline two\xff"],
        ];
    }

    #[DataProvider('roles')]
    public function testFrameworkRoleAndUrlSelectionReachTheFactoryWithoutDatabaseResolution(?string $role, string $host, string $username): void
    {
        $config = $this->configuration([
            'url' => 'clickhouse://base:base-secret@base.test:8123/analytics',
            'read' => [
                'url' => 'clickhouse://reader:0@read.test:8443/analytics?secure=true',
            ],
            'write' => [
                ['host' => ['write.test', 'other.test'], 'username' => 'writer'],
                ['host' => 'unused.test'],
            ],
        ]);
        if ($role === null) {
            unset($config['read'], $config['write']);
        }

        $configuration = (new ConfigurationFactory)->make($this->selectedConnection($config, $role));

        $this->assertSame('--host=' . $host, $configuration->arguments[1]);
        $this->assertSame($role === 'read' ? '--port=9440' : '--port=9000', $configuration->arguments[2]);
        $this->assertSame('--database=analytics', $configuration->arguments[3]);
        $this->assertSame($role === 'read' ? '--secure' : '--no-secure', $configuration->arguments[4]);
        $this->assertSame([
            'CLICKHOUSE_USER' => $username,
            'CLICKHOUSE_PASSWORD' => $role === 'read' ? '0' : 'base-secret',
        ], $configuration->environment);
    }

    /**
     * Supply each role selected by the existing database command.
     */
    public static function roles(): array
    {
        return [[null, 'base.test', 'base'], ['read', 'read.test', 'reader'], ['write', 'write.test', 'writer']];
    }

    public function testSplitCannotLaunchTheBaseClientWithoutARole(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Specify exactly one of --read or --write');

        $this->selectedConnection($this->configuration(['read' => ['host' => 'replica.test']]), null);
    }

    private function selectedConnection(array $config, ?string $role): array
    {
        $application = Double::for(Application::class, override: true)->strict();
        $application->expects('make')->with('config')->returns(new Repository([
            'database' => ['default' => 'clickhouse', 'connections' => ['clickhouse' => $config]],
        ]));

        $factory = new ConnectionFactory($application->instance());
        $factory->extend('clickhouse', static fn () => throw new LogicException('The CLI must not open a connection.'));
        $application->allows('make')->with('db.factory')->returns($factory);

        $command = new DbCommand;
        $command->setHypervel($application->instance());
        $input = new ArrayInput($role === null ? [] : ['--' . $role => true]);
        $input->bind($command->getDefinition());
        $command->setInput($input);

        return $command->getConnection(new DatabaseCliManager);
    }

    #[DataProvider('invalidConfigurations')]
    public function testMalformedConfigurationReportsTheSettingWithoutItsValue(array $overrides, string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($key);

        (new ConfigurationFactory)->make($this->configuration($overrides));
    }

    /**
     * Supply invalid process values and raw native port/security configuration.
     */
    public static function invalidConfigurations(): array
    {
        return [
            [['cli' => false], 'cli'],
            [['cli' => ['config_file' => '']], 'config_file'],
            [['cli' => ['config_file' => "secret\0.xml"]], 'config_file'],
            [['cli' => ['command' => '']], 'command'],
            [['host' => ''], 'host'],
            [['database' => ''], 'database'],
            [['username' => ''], 'username'],
            [['password' => "secret\0password"], 'password'],
            [['cli' => ['port' => 0]], 'port'],
            [['cli' => ['port' => 65536]], 'port'],
            [['cli' => ['port' => 1.5]], 'port'],
            [['cli' => ['port' => true]], 'port'],
            [['cli' => ['port' => 'invalid']], 'port'],
            [['cli' => ['secure' => 'invalid']], 'secure'],
            [['cli' => ['arguments' => ['format' => '--format=CSV']]], 'arguments'],
        ];
    }

    public function testNonStringConfigPathsReportTheSetting(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ClickHouse cli.config_file must be a nonempty string without NUL bytes.');

        (new ConfigurationFactory)->make($this->configuration(['cli' => ['config_file' => 42]]));
    }

    #[DataProvider('requiredStrings')]
    public function testMissingRequiredStringsReportTheSettingWithoutPhpWarnings(string $key): void
    {
        $config = $this->configuration();
        unset($config[$key]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ClickHouse ' . $key . ' must be ');

        (new ConfigurationFactory)->make($config);
    }

    public static function requiredStrings(): iterable
    {
        yield ['host'];
        yield ['database'];
        yield ['username'];
        yield ['password'];
    }

    #[DataProvider('invalidArguments')]
    public function testExtrasCannotOverrideManagedConfigurationOrUseAmbiguousSyntax(string $argument): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cli.arguments');

        (new ConfigurationFactory)->make($this->configuration(['cli' => ['arguments' => [$argument]]]));
    }

    /**
     * Supply managed options, abbreviations, and unsupported argument forms.
     */
    public static function invalidArguments(): array
    {
        $arguments = [
            '--host=other', '--port=9001', '--database=other', '--user=other', '--password=secret',
            '--ask-password', '--ssh-key-file=key', '--ssh-key-passphrase=secret', '--jwt=secret',
            '--one-time-password=secret', '--login', '--oauth-url=url', '--oauth-client-id=id',
            '--oauth-audience=audience', '--secure', '--no-secure', '--config=file',
            '--config-file=file', '--connection=other', '--pass=secret', '--conf=file', '--dat=other',
            '--secur', '--no-secur', '--', '-uother', '—user=other', '–user=other', '−user=other',
            'value', '=value', '--=value', '--format CSV', "--query=SELECT\0 1", '',
        ];

        return array_map(static fn (string $argument): array => [$argument], $arguments);
    }

    /**
     * Build a selected connection record with required application settings.
     */
    protected function configuration(array $overrides = []): array
    {
        return array_replace([
            'driver' => 'clickhouse',
            'host' => 'unreachable.test',
            'port' => 8123,
            'database' => 'analytics',
            'username' => 'default',
            'password' => '',
        ], $overrides);
    }
}
