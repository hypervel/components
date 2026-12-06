<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Integrations\Scout\ScoutIntegration;

use function iterator_to_array;

class ScoutOptionalIntegrationTest extends TestCase
{
    /**
     * Assert an installed but unloaded Scout package stays inactive.
     */
    public function testInstalledScoutPackageDoesNotActivateWithoutItsProvider(): void
    {
        $this->assertFalse(
            $this->app->providerIsLoaded(ScoutServiceProvider::class),
        );

        $this->app->make(ScoutIntegration::class)->initialize();

        $this->assertSame(
            [],
            iterator_to_array(
                $this->app->tagged(TenantExternalStateCleaner::TAG),
            ),
        );
    }
}
