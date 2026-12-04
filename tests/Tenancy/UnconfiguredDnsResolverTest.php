<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\UnconfiguredDnsResolver;
use Hypervel\Tests\TestCase;

class UnconfiguredDnsResolverTest extends TestCase
{
    /**
     * Assert ownership checks fail without application DNS infrastructure.
     */
    public function testRejectsOwnershipChecks(): void
    {
        try {
            (new UnconfiguredDnsResolver)->verify(
                'customer.example.com',
                'verification-token',
            );

            $this->fail('The unconfigured ownership check should have thrown.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString(
                'tenancy.domains.dns_resolver is not configured for custom-domain ownership checks',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                'verifies the _verify.{host} TXT token',
                $exception->getMessage(),
            );
        }
    }

    /**
     * Assert routing checks fail without application DNS infrastructure.
     */
    public function testRejectsRoutingChecks(): void
    {
        try {
            (new UnconfiguredDnsResolver)->validate(
                'customer.example.com',
                'app',
            );

            $this->fail('The unconfigured routing check should have thrown.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString(
                'tenancy.domains.dns_resolver is not configured for custom-domain routing checks',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                'verifies the hostname routes to the supplied domain role',
                $exception->getMessage(),
            );
        }
    }
}
