<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Redis;

use Closure;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Redis\BackoffAlgorithm;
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
 * Check the connection settings on the underlying phpredis client.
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

    public function testConnectionOptionsOverrideSharedOptionsOnTheSocket(): void
    {
        $this->app->make('config')->set('database.redis.options.prefix', 'global_');
        $name = $this->addTestConnection(['options' => [
            'prefix' => 'per_connection_',
            'read_timeout' => 2.5,
            'scan_retry' => true,
            'scan_prefix' => true,
        ]]);

        $this->withClient($name, function (PhpRedis $client): void {
            $this->assertSame('per_connection_', $client->getOption(PhpRedis::OPT_PREFIX));
            $this->assertSame(2.5, $client->getOption(PhpRedis::OPT_READ_TIMEOUT));
            $this->assertSame(PhpRedis::SCAN_RETRY | PhpRedis::SCAN_PREFIX, $client->getOption(PhpRedis::OPT_SCAN));
        });
    }

    public function testTopLevelConnectionPrefixCannotOverrideOptions(): void
    {
        $name = $this->addTestConnection(['prefix' => 'top_level_', 'options' => ['prefix' => 'local_']]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('options.prefix');
        Redis::connection($name)->ping();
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
        $this->app->make('config')->set('database.redis.options.tcp_keepalive', 60);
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
            'shared option' => [[], 1],
            'connection options' => [['options' => ['tcp_keepalive' => 60]], 1],
            'connection disables shared keepalive' => [['options' => ['tcp_keepalive' => 0]], 0],
        ];
    }

    #[DataProvider('phpRedisBackoffAlgorithmsProvider')]
    public function testPhpRedisBackoffAlgorithmParsing(string $friendlyAlgorithmName, int $expectedAlgorithm): void
    {
        $name = $this->addTestConnection(['options' => ['backoff_algorithm' => $friendlyAlgorithmName]]);

        $this->withClient($name, function (PhpRedis $client) use ($expectedAlgorithm): void {
            $this->assertSame($expectedAlgorithm, $client->getOption(PhpRedis::OPT_BACKOFF_ALGORITHM));
        });
    }

    #[DataProvider('phpRedisBackoffAlgorithmsProvider')]
    public function testPhpRedisBackoffAlgorithm(string $friendlyAlgorithm, int $expectedAlgorithm): void
    {
        $name = $this->addTestConnection(['options' => ['backoff_algorithm' => BackoffAlgorithm::from($friendlyAlgorithm)]]);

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
            ['full_jitter', PhpRedis::BACKOFF_ALGORITHM_FULL_JITTER],
            ['equal_jitter', PhpRedis::BACKOFF_ALGORITHM_EQUAL_JITTER],
            ['exponential', PhpRedis::BACKOFF_ALGORITHM_EXPONENTIAL],
            ['uniform', PhpRedis::BACKOFF_ALGORITHM_UNIFORM],
            ['constant', PhpRedis::BACKOFF_ALGORITHM_CONSTANT],
        ];
    }

    public function testNumericBackoffCannotSilentlySelectDefault(): void
    {
        $name = $this->addTestConnection(['options' => ['backoff_algorithm' => 7]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('backoff_algorithm');
        Redis::connection($name)->ping();
    }

    public function testItFailsWithAnInvalidPhpRedisAlgorithm(): void
    {
        $name = $this->addTestConnection(['options' => ['backoff_algorithm' => 'foo']]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('foo');
        Redis::connection($name)->ping();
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
        $connections = config()->array('database.redis');
        $connection = $connections['default'];
        $connection['pool']['max_connections'] = 2;
        $connections[$name] = array_replace($connection, $config);
        config(['database.redis' => $connections]);

        return $name;
    }
}
