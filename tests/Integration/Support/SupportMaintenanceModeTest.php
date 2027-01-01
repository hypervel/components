<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Support\SupportMaintenanceModeTest;

use Hypervel\Contracts\Foundation\MaintenanceMode as MaintenanceModeContract;
use Hypervel\Foundation\MaintenanceModeManager;
use Hypervel\Support\Facades\MaintenanceMode;
use Hypervel\Testbench\TestCase;

class SupportMaintenanceModeTest extends TestCase
{
    public function testExtends(): void
    {
        MaintenanceMode::extend('test', fn (): TestMaintenanceMode => new TestMaintenanceMode);

        config(['app.maintenance.driver' => 'test']);

        $driver = $this->app->make(MaintenanceModeManager::class)->driver();

        $this->assertInstanceOf(TestMaintenanceMode::class, $driver);
    }

    public function testCacheDriverReadsTheCoordinationStoreNamedZero(): void
    {
        config([
            'app.maintenance.driver' => 'cache',
            'cache.default' => 'array',
            'cache.stores.0' => ['driver' => 'worker-array'],
            'cache.coordination_store' => '0',
            'cache.stores.array' => ['driver' => 'array'],
        ]);

        $this->app->make('cache')->store('0')->put('hypervel:foundation:down', ['store' => 'zero'], ttl: null);

        $this->assertSame(
            ['store' => 'zero'],
            (new MaintenanceModeManager($this->app))->driver()->data(),
        );

        $this->assertFalse($this->app->make('cache')->store()->has('hypervel:foundation:down'));
    }
}

class TestMaintenanceMode implements MaintenanceModeContract
{
    /**
     * Activate maintenance mode.
     */
    public function activate(array $payload): void
    {
    }

    /**
     * Deactivate maintenance mode.
     */
    public function deactivate(): void
    {
    }

    /**
     * Determine whether maintenance mode is active.
     */
    public function active(): bool
    {
        return false;
    }

    /**
     * Get the maintenance mode payload.
     */
    public function data(): array
    {
        return [];
    }
}
