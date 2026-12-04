<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Tenancy\CustomDomainChecker;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class CheckTenantDomainsCommandTest extends TestCase
{
    use DatabaseTruncation;
    use VerifiesDoubles;

    /**
     * Assert the fleet checker reports an empty due set.
     */
    public function testReportsWhenNoCustomDomainsAreDue(): void
    {
        $this->artisan('tenants:domains:check')
            ->expectsOutputToContain('Checked 0 custom tenant domains.')
            ->assertSuccessful();
    }

    /**
     * Assert the fleet checker uses singular output for one domain.
     */
    public function testReportsOneCheckedCustomDomain(): void
    {
        $domains = Double::for(CustomDomainChecker::class, override: true)->strict();
        $domains->expects('checkDue')->returns(1);
        $this->app->instance(CustomDomainChecker::class, $domains->instance());

        $this->artisan('tenants:domains:check')
            ->expectsOutputToContain('Checked 1 custom tenant domain.')
            ->assertSuccessful();
    }
}
