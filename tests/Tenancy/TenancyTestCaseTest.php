<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

class TenancyTestCaseTest extends TestCase
{
    /**
     * Assert ordinary tenancy tests use the local array resolution cache.
     */
    public function testUsesArrayResolutionCache(): void
    {
        $this->assertSame(
            'array',
            $this->app->make('config')->string('tenancy.cache.store'),
        );
    }
}
