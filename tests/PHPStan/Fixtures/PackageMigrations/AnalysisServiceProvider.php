<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\PackageMigrations;

use Hypervel\Support\ServiceProvider;

use function dirname;
use function Hypervel\Testbench\default_migration_path;

class AnalysisServiceProvider extends ServiceProvider
{
    /**
     * Load the optional package migrations for static analysis.
     */
    public function boot(): void
    {
        $root = dirname(__DIR__, 4) . '/src';

        $this->loadMigrationsFrom([
            default_migration_path('notifications'),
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
