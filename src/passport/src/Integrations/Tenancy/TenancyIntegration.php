<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy;

use Closure;
use Hypervel\Auth\AuthConfig;
use Hypervel\Container\Container;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Foundation\CachesRoutes;
use Hypervel\Contracts\Http\Kernel as KernelContract;
use Hypervel\Contracts\Routing\Registrar;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Middleware\FrameGuard;
use Hypervel\Http\Request;
use Hypervel\Passport\AccessToken;
use Hypervel\Passport\AuthCode;
use Hypervel\Passport\Client;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Consent;
use Hypervel\Passport\Contracts\ServerSettingsResolver;
use Hypervel\Passport\DeviceCode;
use Hypervel\Passport\Enums\KeyStore;
use Hypervel\Passport\Enums\TenancyMode;
use Hypervel\Passport\Events\AuthorizationApproved;
use Hypervel\Passport\Events\AuthorizationUserResolved;
use Hypervel\Passport\Events\ClientMetadataValidated;
use Hypervel\Passport\Exceptions\InvalidClientMetadataException;
use Hypervel\Passport\Http\Controllers\DeviceCodeController;
use Hypervel\Passport\Http\Middleware\EnsureClientIsResourceOwner;
use Hypervel\Passport\Integrations\Tenancy\Concerns\ParsesPassportSettings;
use Hypervel\Passport\Integrations\Tenancy\Concerns\SharedPassportClient;
use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportClient;
use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportConsent;
use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportGrant;
use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportPushedAuthorizationRequest;
use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportSigningKey;
use Hypervel\Passport\Integrations\Tenancy\Concerns\TenantBoundPassportToken;
use Hypervel\Passport\Integrations\Tenancy\Http\Controllers\AuthorizationController as SharedAuthorizationController;
use Hypervel\Passport\Integrations\Tenancy\Http\Controllers\DeviceUserCodeController as SharedDeviceUserCodeController;
use Hypervel\Passport\Integrations\Tenancy\Http\Middleware\AllowCredentialTenant;
use Hypervel\Passport\Integrations\Tenancy\Jobs\ProvisionPassportKeys;
use Hypervel\Passport\Integrations\Tenancy\Models\SharedClient;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantAuthCode;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantClient;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantConsent;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantDeviceCode;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantPushedAuthorizationRequest;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantRefreshToken;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantRefreshTokenFamily;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantSigningKey;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantToken;
use Hypervel\Passport\Passport;
use Hypervel\Passport\PassportCache;
use Hypervel\Passport\PushedAuthorizationRequest;
use Hypervel\Passport\RefreshToken;
use Hypervel\Passport\RefreshTokenFamily;
use Hypervel\Passport\RouteRegistrar;
use Hypervel\Passport\SigningKey;
use Hypervel\Passport\SigningKeyRepository;
use Hypervel\Passport\Token;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Routing\Router;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Cache\TenantAccessCache;
use Hypervel\Tenancy\Concerns\TenantBoundCredential;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\TenantImportFinalizer;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Events\CrossTenantTokenAttempt;
use Hypervel\Tenancy\Events\TenantCreated;
use Hypervel\Tenancy\Events\TenantImported;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Http\Middleware\ResolveTenantFromToken;
use Hypervel\Tenancy\Models\Scopes\TenantCredentialScope;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\TokenTenantBinding;
use Hypervel\Tenancy\Support\ConfigurationValidator;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use InvalidArgumentException;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ServerRequestInterface;

use function array_intersect;
use function array_key_exists;
use function count;
use function implode;
use function is_string;
use function json_encode;
use function trim;

class TenancyIntegration
{
    use ParsesPassportSettings;

    /**
     * Create the Passport tenancy integration.
     */
    public function __construct(
        protected Application $app,
        protected Repository $config,
        protected Dispatcher $events,
        protected Router $router,
        protected KernelContract $kernel,
        protected TenancyManager $tenancy,
        protected TenantRepository $tenants,
        protected TokenTenantBinding $binding,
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
     * Select stock tenant models where the application has not supplied custom models.
     */
    #[BootOnly]
    public static function selectDefaultModels(Repository $config): void
    {
        if (Passport::clientModel() === Client::class) {
            Passport::useClientModel(
                $config->enum('passport.tenancy.clients', TenancyMode::class) === TenancyMode::Tenant
                    ? TenantClient::class
                    : SharedClient::class,
            );
        }

        if (Passport::tokenModel() === Token::class) {
            Passport::useTokenModel(TenantToken::class);
        }

        if (Passport::authCodeModel() === AuthCode::class) {
            Passport::useAuthCodeModel(TenantAuthCode::class);
        }

        if (Passport::deviceCodeModel() === DeviceCode::class) {
            Passport::useDeviceCodeModel(TenantDeviceCode::class);
        }

        if (Passport::refreshTokenModel() === RefreshToken::class) {
            Passport::useRefreshTokenModel(TenantRefreshToken::class);
        }

        if (Passport::refreshTokenFamilyModel() === RefreshTokenFamily::class) {
            Passport::useRefreshTokenFamilyModel(TenantRefreshTokenFamily::class);
        }

        if (Passport::consentModel() === Consent::class) {
            Passport::useConsentModel(TenantConsent::class);
        }

        if ($config->enum('passport.tenancy.servers', TenancyMode::class) === TenancyMode::Tenant) {
            if (Passport::signingKeyModel() === SigningKey::class) {
                Passport::useSigningKeyModel(TenantSigningKey::class);
            }

            if (Passport::pushedAuthorizationRequestModel() === PushedAuthorizationRequest::class) {
                Passport::usePushedAuthorizationRequestModel(TenantPushedAuthorizationRequest::class);
            }
        }
    }

    /**
     * Register Passport's shared authorization server routes alongside path-resolved tenant flows.
     */
    public static function registerSharedServerRoutes(
        string $role = 'oauth',
        ?string $path = null,
        ?string $tenantPrefix = null,
    ): void {
        $app = Container::getInstance();

        if ($app instanceof CachesRoutes && $app->routesAreCached()) {
            return;
        }

        $router = $app->make(Registrar::class);
        $config = $app->make(Repository::class);
        $routes = $app->make(RouteRegistrar::class);
        $path = trim($path ?? $config->string('passport.path'), '/');
        $tenantPrefix = trim($tenantPrefix ?? ('{' . $config->string('tenancy.resolvers.path.parameter') . '}'), '/');
        $tenantPath = $path === '' ? $tenantPrefix : "{$tenantPrefix}/{$path}";
        $allowRegistration = $config->enum('passport.tenancy.clients', TenancyMode::class) === TenancyMode::Shared;

        $routes->forMetadata();

        $router->group(['as' => 'passport.', 'prefix' => $path], static function () use ($router, $routes, $role, $allowRegistration): void {
            $routes->forProtocol(
                throttle: 'throttle:passport-central',
                introspectMiddleware: ['tenancy.credential-tenant'],
                registrationMiddleware: ['tenancy.credential-tenant'],
                allowRegistration: $allowRegistration,
            );

            $router->get('/authorize', SharedAuthorizationController::class)
                ->defaults('role', $role)
                ->middleware(['web', FrameGuard::class])
                ->name('authorizations.authorize');

            $router->post('/authorize', SharedAuthorizationController::class)
                ->defaults('role', $role)
                ->name('authorizations.store');

            if (Passport::$deviceCodeGrantEnabled) {
                $router->get('/device', SharedDeviceUserCodeController::class)
                    ->defaults('role', $role)
                    ->middleware(['web', FrameGuard::class, 'throttle:passport-central'])
                    ->name('device');
            }
        });

        $router->group([
            'prefix' => $tenantPath,
            'middleware' => ["tenancy.resolve:{$role}", 'tenancy.require'],
        ], static function () use ($router, $routes): void {
            $routes->forAuthorizeEndpoint('tenancy.passport.authorizations.authorize');

            if (Passport::$deviceCodeGrantEnabled) {
                $router->post('/device/code', DeviceCodeController::class)
                    ->middleware('throttle:passport')
                    ->name('tenancy.passport.device.code');
            }

            $router->group(['as' => 'passport.'], static function () use ($routes): void {
                $routes->forAuthorization();
            });
        });
    }

    /**
     * Register Passport tenancy bindings, listeners, middleware, and booted initialization.
     */
    #[BootOnly]
    public function boot(): void
    {
        Passport::useTenancyIntegration($this);
        $this->app->singleton(PassportCache::class, TenantPassportCache::class);
        $this->app->tag([PassportTokenTenantSource::class], TokenTenantSource::TAG);

        $this->router->aliasMiddleware('tenancy.credential-tenant', AllowCredentialTenant::class);
        $this->kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, AllowCredentialTenant::class);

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

            $this->initialize();
        });

        if ($this->serverMode() === TenancyMode::Tenant) {
            $this->app->singletonIf(ServerSettingsResolver::class, TenantPassportServerSettings::class);
            $this->app->singletonIf(SigningKeyRepository::class, TenantSigningKeyRepository::class);
            $this->app->tag(FinalizePassportKeys::class, TenantImportFinalizer::TAG);
            $this->events->listen(TenantCreated::class, function (TenantCreated $event): void {
                $this->app->make(self::class)->provisionKeys($event);
            });
        }
    }

    /**
     * Validate models, register table policies, and order machine-token middleware after boot.
     */
    #[BootOnly]
    public function initialize(): void
    {
        $this->validateModels();
        $this->validateServerMode();

        if (Passport::cacheEnabled($this->config)) {
            $this->validator->validateCredentialCache('passport');
        }

        $this->registerTablePolicies();
        $this->kernel->addToMiddlewarePriorityBefore(
            ResolveTenantFromToken::class,
            EnsureClientIsResourceOwner::class,
        );
    }

    /**
     * Queue key generation for the event's tenant.
     *
     * Only creation uses the queue automatically. Imports need their keys before activation.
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

        if ($tenant === null || ! $tenant->isActive()
            || ! $event->user instanceof HasTenantAccess || ! $event->user->belongsToTenant($tenant)) {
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
            || ($event->attributes['tenant_id'] ?? null) !== $tenant->getTenantKey()
            || ! $event->user instanceof HasTenantAccess || ! $event->user->belongsToTenant($tenant)) {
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

        $provider = $event->token->provider;
        $model = $provider === null ? null : AuthConfig::providerModel($this->config, $provider);

        if ($model !== null && isset(class_uses_recursive($model)[TenantScoped::class])) {
            throw InvalidClientMetadataException::invalidClientMetadata('Register with this user through a tenant-resolved endpoint.');
        }
    }

    private function guardDriver(string $guard): string
    {
        return AuthConfig::guardString($this->config, $guard, 'driver')
            ?? throw new InvalidArgumentException("Configure a driver for auth guard [{$guard}].");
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
                && $this->guardDriver($role->guard) === 'passport') {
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
     * Determine whether the current request may use the given client.
     */
    public function allowsClient(Client $client): bool
    {
        $tenant = $this->tenancy->tenant();

        if ($tenant === null || ($client instanceof HasTenantAccess && $client->belongsToTenant($tenant))) {
            return true;
        }

        // Only a tenant-specific issuer can claim an unowned registration at first approval.
        return ! $client->exists && $client->stateless() && $client->getAttribute('tenant_id') === null
            && $client::hasGlobalScope(TenantCredentialScope::class) && $this->serverMode() === TenancyMode::Tenant;
    }

    /**
     * Determine whether the current request may authenticate with the given access token.
     */
    public function allowsAccessToken(Token $token, bool $isValid): bool
    {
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

        if (! $isValid) {
            return false;
        }

        if ($current !== null) {
            // Passport already checked this client's tenant access through findActive().
            return true;
        }

        return $this->allowsCredentialTenant($owner, $token->client_id);
    }

    /**
     * Determine whether the authenticated client may inspect the given credential's metadata.
     */
    public function allowsIntrospection(Client $client, Token|RefreshToken $token): bool
    {
        $owner = $token->getAttribute('tenant_id');

        return is_string($owner) && $owner !== '' && $this->allowsCredentialTenant($owner, $client);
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
            || $this->guardDriver($role->guard) !== 'passport')) {
            return false;
        }

        $tenant = $this->tenants->findByKey($owner);
        $client = $client instanceof Client ? $client : $this->app->make(ClientRepository::class)->find($client);

        return $tenant !== null && $tenant->isActive()
            && $client instanceof HasTenantAccess && $client->belongsToTenant($tenant);
    }

    /**
     * Determine whether the authenticated user may receive a tenant-scoped API cookie.
     */
    public function allowsUser(?Authenticatable $user): bool
    {
        if ($user === null) {
            return false;
        }

        $tenant = $this->tenancy->tenant();

        if ($tenant === null) {
            return true;
        }

        return $user instanceof HasTenantAccess && $user->belongsToTenant($tenant);
    }

    /**
     * Compute the tenant-scoped API cookie binding value.
     *
     * @param null|(Closure(Request): ?string) $callback
     */
    public function cookieBinding(Request $request, ?Closure $callback): ?string
    {
        $tenantKey = $this->tenancy->tenantKey();

        return $callback === null
            ? $tenantKey
            : json_encode([$tenantKey, $callback($request)], JSON_THROW_ON_ERROR);
    }

    /**
     * Return the current bearer-validation cache scope.
     */
    public function bearerCacheScope(Request $request): string
    {
        $role = $this->tenancy->currentRole();

        return $this->userCacheScope(
            $role?->resolver === 'token'
                && $this->guardDriver($role->guard) === 'passport'
                ? $role->guard
                : '',
            $request,
        );
    }

    /**
     * Return the current user- or client-cache scope for the given Passport guard.
     */
    public function userCacheScope(string $guardName, Request $request): string
    {
        if ($this->tenancy->tenantKey() === null
            && $request->attributes->get(AllowCredentialTenant::ATTRIBUTE) === true) {
            return 'central:credential-tenant';
        }

        return $this->binding->userCacheScope($guardName);
    }

    /**
     * Return the owner tenant scope to seed after token-role discovery succeeds.
     */
    public function discoveryOwnerScope(AccessToken|ServerRequestInterface $source, ?string $guardName = null): ?string
    {
        if ($this->tenancy->tenantKey() !== null) {
            return null;
        }

        $role = $this->tenancy->currentRole();

        if ($role?->resolver !== 'token') {
            return null;
        }

        if ($guardName !== null) {
            if ($role->guard !== $guardName) {
                return null;
            }
        } elseif ($this->guardDriver($role->guard) !== 'passport') {
            return null;
        }

        $tokenId = $source instanceof AccessToken
            ? ($source->toArray()['oauth_access_token_id'] ?? null)
            : $source->getAttribute('oauth_access_token_id');

        if (! is_string($tokenId) || $tokenId === '') {
            return null;
        }

        $owner = Passport::tokenModel()::findToken($tokenId)?->getAttribute('tenant_id');

        return $this->binding->discoveryOwnerScope(
            is_string($owner) && $owner !== '' ? $owner : null,
            $role->guard,
        );
    }
}
