<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Google\Protobuf\Internal\Message;
use Google\Protobuf\StringValue;
use Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Engine\Http\V2\ClientFactoryInterface;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Http\Kernel as KernelContract;
use Hypervel\Grpc\Client\UnaryCall;
use Hypervel\Grpc\GrpcServiceProvider;
use Hypervel\Grpc\Server\GrpcRouter;
use Hypervel\Grpc\Server\Middleware\HandleCall;
use Hypervel\Routing\Route;
use Hypervel\Routing\Router;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Integrations\Grpc\Client\TenantAwareClient;
use Hypervel\Tenancy\Integrations\Grpc\GrpcIntegration;
use Hypervel\Tenancy\Integrations\Grpc\Middleware\RequireTenant;
use Hypervel\Tenancy\Integrations\Grpc\Middleware\ResolveTenant;
use Hypervel\Tenancy\Integrations\Grpc\Middleware\ResolveTenantFromToken;
use Hypervel\Tenancy\Integrations\Grpc\Middleware\VerifyTenantAccess;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Tenancy\Fixtures\Grpc\ClientCallClient;
use Hypervel\Tests\Tenancy\Fixtures\Grpc\ClientCallClientFactory;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

use function array_filter;
use function Hypervel\Coroutine\parallel;
use function ksort;
use function str_starts_with;

class GrpcIntegrationTest extends TestCase
{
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
        $app->expects('providerIsLoaded')
            ->with(GrpcServiceProvider::class)
            ->returns(true);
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

        (new GrpcIntegration(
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
        ], $router->middlewareForTest($route));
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

        $this->app->make(GrpcIntegration::class)->initialize();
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

        $this->app->make(GrpcIntegration::class)->initialize();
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
        $this->app->make(GrpcIntegration::class)->initialize();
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

    /**
     * Assert an unloaded gRPC provider produces no integration side effects.
     */
    public function testDoesNothingWhenGrpcProviderIsNotLoaded(): void
    {
        $app = Double::for(Application::class, override: true)->strict();
        $app->expects('providerIsLoaded')
            ->times(2)
            ->with(GrpcServiceProvider::class)
            ->returns(false);
        $config = Double::for(Repository::class)->strict();
        $config->expects('string')->never();
        $router = Double::for(Router::class)->strict();
        $router->expects('aliasMiddleware')->never();
        $kernel = Double::for(KernelContract::class)->strict();
        $integration = new GrpcIntegration(
            $app->instance(),
            $config,
            $router,
            $kernel,
        );

        $integration->boot();
        $integration->initialize();
    }
}

class GrpcAuthenticationMiddleware implements AuthenticatesRequests
{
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
