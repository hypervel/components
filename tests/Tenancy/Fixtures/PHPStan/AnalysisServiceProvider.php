<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\PHPStan;

use Hypervel\Support\ServiceProvider;

use function dirname;

class AnalysisServiceProvider extends ServiceProvider
{
    /**
     * Load the optional tenant schemas for static analysis.
     */
    public function boot(): void
    {
        $root = dirname(__DIR__, 4) . '/src';

        $this->loadMigrationsFrom([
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
