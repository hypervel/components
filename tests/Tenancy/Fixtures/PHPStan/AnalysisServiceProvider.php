<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\PHPStan;

use Hypervel\Contracts\View\Factory;
use Hypervel\Support\ServiceProvider;

use function dirname;

final class AnalysisServiceProvider extends ServiceProvider
{
    public function boot(Factory $views): void
    {
        $root = dirname(__DIR__, 4) . '/src';

        $views->addLocation($root . '/testbench/hypervel/resources/views');
        $this->loadMigrationsFrom([
            $root . '/testbench/hypervel/migrations',
            $root . '/testbench/hypervel/migrations/notifications',
            $root . '/activity-log/database/publish',
            $root . '/ai/database/migrations',
            $root . '/sanctum/database/migrations',
            $root . '/passport/database/migrations',
            $root . '/oidc/database/migrations',
            $root . '/permission/database/migrations',
            $root . '/pennant/database/migrations',
        ]);
    }
}
