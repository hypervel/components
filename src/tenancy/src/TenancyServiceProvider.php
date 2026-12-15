<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Closure;
use Hypervel\Auth\EloquentUserProvider;
use Hypervel\Broadcasting\Broadcasters\AuthorizedChannel;
use Hypervel\Broadcasting\Broadcasters\Broadcaster;
use Hypervel\Broadcasting\BroadcastManager;
use Hypervel\Bus\DispatchLockContext;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\CacheManager;
use Hypervel\Cache\ModelCacheCoordinator;
use Hypervel\Cache\RedisStore;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcher;
use Hypervel\Contracts\Filesystem\Filesystem;
use Hypervel\Contracts\Http\Kernel as KernelContract;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Contracts\Routing\UrlGenerator as FrameworkUrlGenerator;
use Hypervel\Contracts\Security\SecurityEvent;
use Hypervel\Core\Events\BeforeMainServerStart;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Events\MigrationEnded;
use Hypervel\Database\Events\MigrationsEnded;
use Hypervel\Database\Events\MigrationsStarted;
use Hypervel\Database\PdoConnection;
use Hypervel\Doctor\Doctor;
use Hypervel\Filesystem\FilesystemManager;
use Hypervel\Http\Middleware\HandleCors;
use Hypervel\Http\Middleware\TrustHosts;
use Hypervel\Http\Request;
use Hypervel\Log\Listeners\LogSecurityEvent;
use Hypervel\Oidc\OidcServiceProvider;
use Hypervel\Passport\PassportServiceProvider;
use Hypervel\Queue\Queue;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Routing\Router;
use Hypervel\Saloon\SaloonServiceProvider;
use Hypervel\Session\Middleware\StartSession;
use Hypervel\Support\ServiceProvider;
use Hypervel\Tenancy\Broadcasting\TenantChannelPrefixer;
use Hypervel\Tenancy\Cache\TenancyCache;
use Hypervel\Tenancy\Cache\TenantCacheStore;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Console\ActivateTenantCommand;
use Hypervel\Tenancy\Console\ActivateTenantDomainCommand;
use Hypervel\Tenancy\Console\AddTenantDomainCommand;
use Hypervel\Tenancy\Console\ArchiveTenantCommand;
use Hypervel\Tenancy\Console\AuthorizeEarlyPurgeCommand;
use Hypervel\Tenancy\Console\ChangeTenantDomainTypeCommand;
use Hypervel\Tenancy\Console\CheckTenantDomainsCommand;
use Hypervel\Tenancy\Console\CreateTenantCommand;
use Hypervel\Tenancy\Console\DisableTenantDomainCommand;
use Hypervel\Tenancy\Console\EnableTenantDomainCommand;
use Hypervel\Tenancy\Console\ExplainHostCommand;
use Hypervel\Tenancy\Console\ExportTenantCommand;
use Hypervel\Tenancy\Console\ImportTenantCommand;
use Hypervel\Tenancy\Console\InstallCommand;
use Hypervel\Tenancy\Console\ListTenantDomainsCommand;
use Hypervel\Tenancy\Console\ListTenantsCommand;
use Hypervel\Tenancy\Console\MakePrimaryTenantDomainCommand;
use Hypervel\Tenancy\Console\PruneCredentialsCommand;
use Hypervel\Tenancy\Console\PurgeTenantCommand;
use Hypervel\Tenancy\Console\RebaseTenantDomainsCommand;
use Hypervel\Tenancy\Console\RemoveTenantDomainCommand;
use Hypervel\Tenancy\Console\RenameTenantDomainCommand;
use Hypervel\Tenancy\Console\RestoreTenantCommand;
use Hypervel\Tenancy\Console\RlsCommand;
use Hypervel\Tenancy\Console\RunForTenantsCommand;
use Hypervel\Tenancy\Console\SchemaCheckCommand;
use Hypervel\Tenancy\Console\SuspendTenantCommand;
use Hypervel\Tenancy\Console\TenantMaintenanceCommand;
use Hypervel\Tenancy\Console\ValidateTenantDomainCommand;
use Hypervel\Tenancy\Console\VerifyTenantDomainCommand;
use Hypervel\Tenancy\Contracts\DnsResolver;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Contracts\TenantHeaderTrust;
use Hypervel\Tenancy\Database\Archive\TenantDomainTransformer;
use Hypervel\Tenancy\Database\Archive\TenantRootTransformer;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Database\Graph\WarnOnUnclassifiedTablesAfterMigrate;
use Hypervel\Tenancy\Database\Rls\RlsSessionConfigurator;
use Hypervel\Tenancy\Database\Schema\TenancyBlueprints;
use Hypervel\Tenancy\Doctor\Diagnostics\TenantDataOperationQueueIsValid;
use Hypervel\Tenancy\Doctor\Diagnostics\TenantExportStorageIsValid;
use Hypervel\Tenancy\Doctor\Diagnostics\TenantSchemaIsValid;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Events\CrossTenantSessionAttempt;
use Hypervel\Tenancy\Events\CrossTenantTokenAttempt;
use Hypervel\Tenancy\Events\ImpersonationRejected;
use Hypervel\Tenancy\Events\SessionHandoffRejected;
use Hypervel\Tenancy\Events\TenantEarlyPurgeAuthorized;
use Hypervel\Tenancy\Events\UntrustedTenantHeaderAttempt;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Filesystem\TenantFilesystemDriver;
use Hypervel\Tenancy\Http\Middleware\BypassTenancy;
use Hypervel\Tenancy\Http\Middleware\CheckTenantMaintenance;
use Hypervel\Tenancy\Http\Middleware\HandleTenantCors;
use Hypervel\Tenancy\Http\Middleware\RequireTenant;
use Hypervel\Tenancy\Http\Middleware\ResolveTenant;
use Hypervel\Tenancy\Http\Middleware\ResolveTenantFromDomain;
use Hypervel\Tenancy\Http\Middleware\ResolveTenantFromToken;
use Hypervel\Tenancy\Http\Middleware\RestrictToDomainRoles;
use Hypervel\Tenancy\Http\Middleware\VerifyTenantAccess;
use Hypervel\Tenancy\Http\Middleware\VerifyTenantSession;
use Hypervel\Tenancy\Http\TenantCorsPolicy;
use Hypervel\Tenancy\Integrations\Grpc\GrpcIntegration;
use Hypervel\Tenancy\Integrations\Oidc\OidcIntegration;
use Hypervel\Tenancy\Integrations\Passport\Http\Middleware\AllowCredentialTenant;
use Hypervel\Tenancy\Integrations\Passport\PassportIntegration;
use Hypervel\Tenancy\Integrations\Permission\PermissionIntegration;
use Hypervel\Tenancy\Integrations\Saloon\SaloonIntegration;
use Hypervel\Tenancy\Integrations\Sanctum\SanctumIntegration;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Queue\TenantJobContext;
use Hypervel\Tenancy\Resolution\DomainNormalizer;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\SurfaceMatcher;
use Hypervel\Tenancy\Resolution\TenantBindingFieldFormatter;
use Hypervel\Tenancy\Support\ConfigurationValidator;
use Hypervel\Tenancy\Support\TenancyRuntimeInitializer;
use Hypervel\Tenancy\Urls\TenantUrlGenerator;
use Hypervel\Tenancy\Validation\TenantPresenceConditions;
use Hypervel\Validation\Factory as ValidationFactory;

use function basename;
use function dirname;
use function glob;
use function is_array;
use function is_string;
use function preg_quote;
use function rtrim;
use function strtolower;

class TenancyServiceProvider extends ServiceProvider
{
    /**
     * Register tenancy services.
     */
    public function register(): void
    {
        $this->app->when(TenancyCache::class)
            ->needs(ModelCacheCoordinator::class)
            ->give(static fn (ContainerContract $app): ModelCacheCoordinator => new ModelCacheCoordinator(
                $app,
                allowStackStores: true,
                throwOnFailedWrites: true,
            ));

        $this->mergeConfigFrom(
            dirname(__DIR__) . '/config/tenancy.php',
            'tenancy',
        );

        $this->mergeConfigFrom(
            dirname(__DIR__) . '/config/filesystems.php',
            'filesystems',
        );

        $this->configureUsing(static function (ConfigRepository $config): void {
            if (! $config->has('queue.connections.tenancy-data')) {
                $redisQueue = $config->nullableArray('queue.connections.redis', null);
                $redisConnection = is_array($redisQueue)
                    && ($redisQueue['driver'] ?? null) === 'redis'
                    && is_string($redisQueue['connection'] ?? null)
                    && $redisQueue['connection'] !== ''
                        ? $redisQueue['connection']
                        : 'default';

                $config->set('queue.connections.tenancy-data', [
                    'driver' => 'redis',
                    'connection' => $redisConnection,
                    'queue' => 'tenancy-data',
                    'retry_after' => 3900,
                    'block_for' => null,
                    'after_commit' => true,
                    'outbox' => false,
                ]);
            }

            if (! $config->has('cache.stores.tenant')) {
                $redisCache = $config->nullableArray('cache.stores.redis', null);

                if (is_array($redisCache) && ($redisCache['driver'] ?? null) === 'redis') {
                    $config->set('cache.stores.tenant', [
                        'driver' => 'tenant',
                        'store' => 'redis',
                    ]);
                }
            }
        });

        $this->app->singleton(TenancyManager::class);

        $this->app->make(PermissionIntegration::class)->register();
        $this->app->make(SaloonIntegration::class)->register();
        $this->app->make(OidcIntegration::class)->register();

        $this->app->bind(
            TenantContract::class,
            static fn ($app) => $app
                ->make(TenancyManager::class)
                ->tenantOrFail(),
        );

        $this->app->singleton(
            TenantHeaderTrust::class,
            static fn ($app) => $app->make(
                $app->make('config')->string(
                    'tenancy.resolvers.header.trust',
                ),
            ),
        );

        $this->app->singleton(
            DnsResolver::class,
            static fn ($app) => $app->make(
                $app->make('config')->string(
                    'tenancy.domains.dns_resolver',
                ),
            ),
        );

        $this->registerTablePolicies(
            $this->app->make(TenantTablePolicyRegistrar::class),
        );
    }

    /**
     * Bootstrap tenancy services.
     */
    public function boot(
        GrpcIntegration $grpc,
        SanctumIntegration $sanctum,
        PassportIntegration $passport,
        OidcIntegration $oidc,
        CacheManager $cache,
        FilesystemManager $filesystems,
        TenantFilesystemDriver $tenantFilesystems,
        TenancyManager $tenancy,
        ConfigRepository $config,
        TenantCorsPolicy $cors,
        SurfaceMatcher $surfaces,
        DomainNormalizer $domains,
        TenantRepository $tenants,
        FrameworkUrlGenerator $frameworkUrls,
        TenantUrlGenerator $tenantUrls,
        TenantBindingFieldFormatter $bindingFields,
        TenantChannelPrefixer $channels,
        TenantJobContext $jobs,
        RateLimiter $rateLimiter,
        EventDispatcher $events,
        Router $router,
        KernelContract $kernel,
    ): void {
        $this->app->booted(function () use ($router): void {
            $this->app->make(ConfigurationValidator::class)->validate();
            $this->registerRoleMiddlewareGroups(
                $router,
                $this->app->make(DomainRoleRegistry::class),
            );

            if ($this->app->make(ConfigRepository::class)->boolean('tenancy.rls.enabled')) {
                PdoConnection::configureSessionUsing(
                    $this->app->make(RlsSessionConfigurator::class),
                );
            }
        });
        $this->app->booted(fn () => $this->app->make(TenancyRuntimeInitializer::class)->initialize());

        $events->listen(BeforeMainServerStart::class, function (): void {
            $domain = $this->app->make(SurfaceMatcher::class)->landlordRegistrableDomain();

            if ($domain !== null) {
                $this->app->make(TenantRepository::class)->ensureLandlordDomainIsAvailable($domain);
            }
        });

        $events->listen([
            CrossTenantSessionAttempt::class,
            CrossTenantTokenAttempt::class,
            ImpersonationRejected::class,
            SessionHandoffRejected::class,
            TenantEarlyPurgeAuthorized::class,
            UntrustedTenantHeaderAttempt::class,
        ], function (SecurityEvent $event): void {
            $this->app->make(LogSecurityEvent::class)->handle($event);
        });

        $grpc->boot();
        $sanctum->boot();
        $passport->boot();
        $this->registerCacheDriver($cache, $tenancy);
        $this->registerFilesystemDriver(
            $filesystems,
            $tenantFilesystems,
        );
        TenancyBlueprints::register();
        $this->registerMiddleware($router, $kernel);

        if (TenancyManager::shouldRegisterRoutes()) {
            $tenancy->routes();
        }

        $this->registerSessionCookieConfiguration($tenancy, $config);
        $this->registerTrustedHostResolver($surfaces, $domains, $tenants);
        $this->registerUrlResolvers(
            $frameworkUrls,
            $tenancy,
            $config,
            $tenantUrls,
            $bindingFields,
        );
        $this->registerBroadcasting($channels);
        $this->registerQueueContext($jobs, $tenancy);
        $this->registerValidationPresenceConditions();
        $this->registerAuthCacheKeyResolver($tenancy);
        $rateLimiter->resolveKeyScopeUsing(
            // Every named, non-global limiter partitions by tenant, so the
            // limiter name does not change the scope.
            static fn (string $limiterName): ?string => $tenancy->tenantKey(),
        );
        HandleCors::resolveConfigUsing(
            static fn (Request $request): array => $cors
                ->forHostRequest($request),
        );

        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->registerMigrationSchemaWarning($events);
        $this->registerDoctorDiagnostics();

        Coroutine::afterCreated(static function () use ($tenancy): void {
            if (CoroutineContext::has(Coroutine::DETACHED_CONTEXT_KEY)) {
                return;
            }

            $parentCoroutineId = Coroutine::parentId();

            if ($parentCoroutineId > 0) {
                $tenancy->inheritFromParent($parentCoroutineId);
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                ActivateTenantCommand::class,
                ActivateTenantDomainCommand::class,
                AddTenantDomainCommand::class,
                ArchiveTenantCommand::class,
                AuthorizeEarlyPurgeCommand::class,
                ChangeTenantDomainTypeCommand::class,
                CheckTenantDomainsCommand::class,
                CreateTenantCommand::class,
                DisableTenantDomainCommand::class,
                EnableTenantDomainCommand::class,
                ExplainHostCommand::class,
                ExportTenantCommand::class,
                ImportTenantCommand::class,
                InstallCommand::class,
                ListTenantDomainsCommand::class,
                ListTenantsCommand::class,
                MakePrimaryTenantDomainCommand::class,
                PruneCredentialsCommand::class,
                PurgeTenantCommand::class,
                RebaseTenantDomainsCommand::class,
                RemoveTenantDomainCommand::class,
                RenameTenantDomainCommand::class,
                RestoreTenantCommand::class,
                RlsCommand::class,
                RunForTenantsCommand::class,
                SchemaCheckCommand::class,
                SuspendTenantCommand::class,
                TenantMaintenanceCommand::class,
                ValidateTenantDomainCommand::class,
                VerifyTenantDomainCommand::class,
            ]);

            $this->publishes([
                dirname(__DIR__) . '/config/tenancy.php' => config_path(
                    'tenancy.php',
                ),
            ], 'tenancy-config');

            $this->publishesMigrations([
                dirname(__DIR__)
                . '/database/publish/2026_07_23_000600_add_tenant_id_to_notifications_table.php' => database_path(
                    'migrations/2026_07_23_000600_add_tenant_id_to_notifications_table.php',
                ),
            ], 'tenancy-notification-migrations');

            $this->publishesMigrations([
                dirname(__DIR__)
                . '/database/publish/2026_07_23_000700_create_tenant_bound_personal_access_tokens_table.php' => database_path(
                    'migrations/2026_07_23_000700_create_tenant_bound_personal_access_tokens_table.php',
                ),
            ], 'tenancy-sanctum-migrations');

            $this->app->booted(function () use ($passport, $oidc): void {
                if ($this->app->providerIsLoaded(SaloonServiceProvider::class)) {
                    $this->publishesMigrations([
                        dirname(__DIR__) . '/database/saloon/2026_10_25_000000_create_oauth_accounts_table.php' => database_path(
                            'migrations/2026_10_25_000000_create_oauth_accounts_table.php',
                        ),
                    ], 'tenancy-saloon-migrations');
                }

                if (! $this->app->providerIsLoaded(PassportServiceProvider::class)) {
                    return;
                }

                $paths = [];

                foreach ($passport->migrationPaths() as $directory) {
                    foreach (glob($directory . '/*.php') as $file) {
                        $paths[$file] = database_path('migrations/' . basename($file));
                    }
                }

                $this->publishesMigrations($paths, 'tenancy-passport-migrations');

                if ($this->app->providerIsLoaded(OidcServiceProvider::class)) {
                    $paths = [];

                    foreach ($oidc->migrationPaths() as $file) {
                        $paths[$file] = database_path('migrations/' . basename($file));
                    }

                    $this->publishesMigrations($paths, 'tenancy-oidc-migrations');
                }
            });
        }

        $this->registerSchedule($config);
    }

    /**
     * Get configuration arrays whose entries should be merged by name.
     *
     * @return array<int, string>
     */
    protected function mergeableOptions(string $name): array
    {
        return $name === 'filesystems' ? ['disks'] : [];
    }

    /**
     * Register the table policies and global tables owned by the tenancy package.
     */
    protected function registerTablePolicies(
        TenantTablePolicyRegistrar $policies,
    ): void {
        $this->app->booted(function () use ($policies): void {
            $model = $this->app->make(ConfigRepository::class)->string('tenancy.access_grants.model');
            $policies->register(
                self::class,
                new TenantTablePolicy(
                    table: (new $model)->getTable(),
                    purge: PurgeStrategy::ViaModel,
                    purgeModel: $model,
                    optional: true,
                ),
            );
        });

        $policies->register(
            self::class,
            new TenantTablePolicy(
                table: 'tenants',
                rlsExempt: true,
                transformer: TenantRootTransformer::class,
            ),
        );
        $policies->register(
            self::class,
            new TenantTablePolicy(
                table: 'tenant_domains',
                rlsExempt: true,
                transformer: TenantDomainTransformer::class,
                purge: PurgeStrategy::ViaModel,
                purgeModel: TenantDomain::class,
            ),
        );
        $policies->register(
            self::class,
            new TenantTablePolicy(
                table: 'session_handoff_tokens',
                exportExcluded: true,
            ),
        );
        $policies->register(
            self::class,
            new TenantTablePolicy(
                table: 'impersonation_tokens',
                exportExcluded: true,
            ),
        );
        $policies->registerGlobal(self::class, 'tenant_purge_records');
    }

    /**
     * Register the tenant-scoped cache driver.
     */
    protected function registerCacheDriver(
        CacheManager $cache,
        TenancyManager $tenancy,
    ): void {
        $cache->extend(
            'tenant',
            static function (
                ContainerContract $container,
                array $config,
            ) use ($cache, $tenancy): CacheRepository {
                $backingName = $config['store'] ?? null;

                if (! is_string($backingName)) {
                    throw MisconfigurationException::because(
                        'the tenant cache driver must name its backing store.',
                    );
                }

                $backing = $cache->store($backingName)->getStore();

                if (
                    ! $backing instanceof ArrayStore
                    && ! $backing instanceof RedisStore
                ) {
                    throw MisconfigurationException::because(
                        'the tenant cache driver requires an array or Redis backing store.',
                    );
                }

                // Drop the backing store key so CacheManager::resolve() assigns this store's own name.
                $repositoryConfig = $config;
                unset($repositoryConfig['store']);

                return $cache->repository(
                    new TenantCacheStore(
                        $backing,
                        $tenancy,
                    ),
                    $repositoryConfig,
                );
            },
        );
    }

    /**
     * Register the tenant-scoped filesystem driver.
     */
    protected function registerFilesystemDriver(
        FilesystemManager $filesystems,
        TenantFilesystemDriver $tenantFilesystems,
    ): void {
        $filesystems->extend(
            'tenant',
            static fn (
                ContainerContract $container,
                array $config,
                ?string $name = null,
            ): Filesystem => $tenantFilesystems->create($config, $name),
        );
    }

    /**
     * Register tenant-aware session cookie configuration.
     */
    protected function registerSessionCookieConfiguration(
        TenancyManager $tenancy,
        ConfigRepository $config,
    ): void {
        StartSession::configureSessionCookieUsing(
            static function (
                Request $request,
                array $cookie,
            ) use ($tenancy, $config): array {
                $role = $tenancy->currentRole();

                if ($role?->session === null) {
                    return $cookie;
                }

                $cookie['domain'] = $role->session === 'platform'
                    && $config->string('tenancy.session.mode') === 'shared'
                        ? $config->nullableString('tenancy.session.platform_cookie_domain')
                        : '';

                return $cookie;
            },
        );
    }

    /**
     * Register tenant-aware trusted host resolution.
     */
    protected function registerTrustedHostResolver(
        SurfaceMatcher $surfaces,
        DomainNormalizer $domains,
        TenantRepository $tenants,
    ): void {
        TrustHosts::resolveHostsUsing(
            static function (Request $request) use (
                $surfaces,
                $domains,
                $tenants,
            ): array {
                $requestHost = $request->getHost();
                $hostname = strtolower(rtrim($requestHost, '.'));

                if ($surfaces->match($hostname) !== null) {
                    return ['^' . preg_quote($requestHost, '/') . '$'];
                }

                try {
                    $hostname = $domains
                        ->normalize($hostname)
                        ->hostname;
                } catch (InvalidDomainException) {
                    return [];
                }

                if ($tenants->findByHostname($hostname) === null) {
                    return [];
                }

                return ['^' . preg_quote($requestHost, '/') . '$'];
            },
        );
    }

    /**
     * Register lazy tenant URL policy.
     */
    protected function registerUrlResolvers(
        FrameworkUrlGenerator $frameworkUrls,
        TenancyManager $tenancy,
        ConfigRepository $config,
        TenantUrlGenerator $tenantUrls,
        TenantBindingFieldFormatter $bindingFields,
    ): void {
        $frameworkUrls->resolveOriginUsing(static function () use (
            $tenancy,
            $config,
            $tenantUrls,
        ): ?string {
            if (RequestContext::getOrNull() !== null) {
                return null;
            }

            $tenant = $tenancy->tenant();

            if ($tenant === null) {
                return null;
            }

            $originRole = $config->nullableString('tenancy.urls.origin_role');

            $role = $tenant->isLandlord()
                ? DomainRole::LANDLORD_NAME
                : $originRole;

            if ($role === null) {
                return null;
            }

            return $tenantUrls->url($tenant, $role, '');
        });

        $frameworkUrls->resolveDefaultsUsing(static function () use (
            $tenancy,
            $config,
            $bindingFields,
        ): ?array {
            if (RequestContext::getOrNull() !== null) {
                return null;
            }

            $tenant = $tenancy->tenant();

            if (
                ! $tenant instanceof Tenant
                || $tenant->isLandlord()
                || $config->nullableString('tenancy.urls.origin_role') !== null
            ) {
                return null;
            }

            $parameter = $config->string(
                'tenancy.resolvers.path.parameter',
            );
            return $bindingFields->routeDefaults($tenant, $parameter);
        });
    }

    /**
     * Register tenant-aware broadcast channel formatting and authorization.
     */
    protected function registerBroadcasting(
        TenantChannelPrefixer $prefixer,
    ): void {
        Broadcaster::formatChannelsUsing(
            static fn (array $channels): array => $prefixer->format($channels),
        );
        Broadcaster::authorizeChannelsUsing(
            static fn (
                Request $request,
                string $channel,
            ): ?AuthorizedChannel => $prefixer->authorize($channel),
        );
        BroadcastManager::appendDefaultRouteMiddleware(
            'tenancy.resolve-domain:optional',
            'tenancy.session',
            'tenancy.access:optional',
        );
    }

    /**
     * Register tenant context transport and lock scoping for queued jobs.
     */
    protected function registerQueueContext(
        TenantJobContext $jobs,
        TenancyManager $tenancy,
    ): void {
        Queue::createPayloadUsing(
            static fn (
                ?string $connection,
                ?string $queue,
                array $payload,
            ): array => $jobs->filterPayload($connection, $queue, $payload),
        );

        // Register frame isolation first so its restorer unwinds even when tenant lookup or
        // TenantContextRestored throws, keeping failed-job callbacks isolated from the caller.
        Queue::establishJobContextUsing($jobs->isolate(...));
        Queue::establishJobContextUsing(static function (Job $job) use ($jobs): null {
            $jobs->establish($job);

            return null;
        });
        Queue::resolveJobLockScopeUsing($jobs->resolveLockScope(...));

        DispatchLockContext::captureReleaseContextUsing(
            static function () use ($tenancy): ?Closure {
                $state = $tenancy->captureState();

                if ($state === null) {
                    return null;
                }

                return static function (Closure $release) use ($tenancy, $state): void {
                    $tenancy->pushState();

                    try {
                        $tenancy->restoreState($state);
                        $release();
                    } finally {
                        $tenancy->popState();
                    }
                };
            },
        );
    }

    /**
     * Register tenant scoping for SQL validation presence queries.
     */
    protected function registerValidationPresenceConditions(): void
    {
        $this->callAfterResolving(
            'validator',
            function (ValidationFactory $validator): void {
                $conditions = $this->app->make(TenantPresenceConditions::class);

                $validator->resolvePresenceConditionsUsing(
                    $conditions->resolve(...),
                );
            },
        );
    }

    /**
     * Configure tenant-aware auth user cache keys.
     */
    protected function registerAuthCacheKeyResolver(
        TenancyManager $tenancy,
    ): void {
        EloquentUserProvider::resolveUserCacheKeyScopeUsing(
            static function (
                string $model,
                ?Model $user,
            ) use ($tenancy): ?string {
                /** @var array<class-string<AuthenticatableContract&Model>, bool> $tenantScoped */
                static $tenantScoped = [];

                $isTenantScoped = $tenantScoped[$model] ??= isset(
                    class_uses_recursive($model)[TenantScoped::class],
                );

                if (! $isTenantScoped) {
                    return null;
                }

                if ($user !== null) {
                    $tenantKey = $user->getAttribute('tenant_id');

                    if (! is_string($tenantKey) || $tenantKey === '') {
                        throw new TenancyException(
                            "Auth cache invalidation for tenant-scoped model [{$model}] requires a non-empty [tenant_id] owner attribute. Select the owner column before an eventful write so invalidation can target the correct tenant partition.",
                        );
                    }

                    return $tenantKey;
                }

                return $tenancy->tenantKey()
                    ?? throw TenantContextMissingException::forAuthCacheKey(
                        $model,
                    );
            },
        );
    }

    /**
     * Register the post-migrate warning for unclassified database tables.
     */
    protected function registerMigrationSchemaWarning(
        EventDispatcher $events,
    ): void {
        $events->listen(
            MigrationsStarted::class,
            function (MigrationsStarted $event): void {
                $this->app
                    ->make(WarnOnUnclassifiedTablesAfterMigrate::class)
                    ->handleMigrationsStarted($event);
            },
        );
        $events->listen(
            MigrationEnded::class,
            function (MigrationEnded $event): void {
                $this->app
                    ->make(WarnOnUnclassifiedTablesAfterMigrate::class)
                    ->handleMigrationEnded($event);
            },
        );
        $events->listen(
            MigrationsEnded::class,
            function (MigrationsEnded $event): void {
                $this->app
                    ->make(WarnOnUnclassifiedTablesAfterMigrate::class)
                    ->handleMigrationsEnded($event);
            },
        );
    }

    /**
     * Register tenancy diagnostics when Hypervel Doctor is installed.
     */
    protected function registerDoctorDiagnostics(): void
    {
        if (! $this->app->bound(Doctor::class)) {
            return;
        }

        $this->app->make(Doctor::class)->diagnostics([
            TenantSchemaIsValid::class,
            TenantDataOperationQueueIsValid::class,
            TenantExportStorageIsValid::class,
        ]);
    }

    /**
     * Register package-owned scheduled maintenance.
     */
    protected function registerSchedule(ConfigRepository $config): void
    {
        $this->callAfterResolving(
            Schedule::class,
            static function (Schedule $schedule) use ($config): void {
                if ($config->boolean('tenancy.credential_pruning.enabled')) {
                    $schedule->command(PruneCredentialsCommand::class)
                        ->cron($config->string('tenancy.credential_pruning.schedule'))
                        ->onOneServer()->withoutOverlapping()->runInBackground();
                }

                if ($config->boolean('tenancy.domains.checks.enabled')) {
                    $schedule->command(CheckTenantDomainsCommand::class)
                        ->cron($config->string('tenancy.domains.checks.schedule'))
                        ->onOneServer()->withoutOverlapping()->runInBackground();
                }
            },
        );
    }

    /**
     * Register tenancy middleware aliases and ordering.
     */
    protected function registerMiddleware(
        Router $router,
        KernelContract $kernel,
    ): void {
        $router->aliasMiddleware('tenancy.resolve', ResolveTenant::class);
        $router->aliasMiddleware(
            'tenancy.resolve-domain',
            ResolveTenantFromDomain::class,
        );
        $router->aliasMiddleware(
            'tenancy.resolve-token',
            ResolveTenantFromToken::class,
        );
        $router->aliasMiddleware('tenancy.require', RequireTenant::class);
        $router->aliasMiddleware('tenancy.bypass', BypassTenancy::class);
        $router->aliasMiddleware('tenancy.credential-tenant', AllowCredentialTenant::class);
        $router->aliasMiddleware(
            'tenancy.session',
            VerifyTenantSession::class,
        );
        $router->aliasMiddleware(
            'tenancy.access',
            VerifyTenantAccess::class,
        );
        $router->aliasMiddleware(
            'tenancy.maintenance',
            CheckTenantMaintenance::class,
        );
        $router->aliasMiddleware(
            'tenancy.cors',
            HandleTenantCors::class,
        );
        $router->aliasMiddleware(
            'tenancy.roles',
            RestrictToDomainRoles::class,
        );

        $kernel->addToMiddlewarePriorityBefore(
            StartSession::class,
            ResolveTenant::class,
        );
        $kernel->addToMiddlewarePriorityAfter(
            ResolveTenant::class,
            ResolveTenantFromDomain::class,
        );
        $kernel->addToMiddlewarePriorityAfter(
            ResolveTenantFromDomain::class,
            HandleTenantCors::class,
        );
        $kernel->addToMiddlewarePriorityBefore(
            AuthenticatesRequests::class,
            AllowCredentialTenant::class,
        );
        $kernel->addToMiddlewarePriorityAfter(
            AuthenticatesRequests::class,
            ResolveTenantFromToken::class,
        );
        $kernel->addToMiddlewarePriorityAfter(
            ResolveTenantFromToken::class,
            VerifyTenantSession::class,
        );
        $kernel->addToMiddlewarePriorityAfter(
            VerifyTenantSession::class,
            RequireTenant::class,
        );
        $kernel->addToMiddlewarePriorityAfter(
            RequireTenant::class,
            VerifyTenantAccess::class,
        );
        $kernel->addToMiddlewarePriorityAfter(
            VerifyTenantAccess::class,
            CheckTenantMaintenance::class,
        );
    }

    /**
     * Register one HTTP middleware group per configured tenant role.
     */
    protected function registerRoleMiddlewareGroups(
        Router $router,
        DomainRoleRegistry $roles,
    ): void {
        foreach ($roles->all() as $role) {
            $middleware = ["tenancy.resolve:{$role->name}"];

            if ($role->resolver === 'path') {
                $middleware[] = 'tenancy.cors';
            }

            if ($role->resolver === 'token') {
                $middleware[] = 'tenancy.resolve-token';
            }

            if ($roles->bindsTenantSession($role)) {
                $middleware[] = 'tenancy.session';
            }

            if ($role->requiresTenant) {
                $middleware[] = 'tenancy.require';
                $middleware[] = 'tenancy.access';
            } else {
                $middleware[] = 'tenancy.access:optional';
            }

            $middleware[] = 'tenancy.maintenance';

            $router->middlewareGroup("tenant.{$role->name}", $middleware);
        }
    }
}
