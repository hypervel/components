<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Tenancy\Database\Rls\RlsManager;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class RlsCommandTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert the command reports every warning and the pooling requirement.
     */
    public function testReconcilesAndReportsTheDeploymentContract(): void
    {
        $rls = Double::for(RlsManager::class)->strict();
        $rls->expects('reconcile')
            ->returns([
                'Removed an unsafe permissive policy.',
                'Preserved an application restrictive policy.',
            ]);
        $this->app->instance(RlsManager::class, $rls);

        $this->artisan('tenancy:rls')
            ->expectsOutputToContain(
                'Removed an unsafe permissive policy.',
            )
            ->expectsOutputToContain(
                'Preserved an application restrictive policy.',
            )
            ->expectsOutputToContain(
                'PostgreSQL tenant row-level security is configured.',
            )
            ->expectsOutputToContain(
                'connection pooler in session-pooling mode',
            )
            ->assertSuccessful();
    }
}
