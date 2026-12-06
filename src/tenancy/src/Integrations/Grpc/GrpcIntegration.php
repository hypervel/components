<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Grpc;

use Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Http\Kernel as KernelContract;
use Hypervel\Grpc\GrpcServiceProvider;
use Hypervel\Grpc\Metadata;
use Hypervel\Routing\Router;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Integrations\Grpc\Middleware\RequireTenant;
use Hypervel\Tenancy\Integrations\Grpc\Middleware\ResolveTenant;
use Hypervel\Tenancy\Integrations\Grpc\Middleware\ResolveTenantFromToken;
use Hypervel\Tenancy\Integrations\Grpc\Middleware\VerifyTenantAccess;
use InvalidArgumentException;

use function str_ends_with;
use function strtolower;

class GrpcIntegration
{
    public const string TENANT_NOT_FOUND_MESSAGE = 'The requested tenant was not found.';

    /**
     * Create the gRPC integration.
     */
    public function __construct(
        protected Application $app,
        protected Repository $config,
        protected Router $router,
        protected KernelContract $kernel,
    ) {
    }

    /**
     * Register tenant-aware gRPC middleware.
     *
     * Middleware aliases and priority persist in the application router and
     * kernel for the worker lifetime.
     */
    #[BootOnly]
    public function boot(): void
    {
        if (! $this->app->providerIsLoaded(GrpcServiceProvider::class)) {
            return;
        }

        $this->router->aliasMiddleware(
            'tenancy.grpc.resolve',
            ResolveTenant::class,
        );
        $this->router->aliasMiddleware(
            'tenancy.grpc.resolve-token',
            ResolveTenantFromToken::class,
        );
        $this->router->aliasMiddleware(
            'tenancy.grpc.require',
            RequireTenant::class,
        );
        $this->router->aliasMiddleware(
            'tenancy.grpc.access',
            VerifyTenantAccess::class,
        );

        $this->kernel->addToMiddlewarePriorityBefore(
            AuthenticatesRequests::class,
            ResolveTenant::class,
        );
        $this->kernel->addToMiddlewarePriorityAfter(
            AuthenticatesRequests::class,
            ResolveTenantFromToken::class,
        );
        $this->kernel->addToMiddlewarePriorityAfter(
            ResolveTenantFromToken::class,
            RequireTenant::class,
        );
        $this->kernel->addToMiddlewarePriorityAfter(
            RequireTenant::class,
            VerifyTenantAccess::class,
        );
    }

    /**
     * Validate config-dependent gRPC policy.
     */
    public function initialize(): void
    {
        if (! $this->app->providerIsLoaded(GrpcServiceProvider::class)) {
            return;
        }

        $name = $this->config->string(
            'tenancy.resolvers.header.name',
        );

        try {
            // has() exercises the framework's key parser without coupling
            // this configuration check to metadata value grammar.
            Metadata::make()->has($name);
        } catch (InvalidArgumentException $exception) {
            throw MisconfigurationException::because(
                "the [tenancy.resolvers.header.name] value [{$name}] must be a valid non-reserved gRPC application metadata key, such as [x-tenant].",
                $exception,
            );
        }

        // The reused request-header resolver sees the base64 wire value, not
        // the binary metadata that HandleCall decodes into its call context.
        if (str_ends_with(strtolower($name), '-bin')) {
            throw MisconfigurationException::because(
                "the [tenancy.resolvers.header.name] value [{$name}] must not use the gRPC [-bin] suffix because binary metadata is base64-encoded on the wire and cannot carry the tenant UUID as text; use a key such as [x-tenant].",
            );
        }
    }
}
