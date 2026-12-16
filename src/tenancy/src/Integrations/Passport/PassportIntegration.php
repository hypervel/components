<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Passport;

use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Passport\Client;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Consent;
use Hypervel\Passport\Contracts\ServerSettingsResolver;
use Hypervel\Passport\Enums\KeyStore;
use Hypervel\Passport\Enums\TenancyMode;
use Hypervel\Passport\Events\AuthorizationApproved;
use Hypervel\Passport\Events\AuthorizationUserResolved;
use Hypervel\Passport\Events\ClientMetadataValidated;
use Hypervel\Passport\Exceptions\InvalidClientMetadataException;
use Hypervel\Passport\Http\Controllers\TokenManagementController as PassportTokenManagementController;
use Hypervel\Passport\Passport;
use Hypervel\Passport\PassportCache;
use Hypervel\Passport\PassportServiceProvider;
use Hypervel\Passport\SigningKeyRepository;
use Hypervel\Passport\Token;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Cache\TenantAccessCache;
use Hypervel\Tenancy\Concerns\TenantBoundCredential;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Events\CrossTenantTokenAttempt;
use Hypervel\Tenancy\Events\TenantCreated;
use Hypervel\Tenancy\Events\TenantImported;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Integrations\Passport\Concerns\ParsesPassportSettings;
use Hypervel\Tenancy\Integrations\Passport\Concerns\SharedPassportClient;
use Hypervel\Tenancy\Integrations\Passport\Concerns\TenantBoundPassportClient;
use Hypervel\Tenancy\Integrations\Passport\Concerns\TenantBoundPassportConsent;
use Hypervel\Tenancy\Integrations\Passport\Concerns\TenantBoundPassportGrant;
use Hypervel\Tenancy\Integrations\Passport\Concerns\TenantBoundPassportPushedAuthorizationRequest;
use Hypervel\Tenancy\Integrations\Passport\Concerns\TenantBoundPassportSigningKey;
use Hypervel\Tenancy\Integrations\Passport\Concerns\TenantBoundPassportToken;
use Hypervel\Tenancy\Integrations\Passport\Http\Controllers\TokenManagementController;
use Hypervel\Tenancy\Integrations\Passport\Http\Middleware\AllowCredentialTenant;
use Hypervel\Tenancy\Jobs\ProvisionPassportKeys;
use Hypervel\Tenancy\Models\Scopes\TenantCredentialScope;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Support\ConfigurationValidator;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use League\OAuth2\Server\Exception\OAuthServerException;

use function array_intersect;
use function array_key_exists;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function is_string;
use function json_encode;

class PassportIntegration
{
    use ParsesPassportSettings;

    /**
     * Create the optional Passport integration.
     */
    public function __construct(
        protected Application $app,
        protected Repository $config,
        protected Dispatcher $events,
        protected TenancyManager $tenancy,
        protected TenantRepository $tenants,
        protected TenantAccessCache $accessCache,
        protected TenantTablePolicyRegistrar $tablePolicies,
        protected ConfigurationValidator $validator,
    ) {
    }

    /**
     * Build the access-cache key for one shared Passport client-tenant pair.
     */
    public static function sharedClientAccessCacheKey(string $tenantKey, string $clientId): string
    {
        return "tenancy:v1:pc:{$tenantKey}:{$clientId}";
    }

    /**
     * Register credential-based tenant resolution when Passport is installed.
     */
    public function boot(): void
    {
        if (! $this->app->providerIsLoaded(PassportServiceProvider::class)) {
            return;
        }

        $this->app->singleton(PassportCache::class, TenantPassportCache::class);
        $this->app->tag([PassportTokenTenantSource::class], TokenTenantSource::TAG);
        $this->app->singleton(PassportTokenManagementController::class, TokenManagementController::class);

        $this->events->listen(AuthorizationUserResolved::class, function (AuthorizationUserResolved $event): void {
            $this->app->make(self::class)->captureAuthorization($event);
        });
        $this->events->listen(AuthorizationApproved::class, function (AuthorizationApproved $event): void {
            $this->app->make(self::class)->validateAuthorization($event);
        });
        $this->events->listen(ClientMetadataValidated::class, function (ClientMetadataValidated $event): void {
            $this->app->make(self::class)->validateRegistration($event);
        });

        $this->app->booted(function (): void {
            $limiter = $this->app->make(RateLimiter::class);

            if ($limiter->limiter('passport-central') === null) {
                // A shared endpoint cannot load a tenant-owned user to choose its throttle key.
                $limiter->for('passport-central', static fn (Request $request): Limit => Limit::perMinute(60)->by($request->ip()));
            }
        });

        if ($this->serverMode() === TenancyMode::Tenant) {
            $this->app->singletonIf(ServerSettingsResolver::class, TenantPassportServerSettings::class);
            $this->app->singletonIf(SigningKeyRepository::class, TenantSigningKeyRepository::class);
            $this->events->listen([TenantCreated::class, TenantImported::class], function (TenantCreated|TenantImported $event): void {
                $this->app->make(self::class)->provisionKeys($event);
            });
        }
    }

    /**
     * Initialize application models and tenant authentication policy.
     *
     * Passport callbacks persist for the worker lifetime and affect every request.
     */
    #[BootOnly]
    public function initialize(): void
    {
        if (! $this->app->providerIsLoaded(PassportServiceProvider::class)) {
            return;
        }

        $this->validateModels();
        $this->validateServerMode();

        if (Passport::cacheEnabled($this->config)) {
            $this->validator->validateCredentialCache('passport');
        }

        $this->registerTablePolicies();
        $this->configureAuthentication();
        $this->configureAuthorization();
    }

    /**
     * Queue key generation after a tenant is created or imported.
     */
    public function provisionKeys(TenantCreated|TenantImported $event): void
    {
        $tenantKey = $event instanceof TenantCreated ? $event->tenant->getTenantKey() : $event->manifest->tenantKey;

        $this->tenancy->forTenant($tenantKey, static function (): void {
            ProvisionPassportKeys::dispatch();
        });
    }

    /**
     * Capture the current owner and its remembered-consent policy.
     */
    public function captureAuthorization(AuthorizationUserResolved $event): void
    {
        $tenant = $this->tenancy->tenant();

        if ($tenant === null || ! $tenant->isActive()) {
            throw OAuthServerException::accessDenied();
        }

        $event->attributes['tenant_id'] = $tenant->getTenantKey();
        $settings = $this->passportSettings();

        if (array_key_exists('remember_consent_for', $settings)) {
            $event->rememberConsentFor = $this->passportDuration($settings, 'remember_consent_for');
        }
    }

    /**
     * Require the saved approval to belong to the tenant completing it.
     */
    public function validateAuthorization(AuthorizationApproved $event): void
    {
        $tenant = $this->tenancy->tenant();

        // Consent POST does not resolve the user event again before finalization.
        if ($tenant === null || ! $tenant->isActive()
            || ($event->attributes['tenant_id'] ?? null) !== $tenant->getTenantKey()) {
            throw OAuthServerException::accessDenied();
        }
    }

    /**
     * Require tenant-owned provisioning users to register through a resolved endpoint.
     */
    public function validateRegistration(ClientMetadataValidated $event): void
    {
        if ($event->token?->user_id === null || $this->tenancy->tenantKey() !== null) {
            return;
        }

        $model = $this->config->nullableString('auth.providers.' . $event->token->provider . '.model', null);

        if ($model !== null && isset(class_uses_recursive($model)[TenantScoped::class])) {
            throw InvalidClientMetadataException::invalidClientMetadata('Register with this user through a tenant-resolved endpoint.');
        }
    }

    /**
     * Return the configured client-ownership mode.
     */
    protected function clientMode(): TenancyMode
    {
        return $this->config->enum('passport.tenancy.clients', TenancyMode::class);
    }

    /**
     * Return the configured authorization-server mode.
     */
    protected function serverMode(): TenancyMode
    {
        return $this->config->enum('passport.tenancy.servers', TenancyMode::class);
    }

    /**
     * Determine whether client registrations belong to individual tenants.
     */
    protected function hasTenantOwnedClients(): bool
    {
        return $this->clientMode() === TenancyMode::Tenant;
    }

    /**
     * Validate the application-owned credentials and their database connection.
     */
    protected function validateModels(): void
    {
        $this->validateCredentialModel(Passport::token(), [TenantBoundPassportToken::class]);
        $this->validateCredentialModel(
            Passport::client(),
            [$this->hasTenantOwnedClients() ? TenantBoundPassportClient::class : SharedPassportClient::class],
        );
        $this->validateCredentialModel(Passport::consent(), [TenantBoundPassportConsent::class]);

        foreach ([Passport::authCode(), Passport::deviceCode(), Passport::refreshToken(), Passport::refreshTokenFamily()] as $model) {
            $this->validateCredentialModel($model, [TenantBoundPassportGrant::class]);
        }

        $signingKey = Passport::signingKey();

        if ($this->serverMode() === TenancyMode::Shared) {
            $traits = class_uses_recursive($signingKey);

            if (isset($traits[TenantBoundPassportSigningKey::class])
                || isset($traits[TenantBoundCredential::class])
                || isset($traits[TenantScoped::class])) {
                throw MisconfigurationException::because('Shared Passport servers require a server-owned signing key model without tenant scoping.');
            }
        }

        $this->validateConnection($signingKey);

        $pushed = Passport::pushedAuthorizationRequest();

        if ($this->serverMode() === TenancyMode::Tenant) {
            $this->validateCredentialModel($pushed, [TenantBoundPassportPushedAuthorizationRequest::class]);
        } else {
            $traits = class_uses_recursive($pushed);

            if (isset($traits[TenantBoundCredential::class]) || isset($traits[TenantScoped::class])) {
                throw MisconfigurationException::because('Shared Passport servers require a server-owned pushed authorization request model without tenant scoping.');
            }

            $this->validateConnection($pushed);
        }
    }

    /**
     * Require pre-resolved tenancy and safe key publication for separate servers.
     */
    protected function validateServerMode(): void
    {
        if ($this->serverMode() !== TenancyMode::Tenant) {
            return;
        }

        if ($this->config->enum('passport.key_store', KeyStore::class) !== KeyStore::Database) {
            throw MisconfigurationException::because('Per-tenant Passport servers require passport.key_store=database.');
        }

        $key = Passport::signingKey();

        if (! isset(class_uses_recursive($key)[TenantBoundPassportSigningKey::class])) {
            throw MisconfigurationException::because('Passport signing key model [' . $key::class
                . '] must use [' . TenantBoundPassportSigningKey::class . '] for per-tenant servers.');
        }

        if ($this->config->integer('passport.key_activation_delay') <= $this->config->integer('tenancy.cache.ttl')) {
            throw MisconfigurationException::because('passport.key_activation_delay must exceed tenancy.cache.ttl so workers discover keys before activation.');
        }

        foreach ($this->app->make(DomainRoleRegistry::class)->all() as $role) {
            if ($role->resolver === 'token'
                && $this->config->string('auth.guards.' . $role->guard . '.driver') === 'passport') {
                throw MisconfigurationException::because("Passport role [{$role->name}] must resolve its tenant before token validation when passport.tenancy.servers=tenant. Use a domain, path or trusted header resolver.");
            }
        }
    }

    /**
     * Require exactly one ownership concern on a credential model.
     *
     * @param list<class-string> $concerns
     */
    protected function validateCredentialModel(Model $model, array $concerns): void
    {
        $traits = class_uses_recursive($model);

        if (! $model instanceof HasTenantAccess
            || count(array_intersect($concerns, $traits)) !== 1
            || isset($traits[TenantScoped::class])) {
            throw MisconfigurationException::because(
                'Passport model [' . $model::class . '] must implement [' . HasTenantAccess::class
                . '] and use exactly one of [' . implode(', ', $concerns) . '] without ordinary TenantScoped.',
            );
        }

        $this->validateConnection($model);
    }

    /**
     * Keep credential, tenant and key settings writes on one database.
     */
    protected function validateConnection(Model $model): void
    {
        $default = $this->config->string('database.default');

        if (($model->getConnectionName() ?? $default) !== $default) {
            throw MisconfigurationException::because(
                'Passport model [' . $model::class . '] must use database.default [' . $default . '] for tenant ownership and atomic writes.',
            );
        }
    }

    /**
     * Register credential export, purge and pre-authentication RLS boundaries.
     */
    protected function registerTablePolicies(): void
    {
        foreach ([Passport::token(), Passport::authCode(), Passport::deviceCode(), Passport::refreshToken(), Passport::refreshTokenFamily(), Passport::consent()] as $model) {
            $this->tablePolicies->register(self::class, new TenantTablePolicy(
                table: $model->getTable(),
                rlsExempt: true,
                exportExcluded: true,
                purge: $model instanceof Token || $model instanceof Consent ? PurgeStrategy::ViaModel : PurgeStrategy::Raw,
                purgeModel: $model instanceof Token || $model instanceof Consent ? $model::class : null,
            ));
        }

        $client = Passport::client();

        if ($this->hasTenantOwnedClients()) {
            $this->tablePolicies->register(self::class, new TenantTablePolicy(
                table: $client->getTable(),
                rlsExempt: true,
                purge: PurgeStrategy::ViaModel,
                purgeModel: $client::class,
            ));
        } else {
            $clientTable = $client->getTable();
            $clientKey = $client->getKeyName();

            $this->tablePolicies->registerGlobal(self::class, $clientTable);
            $this->tablePolicies->register(self::class, new TenantTablePolicy(
                table: 'oauth_client_tenant',
                purge: PurgeStrategy::Raw,
            ));
            $this->accessCache->registerTable(
                'oauth_client_tenant',
                static fn (string $tenantKey, array $row): ?string => is_string($row['client_id'] ?? null) && $row['client_id'] !== ''
                    ? self::sharedClientAccessCacheKey($tenantKey, $row['client_id'])
                    : null,
                rawPurgeColumn: 'client_id',
            );

            foreach ([
                'oauth_client_tenant',
                Passport::authCode()->getTable(),
                Passport::token()->getTable(),
                Passport::deviceCode()->getTable(),
            ] as $table) {
                $this->tablePolicies->registerGlobalReference(
                    self::class,
                    [
                        'table' => $table,
                        'columns' => ['client_id'],
                        'foreign_table' => $clientTable,
                        'foreign_columns' => [$clientKey],
                    ],
                    optional: true,
                );
            }
        }

        if ($this->serverMode() === TenancyMode::Tenant) {
            $this->tablePolicies->register(self::class, new TenantTablePolicy(
                table: Passport::pushedAuthorizationRequest()->getTable(),
                rlsExempt: true,
                exportExcluded: true,
                purge: PurgeStrategy::Raw,
            ));
            $this->tablePolicies->register(self::class, new TenantTablePolicy(
                table: Passport::signingKey()->getTable(),
                exportExcluded: true,
            ));
        } else {
            $this->tablePolicies->registerGlobal(self::class, Passport::signingKey()->getTable());
            $this->tablePolicies->registerGlobal(self::class, Passport::pushedAuthorizationRequest()->getTable());
        }
    }

    /**
     * Compose tenant checks with existing client and token authentication callbacks.
     */
    protected function configureAuthentication(): void
    {
        $clientCallback = Passport::$clientAuthenticationCallback;
        $tokenCallback = Passport::$accessTokenAuthenticationCallback;

        Passport::authenticateClientsUsing(function (Client $client) use ($clientCallback): bool {
            $tenant = $this->tenancy->tenant();

            if ($clientCallback !== null && ! $clientCallback($client)) {
                return false;
            }

            if ($tenant === null || ($client instanceof HasTenantAccess && $client->belongsToTenant($tenant))) {
                return true;
            }

            // Only a tenant-specific issuer can claim an unowned registration at first approval.
            return ! $client->exists && $client->stateless() && $client->getAttribute('tenant_id') === null
                && $client::hasGlobalScope(TenantCredentialScope::class) && $this->serverMode() === TenancyMode::Tenant;
        });

        Passport::authenticateAccessTokensUsing(function (Token $token, bool $isValid) use ($tokenCallback): bool {
            $owner = $token->getAttribute('tenant_id');

            if (! is_string($owner) || $owner === '') {
                return false;
            }

            $current = $this->tenancy->tenantKey();

            if (($current !== null && $current !== $owner)
                || ($current === null && $owner === Tenant::LANDLORD_KEY)) {
                if ($this->events->hasListeners(CrossTenantTokenAttempt::class)) {
                    $this->events->dispatch(new CrossTenantTokenAttempt($owner, $current));
                }

                return false;
            }

            if (! $isValid || ($tokenCallback !== null && ! $tokenCallback($token, $isValid))) {
                return false;
            }

            if ($current !== null) {
                // Passport already checked this client's tenant access through findActive().
                return true;
            }

            return $this->allowsCredentialTenant($owner, $token->client_id);
        });
    }

    /**
     * Determine whether a client may use a credential owned by the given tenant.
     */
    public function allowsCredentialTenant(string $owner, Client|string $client): bool
    {
        if (($current = $this->tenancy->tenantKey()) !== null) {
            // Client authentication already checked membership in the resolved tenant.
            return $current === $owner;
        }

        if ($owner === Tenant::LANDLORD_KEY) {
            return false;
        }

        $role = $this->tenancy->currentRole();
        $central = $this->serverMode() === TenancyMode::Shared
            && RequestContext::getOrNull()?->attributes->get(AllowCredentialTenant::ATTRIBUTE) === true;

        if (! $central && ($role?->resolver !== 'token'
            || $this->config->string('auth.guards.' . $role->guard . '.driver') !== 'passport')) {
            return false;
        }

        $tenant = $this->tenants->findByKey($owner);
        $client = $client instanceof Client ? $client : $this->app->make(ClientRepository::class)->find($client);

        return $tenant !== null && $tenant->isActive()
            && $client instanceof HasTenantAccess && $client->belongsToTenant($tenant);
    }

    /**
     * Carry trusted tenant ownership through consent, refresh and browser cookies.
     */
    protected function configureAuthorization(): void
    {
        $bindingCallback = Passport::$cookieBindingCallback;
        Passport::inheritGrantAttributes(array_values(array_unique([...Passport::$inheritedGrantAttributes, 'tenant_id'])));

        Passport::bindCookiesUsing(fn (Request $request): ?string => $bindingCallback === null
            ? $this->tenancy->tenantKey()
            : json_encode([$this->tenancy->tenantKey(), $bindingCallback($request)], JSON_THROW_ON_ERROR));
    }
}
