<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Sanctum;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Hypervel\Sanctum\PersonalAccessToken;
use Hypervel\Sanctum\Sanctum;
use Hypervel\Sanctum\SanctumServiceProvider;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Events\CrossTenantTokenAttempt;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Integrations\Sanctum\Concerns\TenantBoundToken;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\AuthenticatedTokenTenantSource;
use Hypervel\Tenancy\Support\ConfigurationValidator;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;

use function is_a;
use function is_callable;
use function is_string;

class SanctumIntegration
{
    /**
     * Create the Sanctum integration.
     */
    public function __construct(
        protected Application $app,
        protected Repository $config,
        protected Dispatcher $events,
        protected TenantRepository $repository,
        protected TenantTablePolicyRegistrar $tablePolicies,
        protected TenancyManager $tenancy,
        protected StatefulRequestResolver $statefulRequests,
        protected ConfigurationValidator $validator,
    ) {
    }

    /**
     * Register the Sanctum token source.
     */
    public function boot(): void
    {
        if (! $this->app->providerIsLoaded(SanctumServiceProvider::class)) {
            return;
        }

        $this->app->singletonIf(
            TokenTenantSource::class,
            AuthenticatedTokenTenantSource::class,
        );
    }

    /**
     * Initialize config-dependent Sanctum policy.
     *
     * Sanctum's authentication and stateful-domain callbacks persist for
     * the worker lifetime and affect every subsequent request.
     */
    #[BootOnly]
    public function initialize(): void
    {
        if (! $this->app->providerIsLoaded(SanctumServiceProvider::class)) {
            return;
        }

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

        $this->configureAuthentication();
        EnsureFrontendRequestsAreStateful::resolveStatefulRequestsUsing(
            $this->statefulRequests->isStateful(...),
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

    /**
     * Configure mandatory tenant binding for Sanctum authentication.
     */
    protected function configureAuthentication(): void
    {
        $applicationCallback = is_callable(
            Sanctum::$accessTokenAuthenticationCallback,
        )
            ? Sanctum::$accessTokenAuthenticationCallback
            : null;

        Sanctum::authenticateAccessTokensUsing(
            function (
                PersonalAccessToken $token,
                bool $isValid,
            ) use ($applicationCallback): bool {
                $baseValid = $applicationCallback === null
                    ? $isValid
                    : (bool) $applicationCallback($token, $isValid);
                $tokenTenantKey = $token->getAttribute('tenant_id');

                if (
                    ! is_string($tokenTenantKey)
                    || $tokenTenantKey === ''
                ) {
                    return false;
                }

                $currentTenantKey = $this->tenancy->tenantKey();

                if ($currentTenantKey !== null) {
                    if ($tokenTenantKey !== $currentTenantKey) {
                        $this->events->dispatch(
                            new CrossTenantTokenAttempt(
                                $tokenTenantKey,
                                $currentTenantKey,
                            ),
                        );

                        return false;
                    }

                    return $baseValid;
                }

                if ($this->tenancy->currentRole()?->resolver !== 'token') {
                    return false;
                }

                if ($tokenTenantKey === Tenant::LANDLORD_KEY) {
                    $this->events->dispatch(
                        new CrossTenantTokenAttempt(
                            $tokenTenantKey,
                            null,
                        ),
                    );

                    return false;
                }

                if (! $baseValid) {
                    return false;
                }

                $tenant = $this->repository->findByKey($tokenTenantKey);

                return $tenant !== null && $tenant->isActive();
            },
        );
    }
}
