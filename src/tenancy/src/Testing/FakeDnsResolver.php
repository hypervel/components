<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Testing;

use Hypervel\Tenancy\Contracts\DnsResolver;
use Hypervel\Tenancy\Enums\DnsValidationOutcome;
use Hypervel\Tenancy\Enums\DnsVerificationOutcome;

class FakeDnsResolver implements DnsResolver
{
    /**
     * Create a fake DNS resolver.
     */
    public function __construct(
        public DnsVerificationOutcome $verificationOutcome = DnsVerificationOutcome::Verified,
        public DnsValidationOutcome $validationOutcome = DnsValidationOutcome::Valid,
    ) {
    }

    /**
     * Return the configured ownership outcome.
     */
    public function verify(
        string $hostname,
        string $token,
    ): DnsVerificationOutcome {
        return $this->verificationOutcome;
    }

    /**
     * Return the configured routing outcome.
     */
    public function validate(
        string $hostname,
        string $role,
    ): DnsValidationOutcome {
        return $this->validationOutcome;
    }
}
