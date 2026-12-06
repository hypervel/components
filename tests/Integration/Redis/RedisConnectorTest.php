<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Redis;

use Closure;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Redis\RedisConnection;
use Hypervel\Support\Facades\Redis;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Redis as PhpRedis;
use ReflectionClass;

use function array_replace;
use function is_string;
use function str_contains;

/**
 * Tests that Redis connection configuration is correctly applied to the
 * underlying phpredis client. Ported from Laravel's RedisConnectorTest
 * (phpredis portions only — predis is not supported).
 */
class RedisConnectorTest extends TestCase
{
    use InteractsWithRedis;

    /**
     * Set up the standalone Redis configuration tests.
     */
    protected function setUp(): void
    {
        parent::setUp();

        if ($this->usingRedisCluster()) {
            $this->markTestSkipped('These connection options require standalone phpredis.');
        }
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        // Suppress pool log output
        $app->make('config')->set('app.stdout_log.level', []);
    }

    public function testDefaultConfiguration(): void
    {
        $host = $this->app->make('config')->get('database.redis.default.host');
        $port = $this->app->make('config')->get('database.redis.default.port');

        $this->withClient('default', function (PhpRedis $client) use ($host, $port): void {
            $this->assertSame($host, $client->getHost());
            $this->assertSame($port, $client->getPort());
        });
    }

    public function testPhpRedisConnectSignatureAndConnection(): void
    {
        $redis = new PhpRedis;
        $reflection = new ReflectionClass($redis);
        $parameters = $reflection->getMethod('connect')->getParameters();

        $this->assertSame('host', $parameters[0]->getName());
        $this->assertSame('port', $parameters[1]->getName());
        $this->assertSame('timeout', $parameters[2]->getName());
        $this->assertSame('persistent_id', $parameters[3]->getName());

        $connected = $redis->connect(
            env('REDIS_HOST', '127.0.0.1'),
            (int) env('REDIS_PORT', 6379),
            0.0,
            null,
            0,
            0,
        );

        $this->assertTrue($connected);

        try {
            $password = env('REDIS_PASSWORD', null);
            if (is_string($password) && $password !== '') {
                $username = env('REDIS_USERNAME', null);
                $this->assertTrue($redis->auth(
                    $username !== null && $username !== '' ? [$username, $password] : $password,
                ));
            }

            $this->assertTrue($redis->select($this->getParallelRedisDb()));

            $ping = $redis->ping();
            $this->assertTrue($ping === true || str_contains((string) $ping, 'PONG'));
        } finally {
            $redis->close();
        }
    }

    public function testUrl(): void
    {
        $host = env('REDIS_HOST', '127.0.0.1');
        $port = (int) env('REDIS_PORT', 6379);

        $name = $this->addTestConnection([
            'url' => "redis://{$host}:{$port}",
            'password' => env('REDIS_PASSWORD', null) ?: null,
            'database' => $this->getParallelRedisDb(),
        ]);

        $this->withClient($name, function (PhpRedis $client) use ($host, $port): void {
            // redis:// URL maps to tcp:// scheme via ConfigurationUrlParser driver aliases
            $this->assertSame("tcp://{$host}", $client->getHost());
            $this->assertEquals($port, $client->getPort());
        });
    }

    public function testUrlWithScheme(): void
    {
        $host = env('REDIS_HOST', '127.0.0.1');
        $port = (int) env('REDIS_PORT', 6379);

        $name = $this->addTestConnection([
            'url' => "tcp://{$host}:{$port}",
            'password' => env('REDIS_PASSWORD', null) ?: null,
            'database' => $this->getParallelRedisDb(),
        ]);

        $this->withClient($name, function (PhpRedis $client) use ($host, $port): void {
            $this->assertSame("tcp://{$host}", $client->getHost());
            $this->assertEquals($port, $client->getPort());
        });
    }

    public function testScheme(): void
    {
        $host = env('REDIS_HOST', '127.0.0.1');
        $port = (int) env('REDIS_PORT', 6379);

        $name = $this->addTestConnection([
            'scheme' => 'tcp',
            'host' => $host,
            'password' => env('REDIS_PASSWORD', null) ?: null,
            'port' => $port,
            'database' => $this->getParallelRedisDb(),
        ]);

        $this->withClient($name, function (PhpRedis $client) use ($host, $port): void {
            $this->assertSame("tcp://{$host}", $client->getHost());
            $this->assertEquals($port, $client->getPort());
        });
    }

    public function testPerConnectionPrefixOverridesGlobalPrefix(): void
    {
        $name = $this->addTestConnection([
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD', null) ?: null,
            'port' => (int) env('REDIS_PORT', 6379),
            'database' => $this->getParallelRedisDb(),
            'options' => [
                'prefix' => 'per_connection_',
            ],
        ]);

        // Set a global prefix that should be overridden
        $this->app->make('config')->set('database.redis.options.prefix', 'global_');

        // Must purge + re-resolve since config changed after initial resolution
        $this->app->make('redis')->purge($name);

        $this->withClient($name, function (PhpRedis $client): void {
            $this->assertSame('per_connection_', $client->getOption(PhpRedis::OPT_PREFIX));
        });
    }

    public function testTopLevelConnectionPrefixOverridesGlobalAndLocalPrefix(): void
    {
        $name = $this->addTestConnection([
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD', null) ?: null,
            'port' => (int) env('REDIS_PORT', 6379),
            'database' => $this->getParallelRedisDb(),
            'prefix' => 'top_level_',
            'options' => [
                'prefix' => 'per_connection_',
            ],
        ]);

        $this->app->make('config')->set('database.redis.options.prefix', 'global_');
        $this->app->make('redis')->purge($name);

        $this->withClient($name, function (PhpRedis $client): void {
            $this->assertSame('top_level_', $client->getOption(PhpRedis::OPT_PREFIX));
        });
    }

    public function testClientNameIsApplied(): void
    {
        $name = $this->addTestConnection([
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD', null) ?: null,
            'port' => (int) env('REDIS_PORT', 6379),
            'database' => $this->getParallelRedisDb(),
            'name' => 'hypervel-connector-test',
        ]);

        $this->withClient($name, function (PhpRedis $client): void {
            $this->assertSame('hypervel-connector-test', $client->client('GETNAME'));
        });
    }

    #[DataProvider('tcpKeepaliveProvider')]
    public function testTcpKeepaliveOptionIsApplied(array $keepalive, int $expected): void
    {
        $name = $this->addTestConnection([
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD', null) ?: null,
            'port' => (int) env('REDIS_PORT', 6379),
            'database' => $this->getParallelRedisDb(),
            ...$keepalive,
        ]);

        $this->withClient($name, function (PhpRedis $client) use ($expected): void {
            $this->assertSame($expected, $client->getOption(PhpRedis::OPT_TCP_KEEPALIVE));
        });
    }

    /**
     * Provide TCP keepalive configurations and the resulting option value.
     */
    public static function tcpKeepaliveProvider(): array
    {
        return [
            'connection level' => [['tcp_keepalive' => 60], 1],
            'connection options' => [['options' => ['tcp_keepalive' => 60]], 1],
            'connection options override connection level' => [['tcp_keepalive' => 60, 'options' => ['tcp_keepalive' => 0]], 0],
        ];
    }

    #[DataProvider('phpRedisBackoffAlgorithmsProvider')]
    public function testPhpRedisBackoffAlgorithmParsing(string $friendlyAlgorithmName, int $expectedAlgorithm): void
    {
        $name = $this->addTestConnection(['backoff_algorithm' => $friendlyAlgorithmName]);

        $this->withClient($name, function (PhpRedis $client) use ($expectedAlgorithm): void {
            $this->assertSame($expectedAlgorithm, $client->getOption(PhpRedis::OPT_BACKOFF_ALGORITHM));
        });
    }

    #[DataProvider('phpRedisBackoffAlgorithmsProvider')]
    public function testPhpRedisBackoffAlgorithm(string $friendlyAlgorithm, int $expectedAlgorithm): void
    {
        $name = $this->addTestConnection(['backoff_algorithm' => $expectedAlgorithm]);

        $this->withClient($name, function (PhpRedis $client) use ($expectedAlgorithm): void {
            $this->assertSame($expectedAlgorithm, $client->getOption(PhpRedis::OPT_BACKOFF_ALGORITHM));
        });
    }

    /**
     * Provide friendly backoff names and their native algorithms.
     */
    public static function phpRedisBackoffAlgorithmsProvider(): array
    {
        return [
            ['default', PhpRedis::BACKOFF_ALGORITHM_DEFAULT],
            ['decorrelated_jitter', PhpRedis::BACKOFF_ALGORITHM_DECORRELATED_JITTER],
            ['equal_jitter', PhpRedis::BACKOFF_ALGORITHM_EQUAL_JITTER],
            ['exponential', PhpRedis::BACKOFF_ALGORITHM_EXPONENTIAL],
            ['uniform', PhpRedis::BACKOFF_ALGORITHM_UNIFORM],
            ['constant', PhpRedis::BACKOFF_ALGORITHM_CONSTANT],
        ];
    }

    public function testAnInvalidPhpRedisBackoffAlgorithmIsConvertedToDefault(): void
    {
        $name = $this->addTestConnection(['backoff_algorithm' => 7]);

        $this->withClient($name, function (PhpRedis $client): void {
            $this->assertSame(PhpRedis::BACKOFF_ALGORITHM_DEFAULT, $client->getOption(PhpRedis::OPT_BACKOFF_ALGORITHM));
        });
    }

    public function testItFailsWithAnInvalidPhpRedisAlgorithm(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Algorithm [foo] is not a valid PhpRedis backoff algorithm'));

        $name = $this->addTestConnection(['backoff_algorithm' => 'foo']);

        // Acquiring the pooled connection builds the native client and applies its options.
        Redis::connection($name)->withConnection(static function (RedisConnection $connection): void {
        });
    }

    /**
     * Execute a callback with the underlying phpredis client for a named connection.
     *
     * @param Closure(PhpRedis): void $callback
     */
    private function withClient(string $name, Closure $callback): void
    {
        Redis::connection($name)->withConnection(
            function (RedisConnection $connection) use ($callback): void {
                $client = $connection->client();
                $this->assertInstanceOf(PhpRedis::class, $client);

                $callback($client);
            },
            transform: false
        );
    }

    /**
     * Add a test Redis connection and return its name.
     */
    private function addTestConnection(array $config): string
    {
        static $counter = 0;
        $name = 'connector_test_' . ++$counter;
        $connection = $this->app->make('config')->array('database.redis.default');
        $connection['pool']['max_connections'] = 2;

        $config = array_replace($connection, $config);

        $this->app->make('config')->set("database.redis.{$name}", $config);

        return $name;
    }
}
