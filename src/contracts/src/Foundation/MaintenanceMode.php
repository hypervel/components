<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Foundation;

interface MaintenanceMode
{
    /**
     * Take the application down for maintenance.
     *
     * @param array<array-key, mixed> $payload
     */
    public function activate(array $payload): void;

    /**
     * Take the application out of maintenance.
     */
    public function deactivate(): void;

    /**
     * Determine if the application is currently down for maintenance.
     *
     * @phpstan-impure Maintenance state may change between calls.
     */
    public function active(): bool;

    /**
     * Get the data array which was provided when the application was placed into maintenance.
     *
     * @return array<array-key, mixed>
     */
    public function data(): array;
}
