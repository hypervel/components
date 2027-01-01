<?php

declare(strict_types=1);

namespace Hypervel\Foundation;

use Hypervel\Contracts\Cache\Repository;
use Hypervel\Contracts\Foundation\MaintenanceMode;

final readonly class CacheBasedMaintenanceMode implements MaintenanceMode
{
    /**
     * Create a new cache based maintenance mode implementation.
     */
    public function __construct(
        private Repository $cache,
        private string $key
    ) {
    }

    /**
     * Take the application down for maintenance.
     */
    public function activate(array $payload): void
    {
        $this->cache->put($this->key, $payload, ttl: null);
    }

    /**
     * Take the application out of maintenance.
     */
    public function deactivate(): void
    {
        $this->cache->forget($this->key);
    }

    /**
     * Determine if the application is currently down for maintenance.
     */
    public function active(): bool
    {
        return $this->cache->has($this->key);
    }

    /**
     * Get the data array which was provided when the application was placed into maintenance.
     */
    public function data(): array
    {
        return $this->cache->get($this->key) ?? [];
    }
}
