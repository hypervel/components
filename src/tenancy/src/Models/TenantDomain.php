<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models;

use Carbon\CarbonInterface;
use Closure;
use Hypervel\Database\Eloquent\Attributes\ObservedBy;
use Hypervel\Database\Eloquent\Attributes\UseFactory;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Enums\DnsValidationOutcome;
use Hypervel\Tenancy\Enums\DnsVerificationOutcome;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Observers\TenantDomainCacheObserver;
use Hypervel\Tenancy\Observers\TenantDomainObserver;
use Hypervel\Tenancy\Testing\Factories\TenantDomainFactory;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $domain
 * @property ?string $platform_domain_key
 * @property ?string $subdomain
 * @property ?string $base_domain
 * @property string $registrable_domain
 * @property string $type
 * @property bool $is_primary
 * @property string $primary_slot
 * @property DomainCanonicalBehavior $canonical_behavior
 * @property ?string $verification_token
 * @property bool $is_verified
 * @property ?CarbonInterface $verified_at
 * @property bool $is_validated
 * @property ?CarbonInterface $validated_at
 * @property ?CarbonInterface $activated_at
 * @property ?CarbonInterface $verification_checked_at
 * @property ?DnsVerificationOutcome $verification_outcome
 * @property ?DnsValidationOutcome $validation_outcome
 * @property int $verification_failures
 * @property ?CarbonInterface $disabled_at
 * @property ?CarbonInterface $created_at
 * @property ?CarbonInterface $updated_at
 * @property-read Tenant $tenant
 */
#[ObservedBy([TenantDomainObserver::class, TenantDomainCacheObserver::class])]
#[UseFactory(TenantDomainFactory::class)]
class TenantDomain extends Model implements HasTenantAccess
{
    /** @use HasFactory<TenantDomainFactory> */
    use HasFactory;

    use HasUuids;
    use TenantScoped;

    protected array $fillable = [
        'tenant_id',
        'domain',
        'platform_domain_key',
        'subdomain',
        'base_domain',
        'type',
        'is_primary',
        'canonical_behavior',
        'disabled_at',
    ];

    protected array $hidden = ['verification_token'];

    /**
     * Whether a platform-domain composition is manager-owned.
     */
    private bool $recomposing = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'canonical_behavior' => DomainCanonicalBehavior::class,
            'verification_outcome' => DnsVerificationOutcome::class,
            'validation_outcome' => DnsValidationOutcome::class,
            'is_primary' => 'bool',
            'is_verified' => 'bool',
            'is_validated' => 'bool',
            'verification_failures' => 'int',
            'verified_at' => 'datetime',
            'validated_at' => 'datetime',
            'activated_at' => 'datetime',
            'verification_checked_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    /**
     * Determine whether this domain is managed by platform configuration.
     */
    public function isPlatformManaged(): bool
    {
        return $this->platform_domain_key !== null;
    }

    /**
     * Return the verification token for domain setup.
     */
    public function verificationToken(): ?string
    {
        return $this->verification_token;
    }

    /**
     * Determine whether the domain can serve requests.
     */
    public function isServing(): bool
    {
        return $this->is_verified
            && $this->is_validated
            && $this->activated_at !== null
            && $this->disabled_at === null;
    }

    /**
     * Run a manager-owned platform recomposition.
     *
     * @internal
     */
    public function withRecomposition(Closure $callback): mixed
    {
        $this->recomposing = true;

        try {
            return $callback();
        } finally {
            $this->recomposing = false;
        }
    }

    /**
     * Determine whether the current mutation is a platform recomposition.
     *
     * @internal
     */
    public function isRecomposing(): bool
    {
        return $this->recomposing;
    }
}
