<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\Contracts\Foundation\Application;

class NonDefaultConnectionTest extends ConnectionTest
{
    /**
     * Exercise the same native operations beside the default transactional database.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('database.default', 'testing');
        $this->configureClickHouse($app);
    }
}
