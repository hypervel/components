<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

use Hypervel\Tenancy\Enums\DnsValidationOutcome;
use Hypervel\Tenancy\Enums\DnsVerificationOutcome;

interface DnsResolver
{
    /**
     * Verify domain ownership through the expected TXT record.
     */
    public function verify(string $hostname, string $token): DnsVerificationOutcome;

    /**
     * Validate that the hostname routes to the configured role.
     */
    public function validate(string $hostname, string $role): DnsValidationOutcome;
}
