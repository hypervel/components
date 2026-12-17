<?php

declare(strict_types=1);

namespace Hypervel\Tests\Grpc\Tenancy;

use Closure;
use Google\Protobuf\Internal\Message;
use Google\Protobuf\StringValue;
use Hypervel\Container\Container;
use Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Engine\Http\V2\ClientFactoryInterface;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Http\Kernel as KernelContract;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Grpc\Client\UnaryCall;
use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\GrpcServiceProvider;
use Hypervel\Grpc\Integrations\Tenancy\Client\TenantAwareClient;
use Hypervel\Grpc\Integrations\Tenancy\Middleware\CheckTenantMaintenance;
use Hypervel\Grpc\Integrations\Tenancy\Middleware\RequireTenant;
use Hypervel\Grpc\Integrations\Tenancy\Middleware\ResolveTenant;
use Hypervel\Grpc\Integrations\Tenancy\Middleware\ResolveTenantFromToken;
use Hypervel\Grpc\Integrations\Tenancy\Middleware\VerifyTenantAccess;
use Hypervel\Grpc\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Grpc\Server\GrpcRouter;
use Hypervel\Grpc\Server\Middleware\HandleCall;
use Hypervel\Grpc\Server\Pipeline as GrpcPipeline;
use Hypervel\Grpc\StatusCode;
use Hypervel\Http\Request;
use Hypervel\Routing\Route;
use Hypervel\Routing\Router;
use Hypervel\Support\Facades\Facade;
use Hypervel\Tenancy\Actions\EnterMaintenance;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Contracts\TenantHeaderTrust;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Foundation\Application as TestbenchApplication;
use Hypervel\Tests\Grpc\Fixtures\ClientCallClient;
use Hypervel\Tests\Grpc\Fixtures\ClientCallClientFactory;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

use function array_filter;
use function array_values;
use function Hypervel\Coroutine\parallel;
use function is_string;
use function ksort;
use function str_starts_with;

#[WithConfig('database.default', 'testing')]
class GrpcIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            GrpcServiceProvider::class,
        ];
    }

    /**
     * Configure gRPC and HTTP roles for middleware-group coverage.
     */
    protected function configureGrpcRoles(Application $app): void
    {
        $config = $app->make('config');
        $roles = $config->array('tenancy.roles');
        $roles['members'] = [
            'guard' => 'web',
            'requires_tenant' => true,
            'session' => 'platform',
            'resolver' => 'path',
            'port' => null,
            'on_unresolved' => 'abort',
            'canonical_default' => 'serve',
        ];
        $roles['grpc-header'] = [
            'guard' => 'web',
            'requires_tenant' => true,
            'session' => null,
            'resolver' => 'header',
            'port' => null,
            'on_unresolved' => 'abort',
            'canonical_default' => 'serve',
        ];
        $roles['grpc-optional-header'] = [
            'guard' => 'web',
            'requires_tenant' => false,
            'session' => null,
            'resolver' => 'header',
            'port' => null,
            'on_unresolved' => 'abort',
            'canonical_default' => 'serve',
        ];
        $roles['grpc-token'] = [
            'guard' => 'web',
            'requires_tenant' => true,
            'session' => null,
            'resolver' => 'token',
            'port' => null,
            'on_unresolved' => 'abort',
            'canonical_default' => 'serve',
        ];
        $roles['grpc-optional-token'] = [
            'guard' => 'web',
            'requires_tenant' => false,
            'session' => null,
            'resolver' => 'token',
            'port' => null,
            'on_unresolved' => 'abort',
            'canonical_default' => 'serve',
        ];
        $roles['landlord']['resolver'] = 'token';

        $config->set([
            'tenancy.roles' => $roles,
            'tenancy.access_denial_status' => 403,
            'tenancy.resolvers.header.trust' => GrpcTestHeaderTrust::class,
        ]);
    }

    /**
     * Assert a loaded gRPC provider receives tenant middleware aliases.
     */
    public function testRegistersGrpcMiddlewareAliases(): void
    {
        $aliases = array_filter(
            $this->app->make(Router::class)->getMiddleware(),
            static fn (string $alias): bool => str_starts_with(
                $alias,
                'tenancy.grpc.',
            ),
            ARRAY_FILTER_USE_KEY,
        );
        $expected = [
            'tenancy.grpc.access' => VerifyTenantAccess::class,
            'tenancy.grpc.maintenance' => CheckTenantMaintenance::class,
            'tenancy.grpc.require' => RequireTenant::class,
            'tenancy.grpc.resolve' => ResolveTenant::class,
            'tenancy.grpc.resolve-token' => ResolveTenantFromToken::class,
        ];
        ksort($aliases);
        ksort($expected);

        $this->assertSame($expected, $aliases);
    }

    /**
     * Assert gRPC ordering depends only on the HTTP kernel contract.
     */
    public function testRegistersGrpcPriorityThroughKernelContract(): void
    {
        $app = Double::for(Application::class, override: true)->strict();
        $app->expects('booted');
        $router = Double::for(Router::class)->strict();
        $router->allows('aliasMiddleware');
        $kernel = Double::for(KernelContract::class)->strict();
        $kernel->expects('addToMiddlewarePriorityBefore')
            ->with(AuthenticatesRequests::class, ResolveTenant::class);
        $kernel->expects('addToMiddlewarePriorityAfter')
            ->with(
                AuthenticatesRequests::class,
                ResolveTenantFromToken::class,
            );
        $kernel->expects('addToMiddlewarePriorityAfter')
            ->with(ResolveTenantFromToken::class, RequireTenant::class);
        $kernel->expects('addToMiddlewarePriorityAfter')
            ->with(RequireTenant::class, VerifyTenantAccess::class);
        $kernel->expects('addToMiddlewarePriorityAfter')
            ->with(VerifyTenantAccess::class, CheckTenantMaintenance::class);

        (new TenancyIntegration(
            $app->instance(),
            Double::for(Repository::class)->strict(),
            $router,
            $kernel,
        ))->boot();
    }

    /**
     * Assert gRPC middleware priority wins over route declaration order.
     */
    public function testSortsGrpcMiddlewareAroundAuthentication(): void
    {
        $applicationRouter = $this->app->make(Router::class);
        $applicationRouter->aliasMiddleware(
            'grpc-auth',
            GrpcAuthenticationMiddleware::class,
        );
        $router = new InspectableTenancyGrpcRouter(
            $this->app->make(Dispatcher::class),
            $this->app,
        );
        $router->syncMiddlewareFrom($applicationRouter);
        $route = $router
            ->post(
                'testing.Tenancy/Resolve',
                static fn (): null => null,
            )
            ->middleware([
                'tenancy.grpc.maintenance',
                'tenancy.grpc.access',
                'tenancy.grpc.require',
                'tenancy.grpc.resolve-token',
                'grpc-auth',
                'tenancy.grpc.resolve:app',
            ]);

        $this->assertSame([
            HandleCall::class,
            ResolveTenant::class . ':app',
            GrpcAuthenticationMiddleware::class,
            ResolveTenantFromToken::class,
            RequireTenant::class,
            VerifyTenantAccess::class,
            CheckTenantMaintenance::class,
        ], $router->middlewareForTest($route));
    }

    #[DefineEnvironment('configureGrpcRoles')]
    public function testRegistersGrpcRoleMiddlewareGroupsAndExcludesHttpOnlyRoles(): void
    {
        $groups = $this->app->make(Router::class)->getMiddlewareGroups();

        $this->assertSame([
            'tenancy.grpc.resolve:grpc-header',
            'tenancy.grpc.require',
            'tenancy.grpc.access',
            'tenancy.grpc.maintenance',
        ], $groups['tenant.grpc.grpc-header']);

        $this->assertSame([
            'tenancy.grpc.resolve:grpc-optional-header',
            'tenancy.grpc.access:optional',
            'tenancy.grpc.maintenance',
        ], $groups['tenant.grpc.grpc-optional-header']);

        $this->assertSame([
            'tenancy.grpc.resolve:grpc-token',
            'tenancy.grpc.resolve-token',
            'tenancy.grpc.require',
            'tenancy.grpc.access',
            'tenancy.grpc.maintenance',
        ], $groups['tenant.grpc.grpc-token']);

        $this->assertSame([
            'tenancy.grpc.resolve:grpc-optional-token',
            'tenancy.grpc.resolve-token',
            'tenancy.grpc.access:optional',
            'tenancy.grpc.maintenance',
        ], $groups['tenant.grpc.grpc-optional-token']);

        // Landlord resolves from surface even if resolver is configured as token.
        $this->assertSame([
            'tenancy.grpc.resolve:landlord',
            'tenancy.grpc.require',
            'tenancy.grpc.access',
            'tenancy.grpc.maintenance',
        ], $groups['tenant.grpc.landlord']);
        $this->assertNotContains('tenancy.resolve-token', $groups['tenant.landlord']);

        // Non-landlord domain and path roles are HTTP-only and have no gRPC group.
        $this->assertArrayNotHasKey('tenant.grpc.app', $groups);
        $this->assertArrayNotHasKey('tenant.grpc.central', $groups);
        $this->assertArrayNotHasKey('tenant.grpc.members', $groups);
    }

    #[DefineEnvironment('configureGrpcRoles')]
    public function testGrpcRoleGroupsEnforceAccessOptionalCentralAndMaintenance(): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'grpc-a']);
        $tenantB = Tenant::factory()->create(['slug' => 'grpc-b']);

        $this->app->singleton(TokenTenantSource::class, GrpcTestTokenTenantSource::class);

        $router = new InspectableTenancyGrpcRouter(
            $this->app->make(Dispatcher::class),
            $this->app,
        );
        $router->syncMiddlewareFrom($this->app->make(Router::class));

        $headerRoute = $router->post('testing.Tenancy/Header', static fn (): null => null)
            ->middleware(['tenant.grpc.grpc-header', GrpcTestAuthMiddleware::class]);
        $optionalHeaderRoute = $router->post('testing.Tenancy/OptionalHeader', static fn (): null => null)
            ->middleware(['tenant.grpc.grpc-optional-header', GrpcTestAuthMiddleware::class]);
        $optionalTokenRoute = $router->post('testing.Tenancy/OptionalToken', static fn (): null => null)
            ->middleware(['tenant.grpc.grpc-optional-token', GrpcTestAuthMiddleware::class]);
        $maintenanceBypassRoute = $router->post('testing.Tenancy/Health', static fn (): null => null)
            ->middleware(['tenant.grpc.grpc-header', GrpcTestAuthMiddleware::class])
            ->withoutMiddleware(CheckTenantMaintenance::class);

        $dispatch = function (Route $route, array $headers = []) use ($router): RpcException|string|null {
            $this->app->make(TenancyManager::class)->forgetTenant();
            $request = Request::create('http://service.test/' . $route->uri(), 'POST');
            $request->headers->add($headers);

            $middleware = array_values(array_filter(
                $router->middlewareForTest($route),
                static fn (mixed $entry): bool => $entry !== HandleCall::class,
            ));

            return (new GrpcPipeline($this->app))
                ->send($request)
                ->through($middleware)
                ->then(fn (): ?string => $this->app->make(TenancyManager::class)->tenantKey());
        };

        // Member of A succeeds on A and is denied on B.
        $this->assertSame($tenantA->id, $dispatch($headerRoute, [
            'x-tenant' => $tenantA->id,
            'x-trusted' => 'yes',
            'x-member-of' => $tenantA->id,
        ]));

        $denied = $dispatch($headerRoute, [
            'x-tenant' => $tenantB->id,
            'x-trusted' => 'yes',
            'x-member-of' => $tenantA->id,
        ]);
        $this->assertInstanceOf(RpcException::class, $denied);
        $this->assertSame(StatusCode::PermissionDenied, $denied->status()->code());

        // Optional header role: absent metadata proceeds centrally; invalid/untrusted metadata fails closed.
        $this->assertNull($dispatch($optionalHeaderRoute));
        $this->assertSame($tenantA->id, $dispatch($optionalHeaderRoute, [
            'x-tenant' => $tenantA->id,
            'x-trusted' => 'yes',
            'x-member-of' => $tenantA->id,
        ]));

        $untrusted = $dispatch($optionalHeaderRoute, ['x-tenant' => $tenantA->id]);
        $this->assertInstanceOf(RpcException::class, $untrusted);
        $this->assertSame(StatusCode::NotFound, $untrusted->status()->code());

        // Optional token role: absent token proceeds centrally; mismatched header fails closed.
        $this->assertNull($dispatch($optionalTokenRoute));
        $this->assertSame($tenantA->id, $dispatch($optionalTokenRoute, [
            'x-member-of' => $tenantA->id,
            'x-token-tenant' => $tenantA->id,
        ]));

        $mismatched = $dispatch($optionalTokenRoute, [
            'x-tenant' => $tenantB->id,
            'x-member-of' => $tenantA->id,
            'x-token-tenant' => $tenantA->id,
        ]);
        $this->assertInstanceOf(RpcException::class, $mismatched);
        $this->assertSame(StatusCode::NotFound, $mismatched->status()->code());

        // Maintenance tenant returns Unavailable with retry pushback; explicit route exclusion bypasses it.
        $tenantA->update(['settings' => ['maintenance' => ['retry_after' => 60]]]);
        $this->app->make(EnterMaintenance::class)->handle($tenantA);

        $maintenance = $dispatch($headerRoute, [
            'x-tenant' => $tenantA->id,
            'x-trusted' => 'yes',
            'x-member-of' => $tenantA->id,
        ]);
        $this->assertInstanceOf(RpcException::class, $maintenance);
        $this->assertSame(StatusCode::Unavailable, $maintenance->status()->code());
        $this->assertSame('Service Unavailable', $maintenance->status()->message());
        $this->assertSame(60_000, $maintenance->retryPushbackMilliseconds());

        $this->assertSame($tenantA->id, $dispatch($maintenanceBypassRoute, [
            'x-tenant' => $tenantA->id,
            'x-trusted' => 'yes',
            'x-member-of' => $tenantA->id,
        ]));
    }

    /**
     * Assert invalid gRPC metadata configuration fails with remediation.
     */
    public function testRejectsInvalidGrpcTenantMetadataName(): void
    {
        config()->set(
            'tenancy.resolvers.header.name',
            'grpc-tenant',
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            '[tenancy.resolvers.header.name]',
        );
        $this->expectExceptionMessage('[x-tenant]');

        $this->app->make(TenancyIntegration::class)->initialize();
    }

    /**
     * Assert binary gRPC metadata cannot carry the textual tenant key.
     */
    public function testRejectsBinaryGrpcTenantMetadataNameCaseInsensitively(): void
    {
        config()->set(
            'tenancy.resolvers.header.name',
            'X-Tenant-BIN',
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('[-bin]');
        $this->expectExceptionMessage('base64-encoded');
        $this->expectExceptionMessage('[x-tenant]');

        $this->app->make(TenancyIntegration::class)->initialize();
    }

    /**
     * Assert the framework parser accepts ordinary mixed-case metadata names.
     */
    public function testAcceptsMixedCaseGrpcTenantMetadataName(): void
    {
        config()->set(
            'tenancy.resolvers.header.name',
            'X-Tenant',
        );

        $this->expectNotToPerformAssertions();
        $this->app->make(TenancyIntegration::class)->initialize();
    }

    /**
     * Assert a parent-created client reads inherited child tenancy.
     */
    public function testClientUsesTenantInheritedByChildCoroutine(): void
    {
        $engine = new ClientCallClient;
        $this->app->instance(
            ClientFactoryInterface::class,
            new ClientCallClientFactory($engine),
        );
        $tenant = (new Tenant)->forceFill([
            'id' => '019c1234-5678-7abc-8def-0123456789ab',
            'status' => TenantStatus::Active,
        ]);
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $client = new ChildPropagationTenantAwareClient(
            'example.test:50051',
        );

        try {
            [$tenantKey] = parallel([
                function () use ($client, $engine, $tenant): string {
                    $child = $this->app->make(TenancyManager::class)->tenantOrFail();
                    $this->assertSame($tenant->getTenantKey(), $child->getTenantKey());
                    $this->assertSame(TenantStatus::Active, $child->getTenantStatus());
                    $this->assertFalse($child->exists);

                    $client->unary(
                        '/testing.Service/Unary',
                        new StringValue,
                        [StringValue::class, 'decode'],
                    );

                    return $engine->sentRequests[0]
                        ->getHeaders()['x-tenant'];
                },
            ]);
        } finally {
            $client->close();
        }

        $this->assertSame($tenant->id, $tenantKey);
    }

    public function testGrpcProviderOrderBeforeTenancyStillRegistersAliasesAndGroups(): void
    {
        $app = TestbenchApplication::create(
            resolvingCallback: static function (Application $app): void {
                $app->booting(static function () use ($app): void {
                    $app->make('config')->set([
                        'tenancy.data_operations.lock_store' => 'database',
                        'tenancy.redis.purge_connections' => [],
                    ]);
                });
            },
            options: [
                'extra' => [
                    'dont-discover' => ['*'],
                    'providers' => [
                        DomainParserServiceProvider::class,
                        GrpcServiceProvider::class,
                        TenancyServiceProvider::class,
                    ],
                ],
            ],
        );

        try {
            $router = $app->make(Router::class);
            $this->assertSame(CheckTenantMaintenance::class, $router->getMiddleware()['tenancy.grpc.maintenance']);
            $this->assertArrayHasKey('tenant.grpc.landlord', $router->getMiddlewareGroups());
        } finally {
            Container::setInstance($this->app);
            Facade::setFacadeApplication($this->app);
        }
    }

    public function testGrpcProviderRegistersNoTenancyMiddlewareWhenTenancyIsNotBound(): void
    {
        $app = TestbenchApplication::create(options: [
            'extra' => [
                'dont-discover' => ['*'],
                'providers' => [GrpcServiceProvider::class],
            ],
        ]);

        try {
            $router = $app->make(Router::class);
            $this->assertArrayNotHasKey('tenancy.grpc.resolve', $router->getMiddleware());
            $this->assertArrayNotHasKey('tenant.grpc.landlord', $router->getMiddlewareGroups());
        } finally {
            Container::setInstance($this->app);
            Facade::setFacadeApplication($this->app);
        }
    }
}

class GrpcAuthenticationMiddleware implements AuthenticatesRequests
{
}

class GrpcTestHeaderTrust implements TenantHeaderTrust
{
    public function trusts(Request $request, string $tenantKey): bool
    {
        return $request->headers->get('x-trusted') === 'yes';
    }
}

class GrpcTestAuthMiddleware implements AuthenticatesRequests
{
    public function handle(Request $request, Closure $next): mixed
    {
        $memberOf = $request->headers->get('x-member-of');

        if (is_string($memberOf) && $memberOf !== '') {
            $subject = new GrpcTestSubject($memberOf);
            $request->setUserResolver(static fn (): GrpcTestSubject => $subject);
        }

        return $next($request);
    }
}

readonly class GrpcTestSubject implements HasTenantAccess
{
    public function __construct(public string $allowedTenantKey)
    {
    }

    public function belongsToTenant(TenantContract|string $tenant): bool
    {
        $key = is_string($tenant) ? $tenant : $tenant->getTenantKey();

        return $this->allowedTenantKey === $key;
    }
}

class GrpcTestTokenTenantSource implements TokenTenantSource
{
    public function tenantKeyFromRequest(Request $request): ?string
    {
        $key = $request->headers->get('x-token-tenant');

        return is_string($key) && $key !== '' ? $key : null;
    }
}

class ChildPropagationTenantAwareClient extends TenantAwareClient
{
    /**
     * Start a unary fixture call.
     *
     * @param array{class-string<Message>, string}|callable(string): Message $deserialize
     * @param array<string, list<string>|string> $metadata
     * @param array<string, mixed> $options
     */
    public function unary(
        string $method,
        Message $argument,
        array|callable $deserialize,
        array $metadata = [],
        array $options = [],
    ): UnaryCall {
        return $this->_simpleRequest(
            $method,
            $argument,
            $deserialize,
            $metadata,
            $options,
        );
    }
}

class InspectableTenancyGrpcRouter extends GrpcRouter
{
    /**
     * Resolve middleware for inspection.
     *
     * @return array<int, mixed>
     */
    public function middlewareForTest(Route $route): array
    {
        return $this->middlewareFor($route);
    }
}
