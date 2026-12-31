<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing\Concerns;

use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Foundation\Testing\RedisTestConfiguration;
use Hypervel\Foundation\Testing\RedisTestDatabases;
use Hypervel\Redis\Pool\PoolManager;
use Hypervel\Redis\RedisConfig;
use Hypervel\Support\Env;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function array_key_exists;
use function getenv;
use function putenv;

class InteractsWithRedisParallelTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Redis-related environment keys mutated by these tests.
     *
     * @var list<string>
     */
    private const array REDIS_ENVIRONMENT_KEYS = [
        'REDIS_HOST',
        'REDIS_CLUSTER_HOSTS_AND_PORTS',
        'REDIS_DB',
        'REDIS_TEST_DB_MIN',
        'REDIS_TEST_DB_MAX',
        'REDIS_TEST_SECONDARY_DB',
    ];

    /**
     * Original environment values.
     *
     * @var array<string, array{process: false|string, server_exists: bool, server: mixed, environment_exists: bool, environment: mixed}>
     */
    private array $originalEnvironmentValues = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->captureEnvironmentValues();
        $this->setRedisEnvironmentValue('REDIS_CLUSTER_HOSTS_AND_PORTS', null);
        $this->setRedisEnvironmentValue('REDIS_TEST_SECONDARY_DB', null);
        $this->setParallelTestingToken(false);
    }

    protected function tearDown(): void
    {
        $this->app->make(ParallelTesting::class)->resolveTokenUsing(null);
        $this->restoreEnvironmentValues();

        parent::tearDown();
    }

    public function testGetBaseRedisDbReturnsRedisDb(): void
    {
        $this->setRedisEnvironmentValue('REDIS_DB', '3');

        $this->assertSame(3, RedisTestDatabases::baseDatabase());
    }

    public function testGetBaseRedisDbDefaultsToZero(): void
    {
        $this->setRedisEnvironmentValue('REDIS_DB', null);

        $this->assertSame(0, RedisTestDatabases::baseDatabase());
    }

    public function testGetParallelRedisDbReturnsBaseWhenNotParallel(): void
    {
        $this->setRedisEnvironmentValue('REDIS_DB', '4');

        $this->assertSame(4, $this->harness()->parallelRedisDb());
    }

    public function testParallelWorkerUsesConfiguredMinimumRange(): void
    {
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MIN', '4');
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MAX', '8');
        $this->setParallelTestingToken('3');

        $this->assertSame(6, $this->harness()->parallelRedisDb());
    }

    public function testRedisTestDbMinDefaultsToRedisDb(): void
    {
        $this->setRedisEnvironmentValue('REDIS_DB', '4');
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MIN', null);
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MAX', '5');
        $this->setParallelTestingToken('2');

        $this->assertSame(5, $this->harness()->parallelRedisDb());
    }

    public function testRedisTestDbMaxDefaultsToFifteen(): void
    {
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MIN', '14');
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MAX', null);

        $this->assertSame([14, 15], RedisTestDatabases::workerDatabases());
    }

    public function testParallelWorkerOverflowFails(): void
    {
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MIN', '1');
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MAX', '2');
        $this->setParallelTestingToken('3');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Parallel Redis worker [3] has no configured Redis database.');

        $this->harness()->parallelRedisDb();
    }

    public function testSecondaryRedisDbIsRequired(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('REDIS_TEST_SECONDARY_DB must be set before requesting the secondary Redis test database.');

        $this->harness()->secondaryRedisDb();
    }

    public function testConfiguredSecondaryRedisDbIsReturned(): void
    {
        $this->setRedisEnvironmentValue('REDIS_DB', '1');
        $this->setRedisEnvironmentValue('REDIS_TEST_SECONDARY_DB', '9');

        $this->assertSame(9, $this->harness()->secondaryRedisDb());
    }

    public function testConfiguredSecondaryRedisDbIsSkippedDuringWorkerAllocation(): void
    {
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MIN', '1');
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MAX', '4');
        $this->setRedisEnvironmentValue('REDIS_TEST_SECONDARY_DB', '2');

        $this->setParallelTestingToken('1');
        $this->assertSame(1, $this->harness()->parallelRedisDb());

        $this->setParallelTestingToken('2');
        $this->assertSame(3, $this->harness()->parallelRedisDb());

        $this->setParallelTestingToken('3');
        $this->assertSame(4, $this->harness()->parallelRedisDb());
    }

    public function testSecondaryRedisDbMatchingPrimaryFails(): void
    {
        $this->setRedisEnvironmentValue('REDIS_DB', '2');
        $this->setRedisEnvironmentValue('REDIS_TEST_SECONDARY_DB', '2');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('REDIS_TEST_SECONDARY_DB must be different from the current Redis test database.');

        $this->harness()->secondaryRedisDb();
    }

    public function testInvalidRedisTestDbRangeFails(): void
    {
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MIN', '5');
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MAX', '4');
        $this->setParallelTestingToken('1');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('REDIS_TEST_DB_MAX must be greater than or equal to REDIS_TEST_DB_MIN.');

        $this->harness()->parallelRedisDb();
    }

    public function testInvalidRedisEnvironmentValueFails(): void
    {
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MIN', 'not-a-number');
        $this->setParallelTestingToken('1');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('REDIS_TEST_DB_MIN must be a non-negative integer.');

        $this->harness()->parallelRedisDb();
    }

    #[TestWith(['-1'])]
    #[TestWith(['null'])]
    public function testInvalidRedisDatabaseCannotFallBackToZero(string $value): void
    {
        $this->setRedisEnvironmentValue('REDIS_DB', $value);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('REDIS_DB must be a non-negative integer.');

        RedisTestDatabases::baseDatabase();
    }

    public function testOverflowingMaximumFailsBeforeBuildingTheWorkerRange(): void
    {
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MAX', PHP_INT_MAX . '0');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('REDIS_TEST_DB_MAX must be a non-negative integer.');

        RedisTestDatabases::maximumDatabase();
    }

    public function testInvalidTestTokenFails(): void
    {
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MIN', '1');
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MAX', '4');
        $this->setParallelTestingToken('zero');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('TEST_TOKEN must be a positive integer for Redis parallel testing.');

        $this->harness()->parallelRedisDb();
    }

    public function testCustomParallelTestingTokenResolverIsHonored(): void
    {
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MIN', '1');
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MAX', '5');
        $previousProcessToken = getenv('TEST_TOKEN');
        $previousServerTokenExists = array_key_exists('TEST_TOKEN', $_SERVER);
        $previousServerToken = $_SERVER['TEST_TOKEN'] ?? null;
        $previousEnvironmentTokenExists = array_key_exists('TEST_TOKEN', $_ENV);
        $previousEnvironmentToken = $_ENV['TEST_TOKEN'] ?? null;

        try {
            putenv('TEST_TOKEN=5');
            $_SERVER['TEST_TOKEN'] = '5';
            $_ENV['TEST_TOKEN'] = '5';
            $this->setParallelTestingToken('3');

            $this->assertSame(3, $this->harness()->parallelRedisDb());
        } finally {
            $previousProcessToken === false
                ? putenv('TEST_TOKEN')
                : putenv("TEST_TOKEN={$previousProcessToken}");

            if ($previousServerTokenExists) {
                $_SERVER['TEST_TOKEN'] = $previousServerToken;
            } else {
                unset($_SERVER['TEST_TOKEN']);
            }

            if ($previousEnvironmentTokenExists) {
                $_ENV['TEST_TOKEN'] = $previousEnvironmentToken;
            } else {
                unset($_ENV['TEST_TOKEN']);
            }
        }
    }

    public function testParallelTestingTokenCanBeResolvedBeforeTheTestCaseAppIsAssigned(): void
    {
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MIN', '1');
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MAX', '5');
        $this->setParallelTestingToken('4');

        $previousContainer = Container::getInstance();

        try {
            Container::setInstance($this->app);

            $this->assertSame(4, (new InteractsWithRedisHarness)->parallelRedisDb());
        } finally {
            Container::setInstance($previousContainer);
        }
    }

    public function testSequentialClusterUsesDatabaseZeroWithoutAllocatingAWorkerDatabase(): void
    {
        $this->setRedisEnvironmentValue('REDIS_CLUSTER_HOSTS_AND_PORTS', 'redis-cluster-1:6379');
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MIN', 'invalid');

        $this->assertSame(0, $this->harness()->parallelRedisDb());
    }

    public function testClusterRejectsParallelWorkers(): void
    {
        $this->setRedisEnvironmentValue('REDIS_CLUSTER_HOSTS_AND_PORTS', 'redis-cluster-1:6379');
        $this->setParallelTestingToken('9');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Redis Cluster integration tests must run serially. Run them with ./vendor/bin/phpunit instead of ParaTest.');

        $this->harness()->parallelRedisDb();
    }

    public function testClusterRejectsSecondaryLogicalDatabases(): void
    {
        $this->setRedisEnvironmentValue('REDIS_CLUSTER_HOSTS_AND_PORTS', 'redis-cluster-1:6379');
        $this->setRedisEnvironmentValue('REDIS_TEST_SECONDARY_DB', '1');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Redis Cluster does not support secondary logical databases.');

        $this->harness()->secondaryRedisDb();
    }

    public function testClusterSeedsAreTrimmedAndPreserveTheirConfiguredTransport(): void
    {
        $this->setRedisEnvironmentValue(
            'REDIS_CLUSTER_HOSTS_AND_PORTS',
            ' redis-cluster-1:6379, tls://redis-cluster-2:6380 '
        );

        $this->assertSame([
            'redis-cluster-1:6379',
            'tls://redis-cluster-2:6380',
        ], RedisTestConfiguration::clusterSeeds());
    }

    public function testClusterSeedsRejectEmptyEntries(): void
    {
        $this->setRedisEnvironmentValue(
            'REDIS_CLUSTER_HOSTS_AND_PORTS',
            'redis-cluster-1:6379, ,redis-cluster-3:6379'
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('REDIS_CLUSTER_HOSTS_AND_PORTS must be a comma-separated list of non-empty Redis Cluster seeds.');

        RedisTestConfiguration::clusterSeeds();
    }

    public function testSequentialSetupNormalizesEveryConfiguredConnectionToTheBaseDatabase(): void
    {
        $this->setRedisEnvironmentValue('REDIS_HOST', '127.0.0.1');
        $this->setRedisEnvironmentValue('REDIS_DB', '7');
        $config = $this->app->make('config');
        $config->set('database.redis.default.database', 1);
        $config->set('database.redis.cache.database', 2);
        $config->set('database.redis.queue.database', 3);

        $harness = $this->harness();
        $harness->runSetUp();

        $this->assertSame(7, $config->integer('database.redis.default.database'));
        $this->assertSame(7, $config->integer('database.redis.cache.database'));
        $this->assertSame(7, $config->integer('database.redis.queue.database'));
        $this->assertSame(1, $harness->flushRedisCalls);
    }

    public function testParallelSetupNormalizesEveryConfiguredConnectionToTheWorkerDatabase(): void
    {
        $this->setRedisEnvironmentValue('REDIS_HOST', '127.0.0.1');
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MIN', '4');
        $this->setRedisEnvironmentValue('REDIS_TEST_DB_MAX', '8');
        $this->setParallelTestingToken('3');
        $config = $this->app->make('config');
        $connections = $config->array('database.redis');
        $connections['jobs.primary'] = $connections['default'];
        $config->set('database.redis', $connections);

        $harness = $this->harness();
        $harness->runSetUp();

        $this->assertSame(6, $config->array('database.redis')['jobs.primary']['database']);
        $this->assertArrayNotHasKey('jobs', $config->array('database.redis'));
        $this->assertSame(6, $config->integer('database.redis.default.database'));
        $this->assertSame(6, $config->integer('database.redis.cache.database'));
        $this->assertSame(6, $config->integer('database.redis.session.database'));
        $this->assertSame(6, $config->integer('database.redis.queue.database'));
        $this->assertSame(6, $config->integer('database.redis.reverb.database'));
    }

    public function testClusterSetupBuildsCompleteClusterRecordsFromEveryNamedConnection(): void
    {
        $this->setRedisEnvironmentValue('REDIS_HOST', 'standalone-redis');
        $this->setRedisEnvironmentValue(
            'REDIS_CLUSTER_HOSTS_AND_PORTS',
            'redis-cluster-1:6379,redis-cluster-2:6379,redis-cluster-3:6379'
        );
        $config = $this->app->make('config');
        $config->set('database.redis.default.sentinel', [
            'enabled' => true,
            'nodes' => ['redis-sentinel:26379'],
            'master_name' => 'primary',
        ]);
        $config->set('database.redis.cache.base', $config->array('database.redis.default'));

        $harness = $this->harness();
        $harness->runSetUp();

        foreach (['default', 'cache', 'session', 'queue', 'reverb'] as $connectionName) {
            $connection = $config->array("database.redis.{$connectionName}");

            foreach (['base', 'url', 'host', 'port', 'database', 'name', 'sentinel'] as $member) {
                $this->assertArrayNotHasKey($member, $connection);
            }

            $this->assertSame([
                'enabled' => true,
                'seeds' => [
                    'redis-cluster-1:6379',
                    'redis-cluster-2:6379',
                    'redis-cluster-3:6379',
                ],
            ], $connection['cluster']);
            $this->assertSame(
                'tcp',
                $this->app->make(RedisConfig::class)->connectionConfig($connectionName)['scheme'],
            );
        }

        $this->assertTrue($harness->usesCluster());
        $this->assertSame(1, $harness->flushRedisCalls);
    }

    public function testDynamicConnectionsInheritTheConfiguredClusterTopology(): void
    {
        $this->setRedisEnvironmentValue('REDIS_CLUSTER_HOSTS_AND_PORTS', 'redis-cluster-1:6379');
        $config = $this->app->make('config');
        $config->set('database.redis.default.username', 'test-user');
        $config->set('database.redis.default.scheme', 'tls');
        $config->set('database.redis.default.context', ['verify_peer' => false]);
        $config->set('database.redis.default.options', ['prefix' => 'inherited:', 'max_retries' => 7]);
        $harness = $this->harness();

        $harness->runSetUp();
        $connectionName = $harness->createConnection('assertions.cluster', ['prefix' => ''], 3);
        $connection = $config->array('database.redis')[$connectionName];

        $this->assertSame('test-user', $connection['username']);
        $this->assertSame('tls', $connection['scheme']);
        $this->assertSame(['verify_peer' => false], $connection['context']);
        $this->assertSame(['enabled' => true, 'seeds' => ['redis-cluster-1:6379']], $connection['cluster']);
        $this->assertSame(['prefix' => '', 'max_retries' => 7], $connection['options']);
        $this->assertSame(3, $connection['pool']['max_connections']);

        foreach (['url', 'host', 'port', 'database', 'name', 'sentinel'] as $member) {
            $this->assertArrayNotHasKey($member, $connection);
        }

        $effectiveConnection = $this->app->make(RedisConfig::class)->connectionConfig($connectionName);
        $this->assertSame('tls', $effectiveConnection['scheme']);
        $this->assertSame('', $effectiveConnection['options']['prefix']);
        $this->assertSame(7, $effectiveConnection['options']['max_retries']);
    }

    public function testSetupIgnoresMetadataAndNonConnectionConfiguration(): void
    {
        $this->setRedisEnvironmentValue('REDIS_HOST', '127.0.0.1');
        $config = $this->app->make('config');
        $config->set('database.redis.client', 'phpredis');
        $config->set('database.redis.fixture', 'value');
        $options = $config->array('database.redis.options');

        $this->harness()->runSetUp();

        $this->assertSame('phpredis', $config->string('database.redis.client'));
        $this->assertSame('value', $config->string('database.redis.fixture'));
        $this->assertSame($options, $config->array('database.redis.options'));
    }

    public function testSetupTreatsEmptyConnectionUrlsAsUnset(): void
    {
        $this->setRedisEnvironmentValue('REDIS_HOST', '127.0.0.1');
        $this->setRedisEnvironmentValue('REDIS_DB', '7');
        $config = $this->app->make('config');
        $config->set('database.redis.cache.url', '');
        $config->set('database.redis.cache.database', 2);
        $harness = $this->harness();

        $harness->runSetUp();

        $this->assertSame(7, $config->integer('database.redis.cache.database'));
        $this->assertSame(1, $harness->flushRedisCalls);
    }

    #[TestWith(['url'])]
    #[TestWith(['base.url'])]
    public function testSetupRejectsUrlConfiguredConnections(string $setting): void
    {
        $this->setRedisEnvironmentValue('REDIS_HOST', '127.0.0.1');
        $this->setRedisEnvironmentValue('REDIS_DB', '7');
        $this->app->make('config')->set('database.redis.default.database', 2);
        $this->app->make('config')->set("database.redis.cache.{$setting}", 'redis://127.0.0.1:6379/4');
        $harness = $this->harness();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Redis connection [cache] must not use a URL during integration tests');

        try {
            $harness->runSetUp();
        } finally {
            $this->assertSame(0, $harness->flushRedisCalls);
            $this->assertSame(2, config()->integer('database.redis.default.database'));
        }
    }

    public function testTeardownClosesPoolsAndPropagatesAFlushFailure(): void
    {
        $pools = Double::for(PoolManager::class)->strict();
        $pools->expects('purgeAll');
        $this->app->instance(PoolManager::class, $pools);
        $harness = $this->harness();
        $harness->flushFailure = new RuntimeException('Redis flush failed.');

        try {
            $harness->runTearDown();
            $this->fail('The flush failure was swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertSame($harness->flushFailure, $exception);
        }
    }

    /**
     * Get an InteractsWithRedis harness.
     */
    private function harness(): InteractsWithRedisHarness
    {
        return new InteractsWithRedisHarness($this->app);
    }

    /**
     * Set the parallel testing token resolver.
     */
    private function setParallelTestingToken(string|false $token): void
    {
        $this->app->make(ParallelTesting::class)->resolveTokenUsing(fn () => $token);
    }

    /**
     * Capture original environment values.
     */
    private function captureEnvironmentValues(): void
    {
        foreach (self::REDIS_ENVIRONMENT_KEYS as $key) {
            $this->originalEnvironmentValues[$key] = [
                'process' => getenv($key),
                'server_exists' => array_key_exists($key, $_SERVER),
                'server' => $_SERVER[$key] ?? null,
                'environment_exists' => array_key_exists($key, $_ENV),
                'environment' => $_ENV[$key] ?? null,
            ];
        }
    }

    /**
     * Set a Redis environment value.
     */
    private function setRedisEnvironmentValue(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_SERVER[$key], $_ENV[$key]);
        } else {
            putenv("{$key}={$value}");
            $_SERVER[$key] = $value;
            $_ENV[$key] = $value;
        }

        Env::flushRepository();
    }

    /**
     * Restore original environment values.
     */
    private function restoreEnvironmentValues(): void
    {
        foreach ($this->originalEnvironmentValues as $key => $value) {
            $value['process'] === false
                ? putenv($key)
                : putenv("{$key}={$value['process']}");

            if ($value['server_exists']) {
                $_SERVER[$key] = $value['server'];
            } else {
                unset($_SERVER[$key]);
            }

            if ($value['environment_exists']) {
                $_ENV[$key] = $value['environment'];
            } else {
                unset($_ENV[$key]);
            }
        }

        Env::flushRepository();
    }
}

class InteractsWithRedisHarness
{
    use InteractsWithRedis;

    public int $flushRedisCalls = 0;

    public ?RuntimeException $flushFailure = null;

    public function __construct(
        protected ?ApplicationContract $app = null
    ) {
    }

    /**
     * Get the current primary Redis DB number.
     */
    public function parallelRedisDb(): int
    {
        return $this->getParallelRedisDb();
    }

    /**
     * Get the secondary Redis DB number.
     */
    public function secondaryRedisDb(): int
    {
        return $this->getSecondaryRedisDb();
    }

    /**
     * Run Redis setup.
     */
    public function runSetUp(): void
    {
        $this->setUpInteractsWithRedis();
    }

    /**
     * Run Redis teardown.
     */
    public function runTearDown(): void
    {
        $this->tearDownInteractsWithRedis();
    }

    /**
     * Determine if the harness uses Redis Cluster.
     */
    public function usesCluster(): bool
    {
        return $this->usingRedisCluster();
    }

    /**
     * Create a named Redis connection.
     *
     * @param array<string, mixed> $options
     */
    public function createConnection(string $name, array $options, int $maxConnections): string
    {
        return $this->createRedisConnectionWithOptions($name, $options, $maxConnections);
    }

    /**
     * Flush the Redis database.
     */
    protected function flushRedis(): void
    {
        ++$this->flushRedisCalls;

        if ($this->flushFailure !== null) {
            throw $this->flushFailure;
        }
    }
}
