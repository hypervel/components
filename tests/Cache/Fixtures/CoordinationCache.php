<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Fixtures;

use Hypervel\Cache\CacheManager;
use Hypervel\Config\Repository as Config;
use Hypervel\Container\Container;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\Repository;
use JMac\Testing\Double;

final class CoordinationCache
{
    public static function make(): CacheManager
    {
        $container = new Container;
        $container->instance('config', new Config(['cache' => [
            'default' => 'array',
            'coordination_store' => 'signals',
            'stores' => [
                'array' => ['driver' => 'array'],
                'signals' => ['driver' => 'worker-array'],
            ],
        ]]));

        return new CacheManager($container);
    }

    public static function using(Repository $repository): CacheManager
    {
        $manager = Double::for(CacheManager::class)->strict();
        $manager->allows('coordinationStore')->returns($repository);

        return $manager;
    }

    public static function withLock(Lock $lock): CacheManager
    {
        $repository = Double::for(Repository::class)->strict();
        $repository->allows('lock')->returns($lock);

        return self::using($repository);
    }
}
