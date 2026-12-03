<?php

declare(strict_types=1);

namespace Hypervel\DomainParser\Facades;

use Hypervel\Support\Facades\Facade;

/**
 * @method static \Pdp\ResolvedDomainName cookieDomain(\Pdp\DomainNameProvider|\Pdp\Host|\Stringable|string $domain)
 * @method static bool hasIanaSuffix(\Stringable|string $domain)
 * @method static bool hasIcannSuffix(\Stringable|string $domain)
 * @method static bool hasKnownSuffix(\Stringable|string $domain)
 * @method static bool hasPrivateSuffix(\Stringable|string $domain)
 * @method static string hostname(\Stringable|string $domain)
 * @method static \Pdp\ResolvedDomainName ianaDomain(\Pdp\DomainNameProvider|\Pdp\Host|\Stringable|string $domain)
 * @method static \Pdp\ResolvedDomainName icannDomain(\Pdp\DomainNameProvider|\Pdp\Host|\Stringable|string $domain)
 * @method static bool isDomainName(\Stringable|string $domain)
 * @method static bool isHostname(\Stringable|string $domain)
 * @method static bool isTopLevelDomain(\Stringable|string $domain)
 * @method static \Pdp\ResolvedDomainName privateDomain(\Pdp\DomainNameProvider|\Pdp\Host|\Stringable|string $domain)
 * @method static \Pdp\PublicSuffixList publicSuffixList()
 * @method static string registrableDomain(\Stringable|string $domain)
 * @method static \Pdp\ResolvedDomainName resolve(\Pdp\DomainNameProvider|\Pdp\Host|\Stringable|string $domain)
 * @method static \Pdp\ResolvedDomainName resolveHostname(\Pdp\DomainNameProvider|\Pdp\Host|\Stringable|string $domain)
 * @method static string secondLevelDomain(\Stringable|string $domain)
 * @method static string|null subdomain(\Stringable|string $domain)
 * @method static string suffix(\Stringable|string $domain)
 * @method static string toAscii(\Stringable|string $domain)
 * @method static \Pdp\TopLevelDomainList topLevelDomainList()
 * @method static string toUnicode(\Stringable|string $domain)
 *
 * @see \Hypervel\DomainParser\DomainParser
 */
class DomainParser extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'domain-parser';
    }
}
