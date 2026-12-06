<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Hypervel\Tenancy\Contracts\DnsResolver;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;

class UnconfiguredDnsResolver implements DnsResolver
{
    /**
     * Reject an ownership check without configured DNS infrastructure.
     */
    public function verify(string $hostname, string $token): never
    {
        // A fabricated DNS failure could auto-disable a working domain.
        throw MisconfigurationException::because(
            'tenancy.domains.dns_resolver is not configured for custom-domain ownership checks. Bind the DnsResolver contract through that key to an implementation that verifies the _verify.{host} TXT token.',
        );
    }

    /**
     * Reject a routing check without configured DNS infrastructure.
     */
    public function validate(string $hostname, string $role): never
    {
        throw MisconfigurationException::because(
            'tenancy.domains.dns_resolver is not configured for custom-domain routing checks. Bind the DnsResolver contract through that key to an implementation that verifies the hostname routes to the supplied domain role.',
        );
    }
}
