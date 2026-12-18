<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Unit;

use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Redis\Factory;
use Hypervel\Horizon\Repositories\RedisJobRepository;
use Hypervel\Support\Collection;
use Hypervel\Tests\Horizon\UnitTestCase;
use JMac\Testing\Double;

class RedisJobRepositoryTest extends UnitTestCase
{
    public function testEmptyJobBatchesDoNotOpenARedisConnection(): void
    {
        $container = new Container;
        $container->instance('config', new ConfigRepository);
        Container::setInstance($container);

        $redis = Double::for(Factory::class)->strict();
        $redis->expects('connection')->never();

        $repository = new RedisJobRepository($redis);
        $repository->migrated('redis', 'default', new Collection);
        $repository->deleteMonitored([]);
    }
}
