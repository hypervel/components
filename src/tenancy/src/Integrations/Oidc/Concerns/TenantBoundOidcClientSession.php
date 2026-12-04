<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Oidc\Concerns;

use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Oidc\ClientSession;
use Hypervel\Tenancy\Concerns\TenantBoundCredential;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Models\Tenant;

/**
 * @phpstan-require-extends ClientSession
 * @phpstan-require-implements HasTenantAccess
 * @property-read Tenant $tenant
 */
trait TenantBoundOidcClientSession
{
    use TenantBoundCredential;

    /**
     * Bind participation to the tenant completing identity authorization.
     */
    public static function bootTenantBoundOidcClientSession(): void
    {
        static::creating(static::bindCredentialToCurrentTenant(...));
    }

    /**
     * Return the owning tenant.
     *
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        /** @var class-string<Tenant> $model */
        $model = Container::getInstance()->make(Repository::class)->string('tenancy.tenant_model');

        return $this->belongsTo($model, 'tenant_id');
    }
}
