<?php

declare(strict_types=1);

namespace Hypervel\Grpc\Integrations\Tenancy;

use Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Http\Kernel as KernelContract;
use Hypervel\Grpc\Integrations\Tenancy\Middleware\CheckTenantMaintenance;
use Hypervel\Grpc\Integrations\Tenancy\Middleware\RequireTenant;
use Hypervel\Grpc\Integrations\Tenancy\Middleware\ResolveTenant;
use Hypervel\Grpc\Integrations\Tenancy\Middleware\ResolveTenantFromToken;
use Hypervel\Grpc\Integrations\Tenancy\Middleware\VerifyTenantAccess;
use Hypervel\Grpc\Metadata;
use Hypervel\Routing\Router;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use InvalidArgumentException;

use function in_array;
use function str_ends_with;
use function strtolower;

class TenancyIntegration
{
    public const string TENANT_NOT_FOUND_MESSAGE = 'The requested tenant was not found.';

    /**
     * Create the gRPC tenancy integration.
     */
    public function __construct(
        protected Application $app,
        protected Repository $config,
        protected Router $router,
        protected KernelContract $kernel,
    ) {
    }

    /**
     * Register tenant-aware gRPC middleware and booted initialization.
     *
     * Middleware aliases, groups, and priority persist in the application router
     * and kernel for the worker lifetime.
     */
    #[BootOnly]
    public function boot(): void
    {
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
        $this->router->aliasMiddleware(
            'tenancy.grpc.maintenance',
            CheckTenantMaintenance::class,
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
        $this->kernel->addToMiddlewarePriorityAfter(
            VerifyTenantAccess::class,
            CheckTenantMaintenance::class,
        );

        $this->app->booted(fn () => $this->initialize());
    }

    /**
     * Validate config-dependent gRPC policy and register role middleware groups.
     *
     * Registered middleware groups persist in the router for the worker lifetime.
     */
    #[BootOnly]
    public function initialize(): void
    {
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

        $this->registerRoleMiddlewareGroups(
            $this->app->make(DomainRoleRegistry::class),
        );
    }

    /**
     * Register one gRPC middleware group per gRPC-compatible tenant role.
     */
    protected function registerRoleMiddlewareGroups(DomainRoleRegistry $roles): void
    {
        foreach ($roles->all() as $role) {
            if (! $role->isLandlord() && ! in_array($role->resolver, ['header', 'token'], true)) {
                continue;
            }

            $middleware = ["tenancy.grpc.resolve:{$role->name}"];

            if (! $role->isLandlord() && $role->resolver === 'token') {
                $middleware[] = 'tenancy.grpc.resolve-token';
            }

            if ($role->requiresTenant) {
                $middleware[] = 'tenancy.grpc.require';
                $middleware[] = 'tenancy.grpc.access';
            } else {
                $middleware[] = 'tenancy.grpc.access:optional';
            }

            $middleware[] = 'tenancy.grpc.maintenance';

            $this->router->middlewareGroup("tenant.grpc.{$role->name}", $middleware);
        }
    }
}
