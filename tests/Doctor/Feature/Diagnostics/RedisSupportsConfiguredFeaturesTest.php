<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Cache\TagMode;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Doctor\Diagnostics\RedisSupportsConfiguredFeatures;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Support\ActiveDrivers;
use Hypervel\Passport\PassportServiceProvider;
use Hypervel\Permission\PermissionServiceProvider;
use Hypervel\Redis\RedisManager;
use Hypervel\Redis\RedisProxy;
use Hypervel\Saloon\SaloonServiceProvider;
use Hypervel\Sanctum\SanctumServiceProvider;
use Hypervel\Support\Facades\Redis;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Tests\Doctor\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;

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
            'cache.stores.unused' => ['driver' => 'redis', 'tag_mode' => 'any', 'connection' => 'unavailable'],
            'auth.providers.users' => ['driver' => 'eloquent', 'cache' => ['enabled' => false, 'store' => 'unused']],
            'sanctum.cache' => ['enabled' => true, 'store' => 'unused'],
            'broadcasting.default' => 'null',
            'broadcasting.connections.null' => ['driver' => 'redis'],
            'reverb.enabled' => true,
            'reverb.default' => 'reverb',
            'reverb.servers.reverb.scaling.enabled' => true,
        ]);
        $this->redisInfo([]);

        $this->assertSame('skip', (new RedisSupportsConfiguredFeatures)->check()->status->value);
    }

    public function testReportsOutdatedServersForBothOrdinaryDataAndLocks(): void
    {
        config([
            'cache.default' => 'ordinary',
            'cache.stores.ordinary' => ['driver' => 'redis', 'connection' => 'data', 'lock_connection' => 'locks'],
        ]);
        $this->redisInfo(['data' => ['redis_version' => '7.1.0'], 'locks' => ['valkey_version' => '7.2.0']]);

        $result = (new RedisSupportsConfiguredFeatures)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringContainsString('data: cache.stores.ordinary.connection — Hypervel requires Redis >= 7.2.0 (installed: 7.1.0)', $result->details);
        $this->assertStringContainsString('locks: cache.stores.ordinary.lock_connection — Hypervel requires Valkey >= 8.0.0 (installed: 7.2.0)', $result->details);
    }

    public function testInvalidFeaturesDoNotHideOtherServerFailures(): void
    {
        config([
            'cache.default' => 'redis',
            'cache.stores.redis' => ['driver' => 'redis', 'tag_mode' => 'typo', 'lock_connection' => 'locks'],
            'session.driver' => 'redis',
            'session.connection' => 'default',
            'session.track_user_sessions' => 'invalid',
        ]);
        $this->redisInfo(['default' => ['redis_version' => '8.0.0'], 'locks' => ['redis_version' => '7.1.0']]);

        $result = (new RedisSupportsConfiguredFeatures)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringContainsString('cache.stores.redis.tag_mode:', $result->details);
        $this->assertStringContainsString('session.track_user_sessions:', $result->details);
        $this->assertStringContainsString('locks: cache.stores.redis.lock_connection', $result->details);
        $this->assertEquals([Link::docs('redis', 'requirements')], $result->links);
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
            'cache.stores.users' => ['driver' => 'redis', 'tag_mode' => 'any', 'connection' => 'auth', 'lock_connection' => 'locks'],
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

        $result = (new RedisSupportsConfiguredFeatures)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringStartsWith('- auth: cache tags on [users]', $result->details);
        $this->assertStringNotContainsString('locks', $result->details);

        config([
            'sanctum.cache.enabled' => false,
            'passport.cache.enabled' => false,
            'saloon.oauth_accounts.cache.enabled' => false,
        ]);
        $this->assertEqualsCanonicalizing(['limits', 'default', 'batches', 'auth', 'locks', 'permissions'], ActiveDrivers::redisConnections());
    }

    #[DataProvider('activeFeatures')]
    public function testChecksEachConnectionOnceAtItsStrictestRequirement(TagMode|string $mode, bool $trackSessions, array $servers, string $status, string|false|null $cacheConnection = 'data'): void
    {
        config([
            'cache.default' => 'stack',
            'cache.stores.stack' => ['driver' => 'stack', 'stores' => ['array', 'feature-cache']],
            'cache.stores.feature-cache' => ['driver' => 'redis', 'connection' => $cacheConnection, 'lock_connection' => 'locks', 'tag_mode' => $mode],
            'session.driver' => 'redis',
            'session.connection' => 'data',
            'session.track_user_sessions' => $trackSessions,
        ]);
        $this->redisInfo($servers + ['locks' => ['redis_version' => '7.2.0']]);

        $result = (new RedisSupportsConfiguredFeatures)->check();

        $this->assertSame($status, $result->status->value, $result->details ?? $result->summary);

        if ($cacheConnection === false) {
            $this->assertStringContainsString('Configuration value for key [cache.stores.feature-cache.connection]', $result->details);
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
            'any-tag cache' => ['any', false, ['data' => ['redis_version' => '7.4.0']], 'fail'],
            'enum any-tag cache' => [TagMode::Any, false, ['data' => ['redis_version' => '8.0.0']], 'pass'],
            'null cache connection uses default' => ['any', false, ['default' => ['redis_version' => '8.0.0'], 'data' => ['redis_version' => '7.2.0']], 'pass', null],
            'invalid cache and unsupported session' => ['any', true, ['data' => ['redis_version' => '7.4.0']], 'fail', false],
            'session tracking' => ['all', true, ['data' => ['redis_version' => '7.4.0']], 'fail'],
            'shared feature connection on Valkey' => ['any', true, ['data' => ['valkey_version' => '9.0.0', 'redis_version' => '7.2.0']], 'pass'],
            'no hash-field features' => ['all', false, ['data' => ['redis_version' => '7.2.0']], 'pass'],
        ];
    }

    public function testUnknownServerVersionCannotEstablishFeatureSupport(): void
    {
        config(['session.driver' => 'redis', 'session.connection' => null, 'session.track_user_sessions' => true]);
        $this->redisInfo(['session' => []]);

        $result = (new RedisSupportsConfiguredFeatures)->check();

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
            $redis->expects('ensureNotQueueing')->returns($redis);
            $redis->expects('withConnection')->returns($info);
            $manager->expects('connection')->with($name)->returns($redis);
        }

        Redis::swap($manager);
    }
}
