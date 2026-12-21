<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\Grammar;
use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Foundation\Testing\Concerns\InteractsWithParallelDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Tests\Integration\ClickHouse\Concerns\InteractsWithClickHouse;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;

use function http_build_query;
use function json_encode;

class ServiceFixtureTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('invalidConfigurations')]
    public function testUnsafeConfigurationFailsBeforeRegisteringEitherConnection(string $url, string $message, bool $default, ?string $token): void
    {
        $this->withEnvironmentValues([
            'CLICKHOUSE_URL' => $url,
            'TEST_TOKEN' => $token,
            'HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES' => null,
        ], function () use ($url, $message, $default): void {
            $config = new Repository(['database' => ['default' => $default ? 'clickhouse' : 'testing', 'connections' => []]]);
            $app = $this->application($config);

            try {
                (new ClickHouseFixtureConfiguration)->configureClickHouse($app);
                $this->fail('An unsafe service fixture configuration was accepted.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
                $this->assertStringNotContainsString($url, $exception->getMessage());
                $this->assertStringNotContainsString('fixture-secret', $exception->getMessage());
                $this->assertStringNotContainsString('fixture-user', $exception->getMessage());
            }

            $this->assertSame([], $config->array('database.connections'));
        });
    }

    /**
     * Cover both connection arrangements before serial or parallel preparation.
     */
    public static function invalidConfigurations(): iterable
    {
        $base = 'clickhouse://fixture-user:fixture-secret@unopened.invalid/bootstrap';
        $cases = [
            'scheme' => ['mysql://fixture-user:fixture-secret@unopened.invalid/bootstrap', 'clickhouse driver'],
            'query driver' => [$base . '?driver=mysql', 'clickhouse driver'],
        ];

        foreach (['read', 'write'] as $role) {
            foreach ([
                'database' => ['database' => 'other_database'],
                'url' => ['url' => $base],
                'null database' => ['database' => null],
                'null url' => ['url' => null],
                'list database' => [['host' => 'unopened.invalid'], ['database' => 'other_database']],
                'list url' => [['url' => $base]],
                'scalar' => 'unopened.invalid',
                'scalar list entry' => ['unopened.invalid'],
            ] as $name => $record) {
                $cases["{$role} {$name}"] = [
                    $base . '?' . http_build_query([$role => json_encode($record, JSON_THROW_ON_ERROR)]),
                    "test {$role}",
                ];
            }
        }

        foreach ($cases as $name => [$url, $message]) {
            foreach ([true, false] as $default) {
                foreach ([null, '2'] as $token) {
                    yield $name . ($default ? ' default' : ' non-default') . ($token === null ? ' serial' : ' parallel') => [$url, $message, $default, $token];
                }
            }
        }
    }

    #[DataProvider('connectionArrangements')]
    public function testAcceptedRoleOptionsInheritTheIsolatedDatabase(bool $default, ?string $token, bool $withoutDatabases): void
    {
        $url = 'clickhouse://fixture-user:fixture-secret@unopened.invalid:8123/bootstrap?' . http_build_query([
            'read' => json_encode(['host' => 'reader.invalid'], JSON_THROW_ON_ERROR),
            'write' => json_encode([['username' => 'writer', 'password' => 'writer-secret']], JSON_THROW_ON_ERROR),
        ]);

        $this->withEnvironmentValues([
            'CLICKHOUSE_URL' => $url,
            'CLICKHOUSE_TEST_DATABASE' => 'fixture',
            'TEST_TOKEN' => $token,
            'HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES' => null,
        ], function () use ($default, $token, $withoutDatabases): void {
            $_SERVER['HYPERVEL_PARALLEL_TESTING_WITHOUT_DATABASES'] = $withoutDatabases ? '1' : '';
            $config = new Repository(['database' => ['default' => $default ? 'clickhouse' : 'testing', 'connections' => []]]);
            $fixture = new ClickHouseFixtureConfiguration;
            $fixture->configureClickHouse($this->application($config));

            $bootstrap = $config->array('database.connections.clickhouse_bootstrap');
            $connection = $config->array('database.connections.clickhouse');
            $expected = $token !== null && ! $withoutDatabases ? "fixture_test_{$token}" : 'fixture';
            $this->assertSame('bootstrap', $bootstrap['database']);
            $this->assertSame($expected, $connection['database']);
            $this->assertArrayNotHasKey('url', $bootstrap);
            $this->assertArrayNotHasKey('url', $connection);

            $selector = new EndpointSelector($connection, new ConfigurationUrlParser);
            $this->assertSame($expected, $selector->read[0]->database);
            $this->assertSame($expected, $selector->write[0]->database);
            $this->assertSame('reader.invalid', $selector->read[0]->host);
            $this->assertSame('fixture-user', $selector->read[0]->username);
            $this->assertSame('unopened.invalid', $selector->write[0]->host);
            $this->assertSame('writer', $selector->write[0]->username);
            $this->assertSame('writer-secret', $selector->write[0]->password);

            Container::getInstance()->instance('config', $config);
            $bootstrapConnection = Double::for(Connection::class)->strict();
            $bootstrapConnection->expects('getQueryGrammar')->returns(new Grammar($bootstrapConnection));
            $bootstrapConnection->expects('statement')
                ->with('create database if not exists `' . $expected . '`')->returns(true);
            DB::shouldReceive('connection')->once()->with('clickhouse_bootstrap')->andReturn($bootstrapConnection);

            $fixture->prepareClickHouseDatabase();
            $fixture->prepareClickHouseDatabase();
        });
    }

    /**
     * Exercise runner-token isolation and its explicit opt-out.
     */
    public static function connectionArrangements(): iterable
    {
        foreach ([true, false] as $default) {
            yield $default ? 'default serial' : 'non-default serial' => [$default, null, false];
            yield $default ? 'default parallel' : 'non-default parallel' => [$default, '2', false];
            yield $default ? 'default opt-out' : 'non-default opt-out' => [$default, '2', true];
        }
    }

    public function testUnconfiguredServiceDoesNotRegisterConnections(): void
    {
        $this->withEnvironmentValues(['CLICKHOUSE_URL' => null, 'CLICKHOUSE_HOSTS' => null], function (): void {
            $config = new Repository(['database' => ['default' => 'testing', 'connections' => []]]);
            (new ClickHouseFixtureConfiguration)->configureClickHouse($this->application($config));

            $this->assertSame([], $config->array('database.connections'));
        });
    }

    /**
     * Supply configuration services only, rejecting any database resolution.
     */
    protected function application(Repository $config): Application
    {
        $app = Double::for(Application::class, override: true)->strict();
        $app->allows('make')->with('config')->returns($config);
        $app->allows('make')->with(ConfigurationUrlParser::class)->returns(new ConfigurationUrlParser);

        return $app->instance();
    }
}

class ClickHouseFixtureConfiguration
{
    use InteractsWithClickHouse {
        configureClickHouse as public;
        prepareClickHouseDatabase as public;
    }
    use InteractsWithParallelDatabase;

    /**
     * Run preparation in the test's existing coroutine.
     */
    protected function runInCoroutine(callable $callback): void
    {
        $callback();
    }
}
