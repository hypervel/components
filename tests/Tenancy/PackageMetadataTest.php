<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Tests\TestCase;

use function dirname;
use function json_decode;

class PackageMetadataTest extends TestCase
{
    public function testInstallingTheTenancyPackageEnablesDiscovery(): void
    {
        $root = dirname(__DIR__, 2);
        $package = json_decode(file_get_contents($root . '/src/tenancy/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $components = json_decode(file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('ext-gmp', $package['require']);
        $this->assertSame([TenancyServiceProvider::class], $package['extra']['hypervel']['providers']);
        // The framework development application boots all providers using single-tenant models.
        $this->assertNotContains(TenancyServiceProvider::class, $components['extra']['hypervel']['providers']);
    }
}
