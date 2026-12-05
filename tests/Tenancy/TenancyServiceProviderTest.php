<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Closure;
use Hypervel\Cache\Exceptions\UnsupportedModelCacheStoreException;
use Hypervel\Cache\SwooleTableManager;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests;
use Hypervel\Contracts\Console\Kernel as ConsoleKernel;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Http\Kernel as KernelContract;
use Hypervel\Core\Events\AfterWorkerStart;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\SessionConfigurator;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Http\Middleware\HandleCors;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\PermissionServiceProvider;
use Hypervel\Routing\Router;
use Hypervel\Session\Middleware\StartSession;
use Hypervel\Support\ServiceProvider;
use Hypervel\Support\Str;
use Hypervel\Telescope\Telescope;
use Hypervel\Telescope\TelescopeServiceProvider;
use Hypervel\Tenancy\Attributes\CurrentTenant;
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
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\CrossTenantSessionAttempt;
use Hypervel\Tenancy\Events\CrossTenantTokenAttempt;
use Hypervel\Tenancy\Events\ImpersonationRejected;
use Hypervel\Tenancy\Events\SessionHandoffRejected;
use Hypervel\Tenancy\Events\TenantEarlyPurgeAuthorized;
use Hypervel\Tenancy\Events\UntrustedTenantHeaderAttempt;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Http\Middleware\BypassTenancy;
use Hypervel\Tenancy\Http\Middleware\CheckTenantMaintenance;
use Hypervel\Tenancy\Http\Middleware\HandleTenantCors;
use Hypervel\Tenancy\Http\Middleware\RequireTenant;
use Hypervel\Tenancy\Http\Middleware\ResolveTenant;
use Hypervel\Tenancy\Http\Middleware\ResolveTenantFromToken;
use Hypervel\Tenancy\Http\Middleware\RestrictToDomainRoles;
use Hypervel\Tenancy\Http\Middleware\VerifyTenantAccess;
use Hypervel\Tenancy\Http\Middleware\VerifyTenantSession;
use Hypervel\Tenancy\Integrations\Passport\Http\Middleware\AllowCredentialTenant;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DenyAllTenantHeaderTrust;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Support\TenancyRuntimeInitializer;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Tenancy\UnconfiguredDnsResolver;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use Monolog\Handler\TestHandler;
use ReflectionProperty;
use Swoole\Server as SwooleServer;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

use function Hypervel\Coroutine\parallel;

class TenancyServiceProviderTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            DomainParserServiceProvider::class,
            TenancyServiceProvider::class,
        ];
    }

    public function testRecordsEachTenancySecurityEventOnce(): void
    {
        config([
            'logging.security_channel' => 'audit',
            'logging.channels.audit' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        ]);

        CrossTenantSessionAttempt::dispatch('web', 'first', 'second');
        CrossTenantTokenAttempt::dispatch('first', null);
        ImpersonationRejected::dispatch(null, null, null, 'invalid_token');
        SessionHandoffRejected::dispatch(null, null, null, 'invalid_token');
        TenantEarlyPurgeAuthorized::dispatch('first');
        UntrustedTenantHeaderAttempt::dispatch('first');

        $handler = $this->app->make('log')->channel('audit')->getHandlers()[0];
        $this->assertSame([
            CrossTenantSessionAttempt::class,
            CrossTenantTokenAttempt::class,
            ImpersonationRejected::class,
            SessionHandoffRejected::class,
            TenantEarlyPurgeAuthorized::class,
            UntrustedTenantHeaderAttempt::class,
        ], array_column(array_column($handler->getRecords(), 'context'), 'security_event'));
    }

    /**
     * Assert the provider merges its default configuration.
     */
    public function testProviderMergesDefaultConfiguration(): void
    {
        $config = $this->app->make('config');

        $this->assertSame(
            'Hypervel\Tenancy\Models\Tenant',
            $config->string('tenancy.tenant_model'),
        );
        $this->assertSame('stack', $config->string('tenancy.cache.store'));
        $this->assertSame(300, $config->integer('tenancy.scout.credentials.ttl_seconds'));
        $this->assertSame('9 2 * * *', $config->string('tenancy.credential_pruning.schedule'));
        $this->assertSame('32 * * * *', $config->string('tenancy.domains.checks.schedule'));
    }

    /**
     * Assert package configuration and optional migrations are publishable.
     */
    public function testProviderRegistersPublishGroups(): void
    {
        $this->assertSame(
            [
                dirname(__DIR__, 2)
                . '/src/tenancy/config/tenancy.php' => config_path('tenancy.php'),
            ],
            ServiceProvider::pathsToPublish(
                TenancyServiceProvider::class,
                'tenancy-config',
            ),
        );

        $this->assertSame(
            [
                dirname(__DIR__, 2)
                . '/src/tenancy/database/publish/2026_07_23_000500_create_tenant_access_grants_table.php' => database_path(
                    'migrations/2026_07_23_000500_create_tenant_access_grants_table.php',
                ),
            ],
            ServiceProvider::pathsToPublish(TenancyServiceProvider::class, 'tenancy-migrations'),
        );
        $this->assertSame(
            [
                dirname(__DIR__, 2)
                . '/src/tenancy/database/publish/2026_07_23_000600_add_tenant_id_to_notifications_table.php' => database_path(
                    'migrations/2026_07_23_000600_add_tenant_id_to_notifications_table.php',
                ),
            ],
            ServiceProvider::pathsToPublish(
                TenancyServiceProvider::class,
                'tenancy-notification-migrations',
            ),
        );

        $this->assertSame(
            [
                dirname(__DIR__, 2)
                . '/src/tenancy/database/publish/2026_07_23_000700_create_tenant_bound_personal_access_tokens_table.php' => database_path(
                    'migrations/2026_07_23_000700_create_tenant_bound_personal_access_tokens_table.php',
                ),
            ],
            ServiceProvider::pathsToPublish(
                TenancyServiceProvider::class,
                'tenancy-sanctum-migrations',
            ),
        );
    }

    /**
     * Assert package commands and maintenance schedules are registered.
     */
    public function testProviderRegistersCommandsAndSchedules(): void
    {
        $commands = $this->app->make(ConsoleKernel::class)->all();
        $packageCommands = array_filter(
            $commands,
            static fn (string $name): bool => str_starts_with(
                $name,
                'tenancy:',
            ) || str_starts_with($name, 'tenants:'),
            ARRAY_FILTER_USE_KEY,
        );
        $actual = array_map(
            static fn (SymfonyCommand $command): string => $command::class,
            $packageCommands,
        );
        $expected = [
            'tenancy:explain-host' => ExplainHostCommand::class,
            'tenancy:install' => InstallCommand::class,
            'tenancy:prune-credentials' => PruneCredentialsCommand::class,
            'tenancy:rls' => RlsCommand::class,
            'tenancy:schema:check' => SchemaCheckCommand::class,
            'tenants:activate' => ActivateTenantCommand::class,
            'tenants:archive' => ArchiveTenantCommand::class,
            'tenants:create' => CreateTenantCommand::class,
            'tenants:domains:activate' => ActivateTenantDomainCommand::class,
            'tenants:domains:add' => AddTenantDomainCommand::class,
            'tenants:domains:change-type' => ChangeTenantDomainTypeCommand::class,
            'tenants:domains:check' => CheckTenantDomainsCommand::class,
            'tenants:domains:disable' => DisableTenantDomainCommand::class,
            'tenants:domains:enable' => EnableTenantDomainCommand::class,
            'tenants:domains:list' => ListTenantDomainsCommand::class,
            'tenants:domains:make-primary' => MakePrimaryTenantDomainCommand::class,
            'tenants:domains:rebase' => RebaseTenantDomainsCommand::class,
            'tenants:domains:remove' => RemoveTenantDomainCommand::class,
            'tenants:domains:rename' => RenameTenantDomainCommand::class,
            'tenants:domains:validate' => ValidateTenantDomainCommand::class,
            'tenants:domains:verify' => VerifyTenantDomainCommand::class,
            'tenants:export' => ExportTenantCommand::class,
            'tenants:import' => ImportTenantCommand::class,
            'tenants:list' => ListTenantsCommand::class,
            'tenants:maintenance' => TenantMaintenanceCommand::class,
            'tenants:purge' => PurgeTenantCommand::class,
            'tenants:purge:authorize-early' => AuthorizeEarlyPurgeCommand::class,
            'tenants:restore' => RestoreTenantCommand::class,
            'tenants:run' => RunForTenantsCommand::class,
            'tenants:suspend' => SuspendTenantCommand::class,
        ];
        ksort($actual);
        ksort($expected);

        $this->assertSame($expected, $actual);

        $events = $this->tenancyEvents();

        $this->assertCount(2, $events);
        $this->assertSame('9 2 * * *', $events[0]->expression);
        $this->assertSame('tenancy:prune-credentials', $events[0]->command);
        $this->assertSame('32 * * * *', $events[1]->expression);

        foreach ($events as $event) {
            $this->assertTrue($event->runInBackground);
            $this->assertTrue($event->onOneServer);
            $this->assertTrue($event->withoutOverlapping);
        }
    }

    /**
     * Assert schedule cron expressions come from package configuration.
     */
    public function testScheduleCronExpressionsAreConfigurable(): void
    {
        $this->app->make('config')->set([
            'tenancy.credential_pruning.schedule' => '5 3 * * 2',
            'tenancy.domains.checks.schedule' => '15 */4 * * *',
        ]);

        $events = $this->tenancyEvents();

        $this->assertSame('5 3 * * 2', $events[0]->expression);
        $this->assertSame('15 */4 * * *', $events[1]->expression);
    }

    public function testMaintenanceSchedulesCanBeDisabled(): void
    {
        config(['tenancy.credential_pruning.enabled' => false, 'tenancy.domains.checks.enabled' => false]);

        $this->assertSame([], $this->tenancyEvents());
    }

    /**
     * Assert tenant schema macros are registered.
     */
    public function testProviderRegistersBlueprintMacros(): void
    {
        $this->assertTrue(Blueprint::hasMacro('tenantUuid'));
        $this->assertTrue(Blueprint::hasMacro('tenantUnique'));
        $this->assertTrue(Blueprint::hasMacro('sameTenantForeign'));
    }

    public function testServerRuntimeInitializationRunsAfterWorkerStart(): void
    {
        $listener = null;
        $resolved = false;
        $events = Double::for(EventDispatcher::class)->strict();
        $events->expects('listen')
            ->with(
                AfterWorkerStart::class,
                Argument::capture($listener),
            );
        $initializer = Double::for(TenancyRuntimeInitializer::class)->strict();
        $initializer->expects('initializeWorker');
        $application = Double::for(Application::class, override: true)->strict();
        $application->expects('runningInConsole')
            ->returns(false);
        $application->expects('make')
            ->with(TenancyRuntimeInitializer::class)
            ->resolves(function () use (&$resolved, $initializer): TenancyRuntimeInitializer {
                $resolved = true;

                return $initializer;
            });
        $application->expects('booted')->never();
        $provider = new InspectableTenancyServiceProvider($application->instance());

        $provider->registerRuntimeInitializationForTest($events);

        $this->assertInstanceOf(Closure::class, $listener);
        $this->assertFalse($resolved);
        $listener(new AfterWorkerStart(
            Double::for(SwooleServer::class)->strict(),
            1,
        ));
        $this->assertTrue($resolved);
    }

    /**
     * Assert console runtime initialization resolves at the booted boundary.
     */
    public function testConsoleRuntimeInitializationRunsWhenBooted(): void
    {
        $booted = null;
        $resolved = false;
        $events = Double::for(EventDispatcher::class)->strict();
        $events->expects('listen')->never();
        $initializer = Double::for(TenancyRuntimeInitializer::class)->strict();
        $initializer->expects('initialize');
        $application = Double::for(Application::class, override: true)->strict();
        $application->expects('runningInConsole')
            ->returns(true);
        $application->expects('booted')
            ->with(
                Argument::capture($booted),
            );
        $application->expects('make')
            ->with(TenancyRuntimeInitializer::class)
            ->resolves(function () use (&$resolved, $initializer): TenancyRuntimeInitializer {
                $resolved = true;

                return $initializer;
            });
        $provider = new InspectableTenancyServiceProvider($application->instance());

        $provider->registerRuntimeInitializationForTest($events);

        $this->assertInstanceOf(Closure::class, $booted);
        $this->assertFalse($resolved);
        $booted();
        $this->assertTrue($resolved);
    }

    /**
     * Assert disabled RLS does not resolve or register a session configurator.
     */
    public function testProviderDoesNotRegisterDisabledRls(): void
    {
        $this->assertSame(
            [],
            InspectableDisabledRlsConnection::sessionConfigurators(),
        );
    }

    /**
     * Assert an unloaded Sanctum provider contributes no token-table policy.
     */
    public function testProviderDoesNotRegisterAnUnloadedSanctumPolicy(): void
    {
        $policies = $this->app
            ->make(TenantTablePolicyRegistrar::class)
            ->policies();

        $this->assertArrayNotHasKey(
            'personal_access_tokens',
            $policies,
        );
        $this->assertFalse(
            $this->app->bound(TokenTenantSource::class),
        );
    }

    /**
     * Assert an unloaded Permission provider receives only its inert partition resolver.
     */
    public function testProviderOnlyRegistersThePartitionResolverForUnloadedPermission(): void
    {
        $this->assertFalse(
            $this->app->providerIsLoaded(PermissionServiceProvider::class),
        );
        $this->assertTrue(PermissionRegistrar::partitioningEnabled());
        $this->assertSame(
            'tenant_id',
            PermissionRegistrar::partitionColumn(),
        );
        $this->assertFalse(
            $this->app->bound(PermissionRegistrar::class),
        );
    }

    /**
     * Assert an unloaded Telescope provider contributes no tag callback.
     */
    public function testProviderDoesNotRegisterAnUnloadedTelescopeIntegration(): void
    {
        $this->assertFalse(
            $this->app->providerIsLoaded(TelescopeServiceProvider::class),
        );
        $this->assertSame([], Telescope::$tagUsing);
    }

    /**
     * Assert the provider owns the complete HTTP tenancy alias family.
     */
    public function testProviderRegistersCompleteHttpMiddlewareAliasMap(): void
    {
        $aliases = array_filter(
            $this->app->make(Router::class)->getMiddleware(),
            static function (string $alias): bool {
                // The optional gRPC integration owns its separate alias family.
                return str_starts_with($alias, 'tenancy.')
                    && ! str_starts_with($alias, 'tenancy.grpc.');
            },
            ARRAY_FILTER_USE_KEY,
        );

        $expected = [
            'tenancy.access' => VerifyTenantAccess::class,
            'tenancy.bypass' => BypassTenancy::class,
            'tenancy.cors' => HandleTenantCors::class,
            'tenancy.credential-tenant' => AllowCredentialTenant::class,
            'tenancy.maintenance' => CheckTenantMaintenance::class,
            'tenancy.require' => RequireTenant::class,
            'tenancy.resolve' => ResolveTenant::class,
            'tenancy.resolve-token' => ResolveTenantFromToken::class,
            'tenancy.roles' => RestrictToDomainRoles::class,
            'tenancy.session' => VerifyTenantSession::class,
        ];
        ksort($aliases);
        ksort($expected);

        $this->assertSame($expected, $aliases);
    }

    /**
     * Assert post-resolution CORS middleware is ordered correctly.
     */
    public function testProviderOrdersTenantCorsMiddleware(): void
    {
        $kernel = $this->app->make(KernelContract::class);
        $priority = $kernel->getMiddlewarePriority();
        $resolution = array_search(
            ResolveTenant::class,
            $priority,
            true,
        );
        $cors = array_search(
            HandleTenantCors::class,
            $priority,
            true,
        );

        $this->assertIsInt($resolution);
        $this->assertIsInt($cors);
        $this->assertLessThan($cors, $resolution);
    }

    /**
     * Assert token resolution runs after authentication and before session binding.
     */
    public function testProviderOrdersTokenResolutionMiddleware(): void
    {
        $kernel = $this->app->make(KernelContract::class);

        $priority = $kernel->getMiddlewarePriority();
        $authentication = array_search(
            AuthenticatesRequests::class,
            $priority,
            true,
        );
        $tokenResolution = array_search(
            ResolveTenantFromToken::class,
            $priority,
            true,
        );
        $sessionBinding = array_search(
            VerifyTenantSession::class,
            $priority,
            true,
        );

        $this->assertIsInt($authentication);
        $this->assertIsInt($tokenResolution);
        $this->assertIsInt($sessionBinding);
        $this->assertSame($authentication + 1, $tokenResolution);
        $this->assertSame($tokenResolution + 1, $sessionBinding);
    }

    /**
     * Assert middleware ordering depends only on the HTTP kernel contract.
     */
    public function testProviderRegistersMiddlewarePriorityThroughKernelContract(): void
    {
        $router = Double::for(Router::class)->strict();
        $router->allows('aliasMiddleware');
        $kernel = Double::for(KernelContract::class)->strict();
        $kernel->expects('addToMiddlewarePriorityBefore')
            ->with(StartSession::class, ResolveTenant::class);
        $kernel->expects('addToMiddlewarePriorityBefore')
            ->with(AuthenticatesRequests::class, AllowCredentialTenant::class);
        $kernel->expects('addToMiddlewarePriorityAfter')
            ->with(ResolveTenant::class, HandleTenantCors::class);
        $kernel->expects('addToMiddlewarePriorityAfter')
            ->with(
                AuthenticatesRequests::class,
                ResolveTenantFromToken::class,
            );
        $kernel->expects('addToMiddlewarePriorityAfter')
            ->with(
                ResolveTenantFromToken::class,
                VerifyTenantSession::class,
            );
        $kernel->expects('addToMiddlewarePriorityAfter')
            ->with(
                VerifyTenantSession::class,
                RequireTenant::class,
            );
        $kernel->expects('addToMiddlewarePriorityAfter')
            ->with(
                RequireTenant::class,
                VerifyTenantAccess::class,
            );
        $kernel->expects('addToMiddlewarePriorityAfter')
            ->with(
                VerifyTenantAccess::class,
                CheckTenantMaintenance::class,
            );

        (new InspectableTenancyServiceProvider($this->app))
            ->registerMiddlewareForTest($router, $kernel);
    }

    /**
     * Assert global CORS uses the host-aware tenant policy.
     */
    public function testProviderRegistersHostAwareCorsPolicy(): void
    {
        $this->app->make('config')->set([
            'cors.paths' => ['*'],
            'cors.allowed_methods' => ['GET'],
            'cors.allowed_origins' => ['*'],
            'cors.allowed_origins_patterns' => [],
            'cors.allowed_headers' => ['*'],
            'cors.exposed_headers' => [],
            'cors.max_age' => 0,
            'cors.supports_credentials' => true,
            'tenancy.surfaces.landlord' => ['admin.test'],
        ]);

        $request = Request::create(
            'https://admin.test/resource',
            'OPTIONS',
        );
        $request->headers->set('Origin', 'https://untrusted.test');
        $request->headers->set(
            'Access-Control-Request-Method',
            'GET',
        );

        $response = (new HandleCors($this->app))->handle(
            $request,
            fn (): Response => new Response,
        );

        $this->assertNull(
            $response->headers->get('Access-Control-Allow-Origin'),
        );
    }

    /**
     * Assert platform sessions receive the configured shared cookie domain.
     */
    public function testProviderConfiguresSharedPlatformSessionCookies(): void
    {
        $this->app->make('config')->set([
            'tenancy.session.mode' => 'shared',
            'tenancy.session.platform_cookie_domain' => '.example.test',
        ]);
        $this->app->make(TenancyManager::class)->setRole(
            $this->app->make(DomainRoleRegistry::class)->get('app'),
        );

        $input = $this->sessionCookieConfiguration('original.test');
        $cookie = StartSession::resolveCookieConfig(
            Request::create('https://app.example.test'),
            $input,
        );

        $input['domain'] = '.example.test';

        $this->assertSame($input, $cookie);
    }

    /**
     * Assert isolated roles always receive a host-only session cookie.
     */
    public function testProviderConfiguresIsolatedSessionCookies(): void
    {
        $this->app->make('config')->set([
            'tenancy.session.mode' => 'shared',
            'tenancy.session.platform_cookie_domain' => '.example.test',
        ]);
        $this->app->make(TenancyManager::class)->setRole(new DomainRole(
            name: 'members',
            guard: 'members',
            requiresTenant: true,
            session: 'isolated',
            resolver: 'path',
            port: null,
            onUnresolved: 'abort',
            canonicalDefault: DomainCanonicalBehavior::Serve,
        ));

        $input = $this->sessionCookieConfiguration('.example.test');
        $cookie = StartSession::resolveCookieConfig(
            Request::create('https://members.example.test'),
            $input,
        );

        $input['domain'] = '';

        $this->assertSame($input, $cookie);
    }

    /**
     * Assert stateless roles leave session cookie configuration unchanged.
     */
    public function testProviderLeavesStatelessSessionCookiesUnchanged(): void
    {
        $this->app->make(TenancyManager::class)->setRole(new DomainRole(
            name: 'api',
            guard: 'sanctum',
            requiresTenant: true,
            session: null,
            resolver: 'token',
            port: null,
            onUnresolved: 'abort',
            canonicalDefault: DomainCanonicalBehavior::Serve,
        ));
        $input = $this->sessionCookieConfiguration('original.test');

        $cookie = StartSession::resolveCookieConfig(
            Request::create('https://api.example.test'),
            $input,
        );

        $this->assertSame($input, $cookie);
    }

    /**
     * Assert the header trust boundary denies requests by default.
     */
    public function testDefaultHeaderTrustDeniesEveryRequest(): void
    {
        $trust = $this->app->make(TenantHeaderTrust::class);

        $this->assertInstanceOf(DenyAllTenantHeaderTrust::class, $trust);
    }

    /**
     * Assert custom-domain DNS checks require application infrastructure.
     */
    public function testDefaultDnsResolverRejectsCustomDomainChecks(): void
    {
        $resolver = $this->app->make(DnsResolver::class);

        $this->assertInstanceOf(UnconfiguredDnsResolver::class, $resolver);
    }

    /**
     * Assert current-tenant injection fails without context.
     */
    public function testCurrentTenantBindingFailsWithoutContext(): void
    {
        $this->expectException(TenantContextMissingException::class);

        $this->app->make(TenantContract::class);
    }

    /**
     * Assert current-tenant binding and attribute resolution read the frame.
     */
    public function testCurrentTenantBindingAndAttributeResolveTheEstablishedTenant(): void
    {
        $tenant = (new Tenant)
            ->newInstance([], true)
            ->setRawAttributes([
                'id' => '018f89b4-8c37-7af8-a207-cc7ca9781391',
                'name' => 'Acme',
                'slug' => 'acme',
                'status' => TenantStatus::Active->value,
                'settings' => '{}',
            ], true);
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $this->assertSame(
            $tenant,
            $this->app->make(TenantContract::class),
        );
        $this->assertSame(
            $tenant,
            CurrentTenant::resolve(new CurrentTenant, $this->app),
        );
    }

    public function testConsoleBootChecksTheCacheStackWithoutAllocatingItsTable(): void
    {
        $tables = $this->app->make(SwooleTableManager::class);
        $this->assertSame([], (new ReflectionProperty($tables, 'states'))->getValue($tables));
        config()->set('cache.stores.uncapped', ['driver' => 'stack', 'stores' => ['swoole', 'redis']]);
        config()->set('tenancy.cache.store', 'uncapped');

        $this->expectException(UnsupportedModelCacheStoreException::class);
        $this->app->make(TenancyRuntimeInitializer::class)->initialize();
    }

    public function testConstructorInjectedTenantBelongsToTheExecution(): void
    {
        $manager = $this->app->make(TenancyManager::class);
        $resolve = fn (Tenant $tenant) => $manager->forTenant(
            $tenant,
            fn () => $this->app->make(CurrentTenantConsumer::class)->tenant,
        );
        $first = (new Tenant)->setRawAttributes(['id' => (string) Str::uuid7()]);
        $second = (new Tenant)->setRawAttributes(['id' => (string) Str::uuid7()]);

        $resolved = parallel([fn () => $resolve($first), fn () => $resolve($second)]);

        $this->assertSame([$first, $second], $resolved);
    }

    /**
     * Return package-owned scheduled events.
     *
     * @return list<Event>
     */
    protected function tenancyEvents(): array
    {
        return array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains(
                (string) $event->command,
                'tenants:domains:check',
            ) || $event->command === 'tenancy:prune-credentials',
        ));
    }

    /**
     * Return a complete session cookie configuration.
     *
     * @return array{path: string, domain: ?string, secure: ?bool, http_only: bool, same_site: ?string, partitioned: bool}
     */
    protected function sessionCookieConfiguration(
        ?string $domain,
    ): array {
        return [
            'path' => '/',
            'domain' => $domain,
            'secure' => null,
            'http_only' => true,
            'same_site' => null,
            'partitioned' => false,
        ];
    }
}

class InspectableTenancyServiceProvider extends TenancyServiceProvider
{
    /**
     * Register middleware for inspection.
     */
    public function registerMiddlewareForTest(
        Router $router,
        KernelContract $kernel,
    ): void {
        $this->registerMiddleware($router, $kernel);
    }

    /**
     * Register runtime initialization for inspection.
     */
    public function registerRuntimeInitializationForTest(
        EventDispatcher $events,
    ): void {
        $this->registerRuntimeInitialization($events);
    }
}

class InspectableDisabledRlsConnection extends PdoConnection
{
    /**
     * Return the registered physical-session configurators.
     *
     * @return list<SessionConfigurator>
     */
    public static function sessionConfigurators(): array
    {
        return static::$sessionConfigurators;
    }
}

class CurrentTenantConsumer
{
    public function __construct(#[CurrentTenant] public Tenant $tenant)
    {
    }
}
