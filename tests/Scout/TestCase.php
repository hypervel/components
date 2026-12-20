<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Testbench\TestCase as BaseTestCase;

/**
 * Base test case for Scout feature tests.
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected bool $migrateRefresh = true;

    /**
     * Get the package providers.
     */
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [
            ScoutServiceProvider::class,
        ];
    }

    /**
     * Define the test environment.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')
            ->set('scout', [
                'driver' => 'collection',
                'prefix' => '',
                'queue' => [
                    'enabled' => false,
                    'connection' => null,
                    'queue' => null,
                ],
                'after_commit' => false,
                'soft_delete' => false,
                'chunk' => [
                    'searchable' => 500,
                    'unsearchable' => 500,
                ],
                'command_concurrency' => 100,
            ]);
    }

    /**
     * Get the migration options.
     */
    protected function migrateFreshUsing(): array
    {
        return [
            '--seed' => $this->shouldSeed(),
            '--database' => $this->getRefreshConnection(),
            '--realpath' => true,
            '--path' => [
                __DIR__ . '/Fixtures/migrations',
            ],
        ];
    }
}
