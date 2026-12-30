<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing\Concerns;

use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Foundation\Testing\Concerns\InteractsWithMeilisearch;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Foundation\Testing\Concerns\InteractsWithServer;
use Hypervel\Foundation\Testing\Concerns\InteractsWithTypesense;
use Hypervel\Support\Env;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Meilisearch\Client as MeilisearchClient;
use Meilisearch\Contracts\IndexesQuery;
use Meilisearch\Contracts\IndexesResults;
use Meilisearch\Contracts\TasksQuery;
use Meilisearch\Contracts\TasksResults;
use Meilisearch\Endpoints\Indexes;
use Meilisearch\Exceptions\TimeOutException;
use RuntimeException;

use function array_key_exists;
use function getenv;
use function putenv;

class ExternalServiceOptInTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * External-service host keys mutated by these tests.
     *
     * @var list<string>
     */
    private const array ENVIRONMENT_KEYS = [
        'REDIS_HOST',
        'REDIS_CLUSTER_HOSTS_AND_PORTS',
        'MEILISEARCH_HOST',
        'TYPESENSE_HOST',
        'TEST_SERVER_HOST',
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
    }

    protected function tearDown(): void
    {
        $this->restoreEnvironmentValues();

        parent::tearDown();
    }

    public function testRedisSkipsBeforeFlushingWhenHostIsNotConfigured(): void
    {
        $this->setExternalServiceEnvironmentValue('REDIS_HOST', null);
        $this->setExternalServiceEnvironmentValue('REDIS_CLUSTER_HOSTS_AND_PORTS', null);

        $harness = new RedisOptInHarness;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Set REDIS_HOST or REDIS_CLUSTER_HOSTS_AND_PORTS to run Redis integration tests');

        try {
            $harness->runSetUp();
        } finally {
            $this->assertSame(0, $harness->flushRedisCalls);
        }
    }

    public function testRedisRunsWhenHostIsConfigured(): void
    {
        $this->setExternalServiceEnvironmentValue('REDIS_CLUSTER_HOSTS_AND_PORTS', null);
        $this->setExternalServiceEnvironmentValue('REDIS_HOST', '127.0.0.1');

        $harness = new RedisOptInHarness;

        $harness->runSetUp();

        $this->assertSame(1, $harness->flushRedisCalls);
    }

    public function testRedisRunsWhenClusterIsConfigured(): void
    {
        $this->setExternalServiceEnvironmentValue('REDIS_HOST', null);
        $this->setExternalServiceEnvironmentValue('REDIS_CLUSTER_HOSTS_AND_PORTS', 'redis-cluster-1:6379');

        $harness = new RedisOptInHarness;

        $harness->runSetUp();

        $this->assertSame(1, $harness->flushRedisCalls);
    }

    public function testMeilisearchSkipsBeforeInitializingClientWhenHostIsNotConfigured(): void
    {
        $this->setExternalServiceEnvironmentValue('MEILISEARCH_HOST', null);

        $harness = new MeilisearchOptInHarness;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Set MEILISEARCH_HOST to run Meilisearch integration tests');

        try {
            $harness->runSetUp();
        } finally {
            $this->assertSame(0, $harness->initializeClientCalls);
            $this->assertSame('', $harness->prefix());
        }
    }

    public function testMeilisearchAssignsDistinctPrefixesInTheSameProcess(): void
    {
        $this->setExternalServiceEnvironmentValue('MEILISEARCH_HOST', '127.0.0.1');

        $first = new MeilisearchOptInHarness;
        $second = new MeilisearchOptInHarness;
        foreach ([$first, $second] as $harness) {
            try {
                $harness->runSetUp();
                $this->fail('Meilisearch client initialization was skipped.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Meilisearch client initialization stopped.', $exception->getMessage());
            }
            $this->assertMatchesRegularExpression('/^test_\d+_[a-f0-9]{16}_$/', $harness->prefixAtClientInitialization);
        }
        $this->assertNotSame($first->prefixAtClientInitialization, $second->prefixAtClientInitialization);
    }

    public function testMeilisearchPreservesExplicitPrefixBeforeInitializingClient(): void
    {
        $this->setExternalServiceEnvironmentValue('MEILISEARCH_HOST', '127.0.0.1');

        $harness = new MeilisearchOptInHarness;
        $harness->usePrefix('custom_');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Meilisearch client initialization stopped.');

        try {
            $harness->runSetUp();
        } finally {
            $this->assertSame('custom_', $harness->prefixAtClientInitialization);
        }
    }

    public function testMeilisearchWaitAcceptsSuccessfulTasks(): void
    {
        $client = Double::for(MeilisearchClient::class)->strict();
        $query = (new TasksQuery)->setStatuses(['enqueued', 'processing'])->setReverse(true);
        $client->expects('getTasks')
            ->with($query)
            ->returns(new TasksResults([
                'results' => [['uid' => 12, 'indexUid' => 'other_users', 'status' => 'processing']],
                'next' => 17,
            ]));
        $client->expects('getTasks')
            ->with((clone $query)->setFrom(17))
            ->returns(new TasksResults([
                'results' => [['uid' => 17, 'indexUid' => 'test_users', 'status' => 'enqueued']],
            ]));
        $client->expects('waitForTask')
            ->with(17, 5000)
            ->returns(['uid' => 17, 'status' => 'succeeded']);

        $harness = new MeilisearchOptInHarness;
        $harness->usePrefix('test_');
        $harness->useClient($client);
        $harness->waitForTasks();
    }

    public function testMeilisearchWaitRejectsFailedTasks(): void
    {
        $client = Double::for(MeilisearchClient::class)->strict();
        $client->expects('getTasks')
            ->returns(new TasksResults([
                'results' => [['uid' => 17, 'indexUid' => 'test_users', 'status' => 'processing']],
            ]));
        $client->expects('waitForTask')
            ->with(17, 5000)
            ->returns([
                'uid' => 17,
                'status' => 'failed',
                'error' => ['message' => 'Document identifier is invalid.'],
            ]);

        $harness = new MeilisearchOptInHarness;
        $harness->usePrefix('test_');
        $harness->useClient($client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Document identifier is invalid.');

        $harness->waitForTasks();
    }

    public function testMeilisearchWaitPropagatesTimeouts(): void
    {
        $timeout = new TimeOutException;
        $client = Double::for(MeilisearchClient::class)->strict();
        $client->expects('getTasks')
            ->returns(new TasksResults([
                'results' => [['uid' => 17, 'indexUid' => 'test_users', 'status' => 'enqueued']],
            ]));
        $client->expects('waitForTask')
            ->with(17, 5000)
            ->throws($timeout);

        $harness = new MeilisearchOptInHarness;
        $harness->usePrefix('test_');
        $harness->useClient($client);

        $this->expectExceptionObject($timeout);

        $harness->waitForTasks();
    }

    public function testMeilisearchWaitIgnoresPendingTasksForOtherPrefixes(): void
    {
        $client = Double::for(MeilisearchClient::class)->strict();
        $client->expects('getTasks')
            ->returns(new TasksResults([
                'results' => [['uid' => 17, 'indexUid' => 'other_users', 'status' => 'enqueued']],
            ]));
        $client->expects('waitForTask')->never();

        $harness = new MeilisearchOptInHarness;
        $harness->usePrefix('test_');
        $harness->useClient($client);
        $harness->waitForTasks();
    }

    public function testMeilisearchCleanupWaitsForExactDeletionTasks(): void
    {
        $index = Double::for(Indexes::class)->strict();
        $index->allows('getUid')->returns('test_users');
        $other = Double::for(Indexes::class)->strict();
        $other->allows('getUid')->returns('other_users');

        $client = Double::for(MeilisearchClient::class)->strict();
        $client->expects('getIndexes')
            ->returns(new IndexesResults([
                'results' => [$other],
                'offset' => 0,
                'limit' => 1,
                'total' => 2,
            ]));
        $client->expects('getIndexes')
            ->with((new IndexesQuery)->setOffset(1)->setLimit(1000))
            ->returns(new IndexesResults([
                'results' => [$index],
                'offset' => 1,
                'limit' => 1,
                'total' => 2,
            ]));
        $client->expects('deleteIndex')
            ->with('test_users')
            ->returns(['taskUid' => 29]);
        $client->expects('waitForTask')
            ->with(29, 5000)
            ->returns(['uid' => 29, 'status' => 'succeeded']);

        $harness = new MeilisearchOptInHarness;
        $harness->usePrefix('test_');
        $harness->useClient($client);
        $harness->runCleanup();
    }

    public function testMeilisearchCleanupPropagatesDeletionTaskFailures(): void
    {
        $index = Double::for(Indexes::class)->strict();
        $index->allows('getUid')->returns('test_users');

        $client = Double::for(MeilisearchClient::class)->strict();
        $client->expects('getIndexes')
            ->returns(new IndexesResults([
                'results' => [$index],
                'offset' => 0,
                'limit' => 20,
                'total' => 1,
            ]));
        $client->expects('deleteIndex')
            ->with('test_users')
            ->returns(['taskUid' => 29]);
        $client->expects('waitForTask')
            ->with(29, 5000)
            ->returns([
                'uid' => 29,
                'status' => 'failed',
                'error' => ['message' => 'Index deletion failed.'],
            ]);

        $harness = new MeilisearchOptInHarness;
        $harness->usePrefix('test_');
        $harness->useClient($client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Index deletion failed.');

        $harness->runCleanup();
    }

    public function testTypesenseSkipsBeforeInitializingClientWhenHostIsNotConfigured(): void
    {
        $this->setExternalServiceEnvironmentValue('TYPESENSE_HOST', null);

        $harness = new TypesenseOptInHarness;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Set TYPESENSE_HOST to run Typesense integration tests');

        try {
            $harness->runSetUp();
        } finally {
            $this->assertSame(0, $harness->initializeClientCalls);
            $this->assertSame('', $harness->prefix());
        }
    }

    public function testTypesenseAssignsAPrefixBeforeInitializingClient(): void
    {
        $this->setExternalServiceEnvironmentValue('TYPESENSE_HOST', '127.0.0.1');

        $harness = new TypesenseOptInHarness;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Typesense client initialization stopped.');

        try {
            $harness->runSetUp();
        } finally {
            $this->assertMatchesRegularExpression('/^test_\d+_[a-f0-9]{16}_$/', $harness->prefixAtClientInitialization);
        }
    }

    public function testTypesensePreservesExplicitPrefixBeforeInitializingClient(): void
    {
        $this->setExternalServiceEnvironmentValue('TYPESENSE_HOST', '127.0.0.1');

        $harness = new TypesenseOptInHarness;
        $harness->usePrefix('custom_');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Typesense client initialization stopped.');

        try {
            $harness->runSetUp();
        } finally {
            $this->assertSame('custom_', $harness->prefixAtClientInitialization);
        }
    }

    public function testServerSkipsBeforeProbingSocketWhenHostIsNotConfigured(): void
    {
        $this->setExternalServiceEnvironmentValue('TEST_SERVER_HOST', null);

        $harness = new ServerOptInHarness;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Set TEST_SERVER_HOST to run server integration tests');

        try {
            $harness->runSetUp();
        } finally {
            $this->assertSame(0, $harness->connectionChecks);
        }
    }

    public function testServerFailsWhenConfiguredHostIsUnavailable(): void
    {
        $this->setExternalServiceEnvironmentValue('TEST_SERVER_HOST', '127.0.0.1');

        $harness = new ServerOptInHarness;
        $harness->canConnect = false;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Cannot connect to server at 127.0.0.1:19510.');

        try {
            $harness->runSetUp();
        } finally {
            $this->assertSame(1, $harness->connectionChecks);
        }
    }

    /**
     * Capture original environment values.
     */
    private function captureEnvironmentValues(): void
    {
        foreach (self::ENVIRONMENT_KEYS as $key) {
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
     * Set an environment value.
     */
    private function setExternalServiceEnvironmentValue(string $key, ?string $value): void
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

class RedisOptInHarness
{
    use InteractsWithRedis;

    public int $flushRedisCalls = 0;

    protected Container $app;

    public function __construct()
    {
        $this->app = new Container;
        $this->app->instance('config', new Repository([
            'database' => [
                'redis' => [
                    'default' => [
                        'url' => null,
                        'database' => 0,
                    ],
                ],
            ],
        ]));
    }

    /**
     * Run Redis setup.
     */
    public function runSetUp(): void
    {
        $this->setUpInteractsWithRedis();
    }

    /**
     * Flush the Redis database.
     */
    protected function flushRedis(): void
    {
        ++$this->flushRedisCalls;
    }

    /**
     * Get the current parallel testing token.
     */
    protected function parallelTestingToken(): string|false
    {
        return false;
    }

    /**
     * Override skip handling so skip behavior can be asserted.
     */
    protected function markTestSkipped(string $message = ''): never
    {
        throw new RuntimeException($message);
    }
}

class MeilisearchOptInHarness
{
    use InteractsWithMeilisearch;

    public int $initializeClientCalls = 0;

    public ?string $prefixAtClientInitialization = null;

    /**
     * Run Meilisearch setup.
     */
    public function runSetUp(): void
    {
        $this->setUpInteractsWithMeilisearch();
    }

    /**
     * Use the given Meilisearch client.
     */
    public function useClient(MeilisearchClient $client): void
    {
        $this->meilisearch = $client;
    }

    /**
     * Wait for Meilisearch tasks to complete.
     */
    public function waitForTasks(): void
    {
        $this->waitForMeilisearchTasks();
    }

    /**
     * Clean up Meilisearch indexes.
     */
    public function runCleanup(): void
    {
        $this->cleanupMeilisearchIndexes();
    }

    /**
     * Initialize the Meilisearch client.
     */
    protected function initializeMeilisearchClient(): void
    {
        ++$this->initializeClientCalls;
        $this->prefixAtClientInitialization = $this->meilisearchTestPrefix;

        throw new RuntimeException('Meilisearch client initialization stopped.');
    }

    /**
     * Use the given index prefix.
     */
    public function usePrefix(string $prefix): void
    {
        $this->meilisearchTestPrefix = $prefix;
    }

    /**
     * Get the current index prefix.
     */
    public function prefix(): string
    {
        return $this->meilisearchTestPrefix;
    }

    /**
     * Override skip handling so skip behavior can be asserted.
     */
    protected function markTestSkipped(string $message = ''): never
    {
        throw new RuntimeException($message);
    }
}

class TypesenseOptInHarness
{
    use InteractsWithTypesense;

    public int $initializeClientCalls = 0;

    public ?string $prefixAtClientInitialization = null;

    /**
     * Run Typesense setup.
     */
    public function runSetUp(): void
    {
        $this->setUpInteractsWithTypesense();
    }

    /**
     * Initialize the Typesense client.
     */
    protected function initializeTypesenseClient(): void
    {
        ++$this->initializeClientCalls;
        $this->prefixAtClientInitialization = $this->typesenseTestPrefix;

        throw new RuntimeException('Typesense client initialization stopped.');
    }

    /**
     * Use the given collection prefix.
     */
    public function usePrefix(string $prefix): void
    {
        $this->typesenseTestPrefix = $prefix;
    }

    /**
     * Get the current collection prefix.
     */
    public function prefix(): string
    {
        return $this->typesenseTestPrefix;
    }

    /**
     * Override skip handling so skip behavior can be asserted.
     */
    protected function markTestSkipped(string $message = ''): never
    {
        throw new RuntimeException($message);
    }
}

class ServerOptInHarness
{
    use InteractsWithServer;

    public bool $canConnect = true;

    public int $connectionChecks = 0;

    protected int $serverPort = 19510;

    /**
     * Run server setup.
     */
    public function runSetUp(): void
    {
        $this->setUpInteractsWithServer();
    }

    /**
     * Check if we can connect to the server.
     */
    protected function canConnectToServer(): bool
    {
        ++$this->connectionChecks;

        return $this->canConnect;
    }

    /**
     * Override skip handling so skip behavior can be asserted.
     */
    protected function markTestSkipped(string $message = ''): never
    {
        throw new RuntimeException($message);
    }

    /**
     * Override failure handling so the failure can be asserted.
     */
    protected function fail(string $message = ''): never
    {
        throw new RuntimeException($message);
    }
}
