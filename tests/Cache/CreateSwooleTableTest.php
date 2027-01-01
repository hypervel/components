<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Listeners\CreateSwooleTable;
use Hypervel\Cache\SwooleTableManager;
use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Core\Events\BeforeServerStart;
use Hypervel\Foundation\Testing\Concerns\InteractsWithSwooleTables;
use Hypervel\Tests\TestCase;
use LogicException;

class CreateSwooleTableTest extends TestCase
{
    use InteractsWithSwooleTables;

    public function testInitializesAndSealsTablesAcrossRepeatedServerStartEvents(): void
    {
        $config = new Repository([
            'cache' => [
                'stores' => [
                    'swoole' => [
                        'driver' => 'swoole',
                        'table' => 'shared',
                    ],
                ],
                'swoole_tables' => [
                    'shared' => [
                        'rows' => 64,
                        'bytes' => 1024,
                        'conflict_proportion' => 0.2,
                    ],
                ],
            ],
        ]);
        $container = new Container;
        $tables = new SwooleTableManager($container);
        $container->instance('config', $config);
        $listener = new CreateSwooleTable(new CacheManager($container), $config, $tables);

        $listener->handle(new BeforeServerStart('http'));
        $state = $tables->get('shared');
        $this->trackSwooleTable($state->table());
        $listener->handle(new BeforeServerStart('https'));

        $this->assertSame($state, $tables->get('shared'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Swoole cache table [late] was not initialized before the server fork.');

        $tables->get('late');
    }

    public function testCustomSwooleDriverDoesNotRequireABuiltInTable(): void
    {
        $config = new Repository(['cache' => ['stores' => ['fast' => ['driver' => 'swoole']]]]);
        $container = new Container;
        $cache = new CacheManager($container);
        $cache->extend('swoole', static fn () => self::fail('Discovery must not instantiate a custom store.'));
        $tables = new SwooleTableManager($container);
        (new CreateSwooleTable($cache, $config, $tables))->handle(new BeforeServerStart('http'));

        $this->expectException(LogicException::class);
        $tables->get('late');
    }

    public function testSealsTheManagerWhenNoSwooleStoresAreConfigured(): void
    {
        $config = new Repository([
            'cache' => [
                'stores' => [],
            ],
        ]);
        $container = new Container;
        $tables = new SwooleTableManager($container);
        $container->instance('config', $config);
        (new CreateSwooleTable(new CacheManager($container), $config, $tables))->handle(new BeforeServerStart('http'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Swoole cache table [late] was not initialized before the server fork.');

        $tables->get('late');
    }
}
