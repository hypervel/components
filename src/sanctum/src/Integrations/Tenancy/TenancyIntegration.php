<?php

declare(strict_types=1);

namespace Hypervel\Sanctum\Integrations\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Hypervel\Sanctum\Integrations\Tenancy\Concerns\TenantBoundToken;
use Hypervel\Sanctum\PersonalAccessToken;
use Hypervel\Sanctum\Sanctum;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Resolution\TokenTenantBinding;
use Hypervel\Tenancy\Support\ConfigurationValidator;

use function is_a;
use function is_string;

class TenancyIntegration
{
    /**
     * Create the Sanctum tenancy integration.
     */
    public function __construct(
        protected Application $app,
        protected Repository $config,
        protected TenantTablePolicyRegistrar $tablePolicies,
        protected TokenTenantBinding $binding,
        protected StatefulRequestResolver $statefulRequests,
        protected ConfigurationValidator $validator,
    ) {
    }

    /**
     * Register the Sanctum token source, stateful origin fallback, and booted validation.
     *
     * The default stateful-request resolver persists for the worker lifetime
     * and applies whenever the application has not registered its own resolver.
     */
    #[BootOnly]
    public function boot(): void
    {
        $this->app->tag(
            [SanctumTokenTenantSource::class],
            TokenTenantSource::TAG,
        );

        EnsureFrontendRequestsAreStateful::resolveDefaultStatefulRequestsUsing(
            $this->statefulRequests->isStateful(...),
        );

        $this->app->booted(fn () => $this->initialize());
    }

    /**
     * Initialize config-dependent Sanctum policy.
     */
    public function initialize(): void
    {
        $model = Sanctum::personalAccessTokenModel();
        $this->validatePersonalAccessTokenModel($model);

        if (Sanctum::cacheEnabled($this->config)) {
            $this->validator->validateCredentialCache('sanctum');
        }

        /** @var PersonalAccessToken $token */
        $token = new $model;
        $this->tablePolicies->register(
            self::class,
            new TenantTablePolicy(
                table: $token->getTable(),
                rlsExempt: true,
                exportExcluded: true,
                purge: PurgeStrategy::ViaModel,
                purgeModel: $model,
            ),
        );
    }

    /**
     * Enforce tenant binding for an authenticated Sanctum access token.
     */
    public function validateAccessToken(
        PersonalAccessToken $token,
        bool $isValid,
        string $guardName,
    ): bool {
        $tokenTenantKey = $token->getAttribute('tenant_id');

        if (! is_string($tokenTenantKey) || $tokenTenantKey === '') {
            return false;
        }

        return $this->binding->validate($tokenTenantKey, $guardName, $isValid);
    }

    /**
     * Return the current user-cache scope for the given Sanctum guard.
     */
    public function userCacheScope(string $guardName): string
    {
        return $this->binding->userCacheScope($guardName);
    }

    /**
     * Return the owner tenant scope to seed after token-role discovery succeeds.
     */
    public function discoveryOwnerScope(PersonalAccessToken $token, string $guardName): ?string
    {
        $owner = $token->getAttribute('tenant_id');

        return $this->binding->discoveryOwnerScope(
            is_string($owner) ? $owner : null,
            $guardName,
        );
    }

    /**
     * Validate the application-owned Sanctum token model.
     *
     * @param class-string $model
     */
    protected function validatePersonalAccessTokenModel(string $model): void
    {
        if (! is_a($model, PersonalAccessToken::class, true)) {
            throw MisconfigurationException::because(
                "Sanctum personal access token model [{$model}] must extend [" . PersonalAccessToken::class . '].',
            );
        }

        if (! is_a($model, HasTenantAccess::class, true)) {
            throw MisconfigurationException::because(
                "Sanctum personal access token model [{$model}] must implement [" . HasTenantAccess::class . '].',
            );
        }

        $traits = class_uses_recursive($model);

        if (! isset($traits[TenantBoundToken::class])) {
            throw MisconfigurationException::because(
                "Sanctum personal access token model [{$model}] must use [" . TenantBoundToken::class . '] so every token is bound on creation.',
            );
        }

        if (isset($traits[TenantScoped::class])) {
            throw MisconfigurationException::because(
                "Sanctum personal access token model [{$model}] must not use [" . TenantScoped::class . ']. Token lookup runs before tenant context; use [' . TenantBoundToken::class . '] as the binding boundary.',
            );
        }
    }
}
