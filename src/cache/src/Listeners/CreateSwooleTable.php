<?php

declare(strict_types=1);

namespace Hypervel\Cache\Listeners;

use Hypervel\Cache\CacheManager;
use Hypervel\Cache\SwooleTableManager;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Core\Events\BeforeServerStart;

final readonly class CreateSwooleTable extends BaseListener
{
    public function __construct(CacheManager $cache, Repository $config, private SwooleTableManager $tables)
    {
        parent::__construct($cache, $config);
    }

    /**
     * Create Swoole tables for all configured Swoole cache stores.
     */
    public function handle(BeforeServerStart $event): void
    {
        foreach ($this->swooleStores() as $config) {
            $this->tables->get($config['table']);
        }

        $this->tables->seal();
    }
}
