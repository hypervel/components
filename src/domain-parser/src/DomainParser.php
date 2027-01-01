<?php

declare(strict_types=1);

namespace Hypervel\DomainParser;

use Pdp\CannotProcessHost;
use Pdp\Domain as PdpDomain;
use Pdp\DomainNameProvider;
use Pdp\Host;
use Pdp\PublicSuffixList;
use Pdp\ResolvedDomain;
use Pdp\ResolvedDomainName;
use Pdp\SyntaxError;
use Pdp\TopLevelDomainList;
use Stringable;

use function count;
use function filter_var;
use function strlen;
use function strncasecmp;
use function strrpos;
use function strspn;
use function substr;

final readonly class DomainParser
{
    public function __construct(
        private PublicSuffixList $publicSuffixList,
        private TopLevelDomainList $topLevelDomainList,
    ) {
    }

    /**
     * Get the Public Suffix List resolver.
     */
    public function publicSuffixList(): PublicSuffixList
    {
        return $this->publicSuffixList;
    }

    /**
     * Get the IANA top-level-domain resolver.
     */
    public function topLevelDomainList(): TopLevelDomainList
    {
        return $this->topLevelDomainList;
    }

    /**
     * Resolve a domain against the Public Suffix List.
     */
    public function resolve(
        DomainNameProvider|Host|Stringable|string $domain,
    ): ResolvedDomainName {
        try {
            return $this->publicSuffixList->resolve($this->domain($domain));
        } catch (CannotProcessHost) {
            return ResolvedDomain::fromUnknown(null);
        }
    }

    /**
     * Resolve a validated hostname against the Public Suffix List.
     */
    public function resolveHostname(
        DomainNameProvider|Host|Stringable|string $domain,
    ): ResolvedDomainName {
        return $this->publicSuffixList->getCookieDomain(
            $this->hostnameDomain($domain),
        );
    }

    /**
     * Resolve a registrable cookie domain.
     */
    public function cookieDomain(
        DomainNameProvider|Host|Stringable|string $domain,
    ): ResolvedDomainName {
        return $this->publicSuffixList->getCookieDomain(
            $this->domain($domain),
        );
    }

    /**
     * Resolve a domain with an ICANN public suffix.
     */
    public function icannDomain(
        DomainNameProvider|Host|Stringable|string $domain,
    ): ResolvedDomainName {
        return $this->publicSuffixList->getICANNDomain(
            $this->domain($domain),
        );
    }

    /**
     * Resolve a domain with a private public suffix.
     */
    public function privateDomain(
        DomainNameProvider|Host|Stringable|string $domain,
    ): ResolvedDomainName {
        return $this->publicSuffixList->getPrivateDomain(
            $this->domain($domain),
        );
    }

    /**
     * Resolve a domain with an IANA top-level domain.
     */
    public function ianaDomain(
        DomainNameProvider|Host|Stringable|string $domain,
    ): ResolvedDomainName {
        return $this->topLevelDomainList->getIANADomain(
            $this->domain($domain),
        );
    }

    /**
     * Get a validated hostname in canonical ASCII form.
     */
    public function hostname(Stringable|string $domain): string
    {
        return $this->hostnameDomain($domain)->toString();
    }

    /**
     * Get the registrable part of a domain.
     */
    public function registrableDomain(Stringable|string $domain): string
    {
        return $this->cookieDomain($domain)
            ->registrableDomain()
            ->toString();
    }

    /**
     * Get the second-level label of a domain.
     */
    public function secondLevelDomain(Stringable|string $domain): string
    {
        return $this->cookieDomain($domain)
            ->secondLevelDomain()
            ->toString();
    }

    /**
     * Get the subdomain part of a domain.
     */
    public function subdomain(Stringable|string $domain): ?string
    {
        return $this->cookieDomain($domain)
            ->subDomain()
            ->value();
    }

    /**
     * Get the public suffix of a domain.
     */
    public function suffix(Stringable|string $domain): string
    {
        return $this->cookieDomain($domain)
            ->suffix()
            ->toString();
    }

    /**
     * Convert a domain to IDNA ASCII.
     */
    public function toAscii(Stringable|string $domain): string
    {
        return $this->domain($domain)->toAscii()->toString();
    }

    /**
     * Convert a domain to IDNA Unicode.
     */
    public function toUnicode(Stringable|string $domain): string
    {
        return $this->domain($domain)->toUnicode()->toString();
    }

    /**
     * Determine whether a value is a syntactically valid domain name.
     */
    public function isDomainName(Stringable|string $domain): bool
    {
        try {
            $value = $this->domain($domain)->toAscii()->withoutRootLabel()->toString();

            return $value !== '' && strlen($value) <= 253;
        } catch (CannotProcessHost) {
            return false;
        }
    }

    /**
     * Determine whether a value is a valid hostname.
     */
    public function isHostname(Stringable|string $domain): bool
    {
        try {
            $this->hostnameDomain($domain);

            return true;
        } catch (CannotProcessHost) {
            return false;
        }
    }

    /**
     * Determine whether a domain has a known Public Suffix List suffix.
     */
    public function hasKnownSuffix(Stringable|string $domain): bool
    {
        return $this->resolve($domain)->suffix()->isKnown();
    }

    /**
     * Determine whether a domain has an ICANN public suffix.
     */
    public function hasIcannSuffix(Stringable|string $domain): bool
    {
        return $this->resolve($domain)->suffix()->isICANN();
    }

    /**
     * Determine whether a domain has an IANA top-level domain.
     */
    public function hasIanaSuffix(Stringable|string $domain): bool
    {
        try {
            return $this->ianaDomain($domain)->suffix()->isIANA();
        } catch (CannotProcessHost) {
            return false;
        }
    }

    /**
     * Determine whether a domain has a private public suffix.
     */
    public function hasPrivateSuffix(Stringable|string $domain): bool
    {
        return $this->resolve($domain)->suffix()->isPrivate();
    }

    /**
     * Determine whether a value is an exact IANA top-level domain.
     */
    public function isTopLevelDomain(Stringable|string $domain): bool
    {
        try {
            $candidate = $this->domain($domain)
                ->toAscii()
                ->withoutRootLabel();
            $value = $candidate->value();

            if (
                $value === null
                || $value === ''
                || count($candidate) !== 1
            ) {
                return false;
            }

            // PDP needs one registrable label before it can resolve a suffix.
            return $this->topLevelDomainList
                ->getIANADomain($candidate->prepend('example'))
                ->suffix()
                ->isIANA();
        } catch (CannotProcessHost) {
            return false;
        }
    }

    /**
     * Normalize and validate a supported value as a hostname.
     */
    private function hostnameDomain(
        DomainNameProvider|Host|Stringable|string $domain,
    ): PdpDomain {
        $hostname = $this->domain($domain)
            ->toAscii()
            ->withoutRootLabel();
        $value = $hostname->toString();

        if (
            $this->endsInNumber($value)
            || filter_var(
                $value,
                FILTER_VALIDATE_DOMAIN,
                FILTER_FLAG_HOSTNAME,
            ) === false
        ) {
            throw SyntaxError::dueToMalformedValue($value);
        }

        return $hostname;
    }

    /**
     * Determine whether WHATWG treats the last label as a number.
     *
     * Browsers and inet_aton-style resolvers treat these values as IPv4 input
     * even when PHP's domain filter accepts them.
     *
     * @see https://url.spec.whatwg.org/#ends-in-a-number
     */
    private function endsInNumber(string $hostname): bool
    {
        $position = strrpos($hostname, '.');
        $label = $position === false
            ? $hostname
            : substr($hostname, $position + 1);

        if ($label === '') {
            return false;
        }

        $length = strlen($label);

        if (strspn($label, '0123456789') === $length) {
            return true;
        }

        if (
            $length < 2
            || strncasecmp($label, '0x', 2) !== 0
        ) {
            return false;
        }

        return strspn(
            $label,
            '0123456789abcdefABCDEF',
            2,
        ) === $length - 2;
    }

    /**
     * Normalize a supported value to a PDP domain.
     */
    private function domain(
        DomainNameProvider|Host|Stringable|string $domain,
    ): PdpDomain {
        return PdpDomain::fromIDNA2008($domain);
    }
}
