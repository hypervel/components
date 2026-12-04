<?php

declare(strict_types=1);

namespace Hypervel\DomainParser\Resources;

use Pdp\DomainNameProvider;
use Pdp\Host;
use Pdp\PublicSuffixList;
use Pdp\ResolvedDomainName;
use Stringable;

class CurrentPublicSuffixList implements PublicSuffixList
{
    public function __construct(
        protected DomainResources $resources,
    ) {
    }

    /**
     * Resolve a domain against the current Public Suffix List.
     */
    public function resolve(
        DomainNameProvider|Host|Stringable|string|int|null $host,
    ): ResolvedDomainName {
        return $this->resources->publicSuffixList()->resolve($host);
    }

    /**
     * Resolve a cookie domain against the current Public Suffix List.
     */
    public function getCookieDomain(
        DomainNameProvider|Host|Stringable|string|int|null $host,
    ): ResolvedDomainName {
        return $this->resources->publicSuffixList()->getCookieDomain($host);
    }

    /**
     * Resolve an ICANN domain against the current Public Suffix List.
     */
    public function getICANNDomain(
        DomainNameProvider|Host|Stringable|string|int|null $host,
    ): ResolvedDomainName {
        return $this->resources->publicSuffixList()->getICANNDomain($host);
    }

    /**
     * Resolve a private domain against the current Public Suffix List.
     */
    public function getPrivateDomain(
        DomainNameProvider|Host|Stringable|string|int|null $host,
    ): ResolvedDomainName {
        return $this->resources->publicSuffixList()->getPrivateDomain($host);
    }
}
