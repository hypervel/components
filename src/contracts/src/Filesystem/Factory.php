<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Filesystem;

use UnitEnum;

interface Factory
{
    /**
     * Get a filesystem implementation.
     */
    public function disk(UnitEnum|string|null $name = null): Filesystem;

    /**
     * Build an on-demand disk.
     *
     * @param array<string, mixed>|string $config
     */
    public function build(array|string $config, ?string $name = null): Filesystem;

    /**
     * Disconnect the given disk, remove it from local cache, and close its pool.
     */
    public function purge(UnitEnum|string|null $name = null): void;
}
