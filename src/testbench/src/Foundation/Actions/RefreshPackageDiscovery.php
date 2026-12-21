<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Foundation\Actions;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\PackageManifest;

/**
 * @internal
 */
final class RefreshPackageDiscovery
{
    /**
     * Rebuild the cached package manifest without removing the existing file first.
     */
    public function handle(ApplicationContract $app): void
    {
        $app->make(PackageManifest::class)->build();
    }
}
