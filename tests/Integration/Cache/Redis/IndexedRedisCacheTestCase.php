<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Cache\Redis;

use Hypervel\Contracts\Foundation\Application;

abstract class IndexedRedisCacheTestCase extends RedisCacheIntegrationTestCase
{
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $app->make('config')->set('cache.stores.redis.tags', true);
    }

    protected function setUpInCoroutine(): void
    {
        $this->skipIfHashFieldExpirationUnsupported();
    }
}
