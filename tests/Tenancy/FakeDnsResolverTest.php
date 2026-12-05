<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Tenancy\Enums\DnsValidationOutcome;
use Hypervel\Tenancy\Enums\DnsVerificationOutcome;
use Hypervel\Tenancy\Testing\FakeDnsResolver;
use Hypervel\Tests\TestCase;

class FakeDnsResolverTest extends TestCase
{
    /**
     * Assert the fake returns successful outcomes by default.
     */
    public function testReturnsSuccessfulOutcomesByDefault(): void
    {
        $resolver = new FakeDnsResolver;

        $this->assertSame(
            DnsVerificationOutcome::Verified,
            $resolver->verify('customer.example.com', 'token'),
        );
        $this->assertSame(
            DnsValidationOutcome::Valid,
            $resolver->validate('customer.example.com', 'app'),
        );
    }

    /**
     * Assert tests can declare deterministic failure outcomes.
     */
    public function testReturnsConfiguredOutcomes(): void
    {
        $resolver = new FakeDnsResolver(
            DnsVerificationOutcome::NxDomain,
            DnsValidationOutcome::Timeout,
        );

        $this->assertSame(
            DnsVerificationOutcome::NxDomain,
            $resolver->verify('customer.example.com', 'token'),
        );
        $this->assertSame(
            DnsValidationOutcome::Timeout,
            $resolver->validate('customer.example.com', 'app'),
        );
    }
}
