<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Support;

use Hypervel\Auth\EloquentUserProvider;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\PdoConnection;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Tenancy\Cache\TenancyCache;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Database\Rls\RlsSessionConfigurator;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Integrations\Grpc\GrpcIntegration;
use Hypervel\Tenancy\Integrations\Oidc\OidcIntegration;
use Hypervel\Tenancy\Integrations\Passport\PassportIntegration;
use Hypervel\Tenancy\Integrations\Permission\PermissionIntegration;
use Hypervel\Tenancy\Integrations\Saloon\SaloonIntegration;
use Hypervel\Tenancy\Integrations\Sanctum\SanctumIntegration;
use Hypervel\Tenancy\Integrations\Scout\ScoutIntegration;
use Hypervel\Tenancy\Integrations\Sentry\SentryIntegration;
use Hypervel\Tenancy\Integrations\Telescope\TelescopeIntegration;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;

class TenancyRuntimeInitializer
{
    /**
     * Create the tenancy runtime initializer.
     */
    public function __construct(
        protected ConfigRepository $config,
        protected ContainerContract $container,
        protected ConfigurationValidator $validator,
        protected RateLimiter $rateLimiter,
        protected TenancyManager $tenancy,
        protected GrpcIntegration $grpc,
        protected SaloonIntegration $saloon,
        protected SanctumIntegration $sanctum,
        protected PassportIntegration $passport,
        protected OidcIntegration $oidc,
        protected PermissionIntegration $permission,
        protected TelescopeIntegration $telescope,
        protected SentryIntegration $sentry,
        protected ScoutIntegration $scout,
    ) {
    }

    /**
     * Initialize a server worker before it accepts requests.
     */
    public function initializeWorker(): void
    {
        $this->initialize();

        $domain = $this->container->make(SurfaceMatcher::class)->landlordRegistrableDomain();
        if ($domain !== null) {
            $this->container->make(TenantRepository::class)->ensureLandlordDomainIsAvailable($domain);
        }
    }

    /**
     * Initialize config-dependent tenancy services.
     */
    public function initialize(): void
    {
        $this->validator->validate();
        $this->container->make(TenancyCache::class)->validateStore();
        $this->grpc->initialize();
        $this->saloon->initialize();
        $this->sanctum->initialize();
        $this->passport->initialize();
        $this->oidc->initialize();
        $this->permission->initialize();
        $this->telescope->initialize();
        $this->sentry->initialize();
        // Package cleaners may need several passes. Register Scout last to avoid erasing indexes on every pass.
        $this->scout->initialize();

        if ($this->config->boolean('tenancy.rls.enabled')) {
            PdoConnection::configureSessionUsing(
                $this->container->make(RlsSessionConfigurator::class),
            );
        }

        $this->configureAuthCacheKeyResolver();
        $tenancy = $this->tenancy;

        $this->rateLimiter->resolveKeyScopeUsing(
            // Every named, non-global limiter partitions by tenant, so the
            // limiter name does not change the scope.
            static fn (string $limiterName): ?string => $tenancy->tenantKey(),
        );
    }

    /**
     * Configure tenant-aware auth user cache keys.
     */
    protected function configureAuthCacheKeyResolver(): void
    {
        $tenancy = $this->tenancy;

        EloquentUserProvider::resolveUserCacheKeyUsing(
            static function (
                mixed $identifier,
                string $model,
                ?Model $user,
            ) use ($tenancy): string {
                /** @var array<class-string<AuthenticatableContract&Model>, bool> $tenantScoped */
                static $tenantScoped = [];

                $isTenantScoped = $tenantScoped[$model] ??= isset(
                    class_uses_recursive($model)[TenantScoped::class],
                );

                if (! $isTenantScoped) {
                    return (string) $identifier;
                }

                if ($user !== null) {
                    $tenantKey = $user->getAttribute('tenant_id');

                    if (! is_string($tenantKey) || $tenantKey === '') {
                        throw new TenancyException(
                            "Auth cache invalidation for tenant-scoped model [{$model}] requires a non-empty [tenant_id] owner attribute. Select the owner column before an eventful write so invalidation can target the correct tenant partition.",
                        );
                    }
                } else {
                    $tenantKey = $tenancy->tenantKey()
                        ?? throw TenantContextMissingException::forAuthCacheKey(
                            $model,
                        );
                }

                return $tenantKey . ':' . (string) $identifier;
            },
        );
    }
}
