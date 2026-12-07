<?php

declare(strict_types=1);

namespace Hypervel\Filesystem\Contracts;

use Closure;
use Hypervel\Contracts\Filesystem\Filesystem;
use League\Flysystem\FilesystemOperator;

interface FlysystemFilesystem extends Filesystem
{
    /**
     * Determine if the filesystem is backed by a Flysystem driver.
     */
    public function supportsFlysystem(): bool;

    /**
     * Run a callback with access to the Flysystem driver.
     *
     * @template TDriver of FilesystemOperator
     * @template T
     *
     * @param Closure(TDriver): T $callback
     * @return T
     */
    public function withDriver(Closure $callback): mixed;

    /**
     * Get a Flysystem operator for the filesystem.
     */
    public function getOperator(): FilesystemOperator;

    /**
     * Get the disk configuration.
     *
     * @return array<string, mixed>
     */
    public function getConfig(): array;
}
