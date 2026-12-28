<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Cache\TagMode;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Doctor\Diagnostics\RedisSupportsConfiguredFeatures;
use Hypervel\Redis\RedisManager;
use Hypervel\Redis\RedisProxy;
use Hypervel\Redis\RedisRequirements;
use Hypervel\Support\Facades\Redis;
use Hypervel\Tests\Doctor\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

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
        ]);
    }

    public function testInactiveRedisFeaturesDoNotRequireAConnection(): void
    {
        config(['cache.stores.unused' => ['driver' => 'redis', 'tag_mode' => 'any', 'connection' => 'unavailable']]);
        $this->redisInfo([]);

        $this->assertSame('skip', (new RedisSupportsConfiguredFeatures)->check()->status->value);
    }

    #[RequiresPhpExtension('redis', '>=' . RedisRequirements::MINIMUM_PHPREDIS_VERSION)]
    public function testOrdinaryRedisOnlyRequiresTheBaseClientWithoutServerInfo(): void
    {
        config([
            'cache.default' => 'ordinary',
            'cache.stores.ordinary' => ['driver' => 'redis', 'connection' => 'unavailable', 'lock_connection' => 'locks'],
        ]);
        $this->redisInfo([]);

        $this->assertSame('pass', (new RedisSupportsConfiguredFeatures)->check()->status->value);
    }

    #[RequiresPhpExtension('redis', '>=' . RedisRequirements::HASH_FIELD_EXPIRATION_PHPREDIS_VERSION)]
    #[DataProvider('activeFeatures')]
    public function testOnlyChecksServersForActiveHashFieldFeatures(TagMode|string $mode, bool $secondCache, array $servers, string $status, string|false $cacheConnection = 'data'): void
    {
        config([
            'cache.default' => 'stack',
            'cache.stores.stack' => ['driver' => 'stack', 'stores' => ['array', 'feature-cache', 'secondary']],
            'cache.stores.feature-cache' => ['driver' => 'redis', 'connection' => $cacheConnection, 'lock_connection' => 'locks', 'tag_mode' => $mode],
            'session.driver' => 'redis',
            'session.connection' => 'data',
            'cache.stores.secondary' => $secondCache
                ? ['driver' => 'redis', 'connection' => 'data', 'tag_mode' => 'any']
                : ['driver' => 'array'],
        ]);
        $this->redisInfo($servers);

        $result = (new RedisSupportsConfiguredFeatures)->check();

        $this->assertSame($status, $result->status->value, $result->details ?? $result->summary);

        if ($cacheConnection === false) {
            $this->assertStringContainsString('Configuration value for key [cache.stores.feature-cache.connection]', $result->details);
        }

        if ($status === 'fail') {
            $this->assertStringContainsString('data', $result->details);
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
            'empty cache connection uses default' => ['any', false, ['default' => ['redis_version' => '8.0.0']], 'pass', ''],
            'invalid cache and unsupported cache' => ['any', true, ['data' => ['redis_version' => '7.4.0']], 'fail', false],
            'shared feature connection on Valkey' => ['any', true, ['data' => ['valkey_version' => '9.0.0', 'redis_version' => '7.2.0']], 'pass'],
            'no hash-field features' => ['all', false, [], 'pass'],
        ];
    }

    #[RequiresPhpExtension('redis', '<' . RedisRequirements::HASH_FIELD_EXPIRATION_PHPREDIS_VERSION)]
    public function testUnsupportedClientFailsBeforeReadingServerInfo(): void
    {
        config([
            'cache.default' => 'features',
            'cache.stores.features' => ['driver' => 'redis', 'tag_mode' => 'any', 'connection' => 'unavailable'],
        ]);
        $this->redisInfo([]);

        $result = (new RedisSupportsConfiguredFeatures)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringContainsString('phpredis >=', $result->details);
    }

    #[RequiresPhpExtension('redis', '>=' . RedisRequirements::HASH_FIELD_EXPIRATION_PHPREDIS_VERSION)]
    public function testUnknownServerVersionCannotEstablishFeatureSupport(): void
    {
        config([
            'cache.default' => 'features',
            'cache.stores.features' => ['driver' => 'redis', 'connection' => 'data', 'tag_mode' => 'any'],
        ]);
        $this->redisInfo(['data' => []]);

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
