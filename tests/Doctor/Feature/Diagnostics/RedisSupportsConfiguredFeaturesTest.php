<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Ai\AiServiceProvider;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Doctor\Diagnostics\RedisSupportsConfiguredFeatures;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Support\RedisConnections;
use Hypervel\Jwt\JwtServiceProvider;
use Hypervel\Passport\PassportServiceProvider;
use Hypervel\Pennant\PennantServiceProvider;
use Hypervel\Permission\PermissionServiceProvider;
use Hypervel\Queue\QueueRoutes;
use Hypervel\Redis\RedisManager;
use Hypervel\Redis\RedisProxy;
use Hypervel\Reverb\Webhooks\Jobs\WebhookDeliveryJob;
use Hypervel\Saloon\SaloonServiceProvider;
use Hypervel\Sanctum\SanctumServiceProvider;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Support\Facades\Queue;
use Hypervel\Support\Facades\Redis;
use Hypervel\Telescope\TelescopeServiceProvider;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Tests\Doctor\TestCase;
use Hypervel\Tests\Redis\Fixtures\PhpRedisClusterConnectionStub;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RedisCluster;

use function array_fill_keys;

class RedisSupportsConfiguredFeaturesTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Keep Redis inactive unless the test selects it.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set([
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'session.driver' => 'file',
            'session.track_user_sessions' => false,
        ]);
    }

    public function testInactiveRedisFeaturesDoNotRequireAConnection(): void
    {
        config([
            'cache.stores.unused' => ['driver' => 'redis', 'tags' => false, 'connection' => 'unavailable', 'replica_connection' => 'unused'],
            'auth.providers.users' => ['driver' => 'eloquent', 'cache' => ['enabled' => false, 'store' => 'unused']],
            'sanctum.cache' => ['enabled' => true, 'store' => 'unused'],
            'broadcasting.default' => 'null',
            'broadcasting.connections.null' => ['driver' => 'redis'],
            'reverb.enabled' => true,
            'reverb.default' => 'reverb',
            'reverb.servers.reverb.scaling.enabled' => true,
        ]);
        $this->redisInfo([]);

        $this->assertSame('skip', $this->app->makeTransient(RedisSupportsConfiguredFeatures::class)->check()->status->value);
    }

    public function testReportsOutdatedServersForBothOrdinaryDataAndLocks(): void
    {
        config([
            'cache.default' => 'ordinary',
            'cache.stores.ordinary' => ['driver' => 'redis', 'connection' => 'data', 'lock_connection' => 'locks'],
        ]);
        $this->redisInfo(['data' => ['redis_version' => '7.1.0'], 'locks' => ['valkey_version' => '7.2.0']]);

        $result = $this->app->makeTransient(RedisSupportsConfiguredFeatures::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringContainsString('data: cache.stores.ordinary.connection — Hypervel requires Redis >= 7.2.0 (installed: 7.1.0)', $result->details);
        $this->assertStringContainsString('locks: cache.stores.ordinary.lock_connection — Hypervel requires Valkey >= 8.0.0 (installed: 7.2.0)', $result->details);
    }

    public function testSessionLocksOnlyRequireTheLockServerAtTheBottomOfAStack(): void
    {
        config([
            'session.driver' => 'redis',
            'session.connection' => null,
            'session.block_store' => 'redis',
            'cache.stores.redis' => ['driver' => 'redis', 'connection' => 'cache', 'lock_connection' => 'session', 'replica_connection' => 'reader'],
        ]);
        $this->redisInfo(['session' => ['redis_version' => '7.2.0']]);
        $this->assertSame('pass', $this->app->makeTransient(RedisSupportsConfiguredFeatures::class)->check()->status->value);

        config(['cache.default' => 'redis']);
        $this->assertEqualsCanonicalizing(['cache', 'reader', 'session'], $this->app->make(RedisConnections::class)->names());

        config([
            'cache.default' => 'array',
            'session.driver' => 'file',
            'session.block_store' => 'stack',
            'cache.stores.stack' => ['driver' => 'stack', 'stores' => ['redis', 'database' => ['ttl' => 60]]],
        ]);
        $this->assertSame([], $this->app->make(RedisConnections::class)->names());
    }

    protected function useUnrestrictedCacheClasses(Application $app): void
    {
        $app->make('config')->set([
            'cache.serializable_classes' => true,
            'queue.connections.sqs' => ['driver' => 'sqs', 'credential_cache' => ['enabled' => 'invalid']],
        ]);
    }

    #[DefineEnvironment('useUnrestrictedCacheClasses')]
    public function testInvalidFeaturesDoNotHideOtherServerFailures(): void
    {
        config([
            'queue.default' => 'sqs',
            'cache.default' => 'redis',
            'cache.stores.redis' => ['driver' => 'redis', 'tag_mode' => 'typo', 'lock_connection' => 'locks'],
            'session.driver' => 'redis',
            'session.connection' => 'default',
            'session.track_user_sessions' => 'invalid',
        ]);
        $this->redisInfo(['default' => ['redis_version' => '8.0.0'], 'locks' => ['redis_version' => '7.1.0']]);

        $result = $this->app->makeTransient(RedisSupportsConfiguredFeatures::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringContainsString('cache.stores.redis: Replace tag_mode', $result->details);
        $this->assertStringContainsString('queue.connections.sqs: credential_cache.enabled must be a boolean.', $result->details);
        $this->assertStringContainsString('session.track_user_sessions:', $result->details);
        $this->assertStringContainsString('locks: cache.stores.redis.lock_connection', $result->details);
        $this->assertEquals([Link::docs('redis', 'requirements')], $result->links);
    }

    #[TestWith([null, 'cache.stores:'])]
    #[TestWith([['catalog' => ['driver' => 'stack', 'stores' => [false]]], 'cache.stores.catalog:'])]
    public function testMalformedStoreListsDoNotHideSessionServerFailures(?array $stores, string $setting): void
    {
        config([
            'cache.default' => 'catalog',
            'cache.stores' => $stores,
            'queue.default' => 'jobs',
            'queue.connections.jobs' => ['driver' => 'failover', 'connections' => [false]],
            'session.driver' => 'redis',
            'session.connection' => 'data',
        ]);
        $this->redisInfo(['data' => ['redis_version' => '7.1.0']]);

        $result = $this->app->make(RedisSupportsConfiguredFeatures::class)->check();
        $this->assertStringContainsString($setting, $result->details);
        $this->assertStringContainsString('queue.connections.jobs:', $result->details);
        $this->assertStringContainsString('data: session.connection', $result->details);
    }

    public function testCircularDefinitionsDoNotHideIndependentServerFailures(): void
    {
        config([
            'queue.default' => 'jobs',
            'queue.connections.jobs' => ['driver' => 'failover', 'connections' => ['jobs']],
            'cache.coordination_store' => 'schedule',
            'cache.stores.schedule' => ['driver' => 'stack', 'stores' => ['schedule', 'redis']],
            'session.block_store' => 'blocking',
            'cache.stores.blocking' => ['driver' => 'stack', 'stores' => []],
            'cache.default' => 'redis',
            'cache.stores.redis' => ['driver' => 'redis', 'connection' => 'data'],
        ]);
        $this->redisInfo(['data' => ['redis_version' => '7.1.0']]);

        $result = $this->app->makeTransient(RedisSupportsConfiguredFeatures::class)->check();

        $this->assertStringContainsString('queue.connections.jobs: Circular queue connection definition', $result->details);
        $this->assertStringContainsString('cache.stores.schedule: Circular cache store definition', $result->details);
        $this->assertStringContainsString('cache.stores.blocking: Cache stack [blocking] requires at least one store layer.', $result->details);
        $this->assertStringContainsString('data: cache.stores.redis.connection', $result->details);
    }

    protected function registerCredentialProviders(Application $app): void
    {
        $app->register(SanctumServiceProvider::class);
        $app->register(PassportServiceProvider::class);
        $app->register(PermissionServiceProvider::class);
        $app->register(SaloonServiceProvider::class);
    }

    #[DefineEnvironment('registerCredentialProviders')]
    public function testIncludesSelectedDriversAndEnabledCredentialCaches(): void
    {
        config([
            'rate-limiter.default' => 'redis',
            'rate-limiter.stores.redis' => ['driver' => 'redis', 'connection' => 'limits'],
            'broadcasting.default' => 'events',
            'broadcasting.connections.events' => ['driver' => 'redis'],
            'queue.batching.driver' => 'redis',
            'queue.batching.redis_connection' => 'batches',
            'auth.providers.users.cache' => ['enabled' => true, 'store' => 'users'],
            'cache.stores.users' => ['driver' => 'redis', 'tags' => true, 'connection' => 'auth', 'lock_connection' => 'locks'],
            'sanctum.cache' => ['enabled' => true, 'store' => 'tokens'],
            'passport.cache' => ['enabled' => true, 'store' => 'clients'],
            'saloon.oauth_accounts.cache' => ['enabled' => true, 'store' => 'accounts'],
            'permission.cache.store' => 'default',
            'cache.stores.default' => ['driver' => 'redis', 'connection' => 'permissions'],
            'cache.stores.tokens' => ['driver' => 'redis', 'connection' => 'tokens'],
            'cache.stores.clients' => ['driver' => 'redis', 'connection' => 'clients'],
            'cache.stores.accounts' => ['driver' => 'redis', 'connection' => 'accounts'],
        ]);
        $this->redisInfo(array_fill_keys(['limits', 'default', 'batches', 'auth', 'locks', 'tokens', 'clients', 'accounts', 'permissions'], ['redis_version' => '7.2.0']));

        $result = $this->app->makeTransient(RedisSupportsConfiguredFeatures::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringStartsWith('- auth: cache tags on [users]', $result->details);
        $this->assertStringNotContainsString('locks', $result->details);

        config([
            'sanctum.cache.enabled' => false,
            'passport.cache.enabled' => false,
            'saloon.oauth_accounts.cache.enabled' => false,
            'passport.replay.store' => 'replay',
            'cache.stores.replay' => ['driver' => 'redis', 'connection' => 'proofs'],
        ]);
        $this->assertEqualsCanonicalizing(['limits', 'default', 'batches', 'auth', 'locks', 'permissions', 'clients', 'proofs', 'accounts'], $this->app->make(RedisConnections::class)->names());

        config([
            'saloon.oauth_accounts.lock_store' => 'renewal',
            'cache.stores.renewal' => ['driver' => 'redis', 'connection' => 'renewal'],
        ]);
        $this->assertEqualsCanonicalizing(['limits', 'default', 'batches', 'auth', 'locks', 'permissions', 'clients', 'proofs', 'renewal'], $this->app->make(RedisConnections::class)->names());
    }

    protected function registerPackageDrivers(Application $app): void
    {
        $app->make('config')->set('telescope.enabled', false);
        $app->register(PennantServiceProvider::class);
        $app->register(TelescopeServiceProvider::class);
        $app->register(ScoutServiceProvider::class);
        $app->register(AiServiceProvider::class);
        $app->register(JwtServiceProvider::class);
    }

    #[DefineEnvironment('registerPackageDrivers')]
    public function testPackageStoresAndQueuesFollowTheirFeatureSwitches(): void
    {
        config([
            'scout.queue' => ['enabled' => false, 'connection' => 'indexing'],
            'telescope.queue.connection' => 'monitoring',
            'queue.connections.indexing' => ['driver' => 'redis', 'connection' => 'search'],
            'queue.connections.monitoring' => ['driver' => 'redis', 'connection' => 'monitor'],
            'jwt.blacklist_enabled' => false,
            'jwt.blacklist_store' => 'revocations',
            'ai.caching.embeddings' => ['cache' => false, 'store' => 'embeddings'],
            'cache.stores.revocations' => ['driver' => 'redis', 'connection' => 'jwt'],
            'cache.stores.embeddings' => ['driver' => 'redis', 'connection' => 'ai'],
        ]);
        $this->assertSame([], $this->app->make(RedisConnections::class)->names());

        config([
            'scout.queue.enabled' => true,
            'telescope.enabled' => true,
            'jwt.blacklist_enabled' => true,
            'ai.caching.embeddings.cache' => true,
        ]);
        $this->assertEqualsCanonicalizing(['search', 'monitor', 'jwt', 'ai'], $this->app->make(RedisConnections::class)->names());
    }

    public function testFollowsActiveSqsStoresThroughFailoverAndSkipsBypassedCredentials(): void
    {
        config([
            'queue.default' => 'jobs',
            'queue.connections.jobs' => ['driver' => 'failover', 'connections' => ['sync', 'sqs']],
            'queue.connections.sqs' => [
                'driver' => 'sqs',
                'credential_cache' => ['enabled' => true, 'store' => 'credentials', 'fallback_store' => 'fallback'],
                'overflow' => ['enabled' => true, 'store' => 'overflow'],
            ],
            'cache.stores.credentials' => ['driver' => 'redis', 'connection' => 'primary'],
            'cache.stores.fallback' => ['driver' => 'redis', 'connection' => 'secondary'],
            'cache.stores.overflow' => ['driver' => 'redis', 'connection' => 'payloads'],
        ]);
        $this->assertEqualsCanonicalizing(['primary', 'secondary', 'payloads'], $this->app->make(RedisConnections::class)->names());

        config(['queue.connections.sqs.credentials' => ['key' => 'static', 'secret' => 'secret']]);
        $this->assertSame(['payloads'], $this->app->make(RedisConnections::class)->names());
    }

    public function testRegisteredJobRoutesAndQueueForwardsSelectTheirOwnConnections(): void
    {
        config([
            'queue.connections.delivery' => ['driver' => 'redis', 'connection' => 'outgoing'],
            'queue.connections.index' => ['driver' => 'failover', 'connections' => ['index-primary', 'database']],
            'queue.connections.index-primary' => ['driver' => 'redis', 'connection' => 'search'],
        ]);
        $this->app->instance('queue.routes', new QueueRoutes);
        Queue::route(WebhookDeliveryJob::class, connection: 'delivery');
        Queue::forward('indexing', connection: 'index');

        $this->assertEqualsCanonicalizing(['outgoing', 'search'], $this->app->make(RedisConnections::class)->names());
    }

    #[DefineEnvironment('registerPackageDrivers')]
    public function testPennantDiscoversOnlyActiveCacheProfilesIncludingInvalidationTargets(): void
    {
        config([
            'pennant.default' => 'array',
            'pennant.stores.database.partitioned' => 'invalid',
            'pennant.stores.database.cache' => ['store' => 'flags'],
            'pennant.stores.alias' => ['driver' => 'database', 'table' => 'features', 'cache' => ['store' => 'shared']],
            'pennant.stores.unused' => ['driver' => 'database', 'table' => 'other', 'cache' => ['store' => 'unused']],
        ]);
        foreach (['flags', 'shared', 'unused'] as $store) {
            config(["cache.stores.{$store}" => ['driver' => 'redis', 'connection' => $store]]);
        }
        $this->assertSame([], $this->app->make(RedisConnections::class)->names());

        config(['pennant.default' => 'database', 'pennant.stores.database.partitioned' => true]);
        $this->assertEqualsCanonicalizing(['flags', 'shared'], $this->app->make(RedisConnections::class)->names());
    }

    #[DefineEnvironment('registerPackageDrivers')]
    public function testInvalidPennantCacheDoesNotHideIndependentRedisFailures(): void
    {
        config([
            'pennant.default' => 'database',
            'pennant.stores.database.cache' => ['ttl' => 60],
            'cache.default' => 'redis',
            'cache.stores.redis' => ['driver' => 'redis', 'connection' => 'data'],
        ]);
        $this->redisInfo(['data' => ['redis_version' => '7.1.0']]);

        $result = $this->app->makeTransient(RedisSupportsConfiguredFeatures::class)->check();

        $this->assertStringContainsString('Pennant store [database]', $result->details);
        $this->assertStringContainsString('data: cache.stores.redis.connection', $result->details);
    }

    public function testFollowsDottedCoordinationDataAndLocksAndOtherConfiguredCaches(): void
    {
        config([
            'cache.coordination_store' => 'shared.signals',
            'cache.stores' => [
                'shared.signals' => ['driver' => 'redis', 'connection' => 'signals', 'lock_connection' => 'locks'],
            ],
            'session.block_store' => 'blocking',
            'auth.passwords.users' => ['driver' => 'cache', 'store' => 'resets'],
            'cache.pruning.stale_tags' => ['enabled' => true, 'stores' => ['pruning']],
        ]);
        foreach (['blocking', 'resets', 'pruning'] as $store) {
            config(["cache.stores.{$store}" => ['driver' => 'redis', 'connection' => $store]]);
        }

        $this->assertEqualsCanonicalizing(['signals', 'locks', 'blocking', 'resets', 'pruning'], $this->app->make(RedisConnections::class)->names());
    }

    #[DataProvider('activeFeatures')]
    public function testChecksEachConnectionOnceAtItsStrictestRequirement(bool $indexed, bool $trackSessions, array $servers, string $status, string|false|null $cacheConnection = 'data'): void
    {
        config([
            'cache.default' => 'stack',
            'cache.stores.stack' => ['driver' => 'stack', 'stores' => ['array', 'feature-cache']],
            'cache.stores.feature-cache' => ['driver' => 'redis', 'connection' => $cacheConnection, 'lock_connection' => 'locks', 'tags' => $indexed],
            'session.driver' => 'redis',
            'session.connection' => 'data',
            'session.track_user_sessions' => $trackSessions,
        ]);
        $this->redisInfo($servers + ['locks' => ['redis_version' => '7.2.0']]);

        $result = $this->app->makeTransient(RedisSupportsConfiguredFeatures::class)->check();

        $this->assertSame($status, $result->status->value, $result->details ?? $result->summary);

        if ($cacheConnection === false) {
            $this->assertStringContainsString('The Redis connection [cache.stores.feature-cache.connection] must be a non-empty string.', $result->details);
        }

        if ($status === 'fail') {
            $this->assertStringContainsString($trackSessions ? 'data: user session tracking' : 'data: cache tags on [feature-cache]', $result->details);
            $this->assertStringContainsString('Hash field expiration requires', $result->details);
        }
    }

    /**
     * Provide feature selections with supported and unsupported servers.
     */
    public static function activeFeatures(): array
    {
        return [
            'indexed cache' => [true, false, ['data' => ['redis_version' => '7.4.0']], 'fail'],
            'indexed cache on Redis 8' => [true, false, ['data' => ['redis_version' => '8.0.0', 'maxmemory' => 0]], 'pass'],
            'null cache connection uses default' => [true, false, ['default' => ['redis_version' => '8.0.0', 'maxmemory' => '0'], 'data' => ['redis_version' => '7.2.0']], 'pass', null],
            'invalid cache and unsupported session' => [true, true, ['data' => ['redis_version' => '7.4.0']], 'fail', false],
            'session tracking' => [false, true, ['data' => ['redis_version' => '7.4.0']], 'fail'],
            'shared feature connection on Valkey' => [true, true, ['data' => ['valkey_version' => '9.0.0', 'redis_version' => '7.2.0', 'maxmemory' => 4096, 'maxmemory_policy' => 'volatile-lru']], 'pass'],
            'no hash-field features' => [false, false, ['data' => ['redis_version' => '7.2.0']], 'pass'],
        ];
    }

    public function testIndexedClusterDetectsUnsafeEvictionOnAnotherShard(): void
    {
        config(['cache.stores.catalog' => ['driver' => 'redis', 'connection' => 'data', 'tags' => true]]);
        $client = Double::for(RedisCluster::class)->strict();
        $client->allows('_masters')->returns([['first', 7000], ['second', 7001]]);
        $client->allows('getMode')->returns(\Redis::ATOMIC);
        $client->allows('clearLastError')->returns(true);
        $client->allows('getLastError')->returns(null);
        $client->allows('info')->resolves(static fn (array $node): array => [
            'redis_version' => '8.0.0',
            'maxmemory' => 4096,
            'maxmemory_policy' => $node[0] === 'first' ? 'noeviction' : 'allkeys-lru',
        ]);
        $connection = (new PhpRedisClusterConnectionStub)->setActiveConnection($client)->shouldTransform(true);
        $redis = Double::for(RedisProxy::class)->strict();
        $redis->allows('ensurePrimaryReads');
        $redis->allows('ensureNotQueueing');
        $redis->allows('isCluster')->returns(true);
        $redis->allows('keyPrefix')->returns('');
        $redis->expects('withConnection')->resolves(static fn (callable $callback) => $callback($connection));
        $manager = Double::for(RedisManager::class)->strict();
        $manager->expects('connection')->with('data')->returns($redis);
        Redis::swap($manager);

        $result = $this->app->make(RedisSupportsConfiguredFeatures::class)->check();

        $this->assertSame('fail', $result->status->value, $result->details ?? $result->summary);
        $this->assertStringContainsString('second:7001: Policy [allkeys-lru]', $result->details);
    }

    public function testNamedIndexedStoreChecksMemoryAndReplicaRequirementsWithoutRaisingTheReaderMinimum(): void
    {
        config([
            'database.redis' => [
                'options' => [],
                'data' => ['host' => 'writer', 'port' => 6379],
                'reader' => ['host' => 'replica', 'port' => 6379],
            ],
            'cache.stores' => [
                'catalog.eu' => ['driver' => 'redis', 'connection' => 'data', 'tags' => true, 'replica_connection' => 'reader'],
                'catalog' => ['driver' => 'array', 'eu' => ['driver' => 'redis', 'connection' => 'wrong']],
            ],
        ]);
        $this->redisInfo([
            'data' => ['redis_version' => '8.0.0', 'maxmemory' => 4096, 'maxmemory_policy' => 'allkeys-lru'],
            'reader' => ['redis_version' => '7.2.0'],
        ]);

        $result = $this->app->make(RedisSupportsConfiguredFeatures::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringContainsString('cache tags on [catalog.eu] — Policy [allkeys-lru]', $result->details);
        $this->assertStringNotContainsString('reader', $result->details);
    }

    public function testUnknownServerVersionCannotEstablishFeatureSupport(): void
    {
        config(['session.driver' => 'redis', 'session.connection' => null, 'session.track_user_sessions' => true]);
        $this->redisInfo(['session' => []]);

        $result = $this->app->makeTransient(RedisSupportsConfiguredFeatures::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringContainsString('Could not determine Redis/Valkey version', $result->details);
    }

    /**
     * Provide server information only for connections that may require it.
     */
    private function redisInfo(array $servers): void
    {
        $manager = Double::for(RedisManager::class)->strict();
        foreach ($servers as $name => $info) {
            $redis = Double::for(RedisProxy::class)->strict();
            $redis->allows('ensurePrimaryReads');
            $redis->allows('isCluster')->returns(false);
            $redis->expects('ensureNotQueueing')->returns($redis);
            $redis->expects('withConnection')->returns($info);
            $manager->expects('connection')->with($name)->returns($redis);
        }

        Redis::swap($manager);
    }
}
