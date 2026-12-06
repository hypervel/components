<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Enums\ResolverResultType;

final readonly class ResolverResult
{
    /**
     * Create a resolver result.
     */
    private function __construct(
        public ResolverResultType $type,
        public (Tenant&Model)|null $tenant = null,
        public ?DomainRecord $domain = null,
    ) {
    }

    /**
     * Create a result for a resolver with no applicable input.
     */
    public static function notApplicable(): self
    {
        return new self(ResolverResultType::NotApplicable);
    }

    /**
     * Create a successful result.
     */
    public static function resolved(Tenant&Model $tenant, ?DomainRecord $domain = null): self
    {
        return new self(ResolverResultType::Resolved, $tenant, $domain);
    }

    /**
     * Create a result for invalid tenant input.
     */
    public static function invalid(): self
    {
        return new self(ResolverResultType::Invalid);
    }
}
