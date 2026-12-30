<?php

declare(strict_types=1);

namespace Hypervel\Tests\Redis;

use Hypervel\Cache\ModelCacheStoreValidator;
use Hypervel\Redis\Exceptions\InvalidRedisConnectionException;
use Hypervel\Redis\RedisManager;
use Hypervel\Redis\RedisRequirements;
use Hypervel\Support\Facades\Cache;
use Hypervel\Testbench\TestCase;

use function extension_loaded;

class WithoutPhpRedisTest extends TestCase
{
    public function testOnlyRedisOperationsRequireTheExtension(): void
    {
        if (extension_loaded('redis')) {
            $this->markTestSkipped('Run in the CI step without PhpRedis.');
        }

        $store = Cache::store('array');
        $store->put('name', 'test', 30);
        $this->assertSame('test', $store->get('name'));

        $this->app->make(ModelCacheStoreValidator::class)->validate(Cache::store('redis'), 'Auth user cache');
        $redis = $this->app->make(RedisManager::class)->connection();
        $this->assertFalse($redis->isQueueing());

        foreach ([
            static fn () => $redis->ping(),
            static fn () => $redis->pipeline(static fn () => null),
            static fn () => $redis->transaction(static fn () => null),
            static fn () => $redis->subscriber(),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected Redis to require PhpRedis.');
            } catch (InvalidRedisConnectionException $exception) {
                $this->assertStringContainsString('Install and enable PhpRedis ' . RedisRequirements::MINIMUM_PHPREDIS_VERSION, $exception->getMessage());
            }
        }
    }
}
