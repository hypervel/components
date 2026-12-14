<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\DomainParser\DomainParser;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Pdp\CannotProcessHost;

use function filter_var;
use function inet_ntop;
use function inet_pton;
use function is_string;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

class DomainNormalizer
{
    /**
     * Create the domain normalizer.
     */
    public function __construct(protected DomainParser $parser)
    {
    }

    /**
     * Normalize a tenant-domain hostname in one parser pass.
     */
    public function normalize(string $hostname): NormalizedDomain
    {
        try {
            $resolved = $this->parser->resolveHostname($hostname);

            return new NormalizedDomain(
                hostname: $resolved->toString(),
                registrableDomain: $resolved->registrableDomain()->toString(),
            );
        } catch (CannotProcessHost $exception) {
            throw InvalidDomainException::forInput(
                $hostname,
                $exception->getMessage(),
            );
        }
    }

    /**
     * Normalize a configured application-surface hostname.
     */
    public function normalizeSurfaceHostname(string $hostname): string
    {
        $hostname = trim($hostname);
        $isBracketed = str_starts_with($hostname, '[')
            && str_ends_with($hostname, ']');
        $literal = $isBracketed
            ? substr($hostname, 1, -1)
            : $hostname;

        if (
            filter_var(
                $literal,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV6,
            ) !== false
        ) {
            /** @var string $packed */
            $packed = inet_pton($literal);
            /** @var string $canonical */
            $canonical = inet_ntop($packed);

            return "[{$canonical}]";
        }

        if (filter_var($hostname, FILTER_VALIDATE_IP) !== false) {
            return $hostname;
        }

        try {
            return $this->parser->hostname($hostname);
        } catch (CannotProcessHost $exception) {
            throw InvalidDomainException::forInput(
                $hostname,
                $exception->getMessage(),
            );
        }
    }

    /**
     * Normalize and compose a platform-domain hostname.
     */
    public function compose(
        string $subdomain,
        NormalizedDomain|string $baseDomain,
    ): NormalizedDomain {
        $subdomain = trim($subdomain);
        $base = is_string($baseDomain)
            ? $this->normalize($baseDomain)
            : $baseDomain;
        $domain = $this->normalize("{$subdomain}.{$base->hostname}");
        $suffix = ".{$base->hostname}";
        $label = str_ends_with($domain->hostname, $suffix)
            ? substr($domain->hostname, 0, -strlen($suffix))
            : '';

        if (
            $label === ''
            || str_contains($label, '.')
        ) {
            throw InvalidDomainException::forInput(
                $subdomain,
                'a platform subdomain must be one valid DNS label',
            );
        }

        return $domain;
    }
}
