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
use InvalidArgumentException;
use LogicException;

class CreateSwooleTableTest extends TestCase
{
    use InteractsWithSwooleTables;

    public function testInitializesAndSealsTablesAcrossRepeatedServerStartEvents(): void
    {
        $config = new Repository([
            'cache' => [
                'stores' => [
                    'tenant' => null,
                    'invalid' => false,
                    'swoole' => [
                        'driver' => 'swoole',
                        'table' => 'shared.table',
                    ],
                ],
                'swoole_tables' => [
                    'shared.table' => [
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
        $state = $tables->get('shared.table');
        $this->trackSwooleTable($state->table());
        $listener->handle(new BeforeServerStart('https'));

        $this->assertSame($state, $tables->get('shared.table'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Swoole cache table [late] was not initialized before the server fork.');

        $tables->get('late');
    }

    public function testMalformedTableConfigurationIdentifiesTheLiteralTableName(): void
    {
        $container = new Container;
        $container->instance('config', new Repository(['cache' => ['swoole_tables' => ['shared.table' => false]]]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cache.swoole_tables.shared.table');

        (new SwooleTableManager($container))->ensureAvailable('shared.table');
    }

    public function testCustomSwooleCreatorNeedsNoBuiltInTable(): void
    {
        $config = new Repository(['cache' => ['stores' => ['custom' => ['driver' => 'swoole']]]]);
        $container = new Container;
        $manager = new CacheManager($container);
        $manager->extend('swoole', static fn () => throw new LogicException('Unexpected store construction.'));
        $tables = new SwooleTableManager($container);

        (new CreateSwooleTable($manager, $config, $tables))->handle(new BeforeServerStart('http'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Swoole cache table [custom] was not initialized before the server fork.');
        $tables->get('custom');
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
