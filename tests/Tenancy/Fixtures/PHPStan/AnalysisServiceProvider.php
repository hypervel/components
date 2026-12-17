<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\Fixtures\PHPStan;

use Hypervel\Support\ServiceProvider;

use function dirname;
use function Hypervel\Testbench\default_migration_path;

class AnalysisServiceProvider extends ServiceProvider
{
    /**
     * Load the optional tenant schemas for static analysis.
     */
    public function boot(): void
    {
        $root = dirname(__DIR__, 4) . '/src';
        $database = $root . '/tenancy/database';

        $this->loadMigrationsFrom([
            default_migration_path('notifications'),
            $root . '/ai/database/migrations',
            $root . '/sanctum/database/migrations',
            $database . '/publish',
            $root . '/passport/database/migrations',
            $root . '/oidc/database/migrations',
            $root . '/permission/database/migrations',
            $root . '/pennant/database/migrations',
        ]);
    }
}
