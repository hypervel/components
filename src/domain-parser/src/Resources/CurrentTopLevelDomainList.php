<?php

declare(strict_types=1);

namespace Hypervel\DomainParser\Resources;

use DateTimeImmutable;
use Iterator;
use Pdp\DomainNameProvider;
use Pdp\Host;
use Pdp\ResolvedDomainName;
use Pdp\TopLevelDomainList;
use Stringable;

class CurrentTopLevelDomainList implements TopLevelDomainList
{
    public function __construct(
        protected DomainResources $resources,
    ) {
    }

    /**
     * Resolve a domain against the current IANA list.
     */
    public function resolve(
        DomainNameProvider|Host|Stringable|string|int|null $host,
    ): ResolvedDomainName {
        return $this->resources->topLevelDomainList()->resolve($host);
    }

    /**
     * Get the current IANA list version.
     */
    public function version(): string
    {
        return $this->resources->topLevelDomainList()->version();
    }

    /**
     * Get when the current IANA list was last updated.
     */
    public function lastUpdated(): DateTimeImmutable
    {
        return $this->resources->topLevelDomainList()->lastUpdated();
    }

    /**
     * Count the current IANA top-level domains.
     */
    public function count(): int
    {
        return $this->resources->topLevelDomainList()->count();
    }

    /**
     * Determine whether the current IANA list is empty.
     */
    public function isEmpty(): bool
    {
        return $this->resources->topLevelDomainList()->isEmpty();
    }

    /**
     * Iterate over the current IANA top-level domains.
     *
     * @return Iterator<string>
     */
    public function getIterator(): Iterator
    {
        return $this->resources->topLevelDomainList()->getIterator();
    }

    /**
     * Resolve an IANA domain against the current list.
     */
    public function getIANADomain(
        DomainNameProvider|Host|Stringable|string|int|null $host,
    ): ResolvedDomainName {
        return $this->resources->topLevelDomainList()->getIANADomain($host);
    }
}
