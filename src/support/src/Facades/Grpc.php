<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Grpc\Server\GrpcRouteRegistrar;

/**
 * @method static \Hypervel\Grpc\Server\PendingGrpcRegistration middleware(array<int, string>|string $middleware)
 * @method static \Hypervel\Grpc\Server\PendingGrpcRegistration name(string $name)
 * @method static \Hypervel\Routing\Route serverStream(string $method, array<array-key, mixed>|callable|string $action)
 * @method static void service(string $service, \Closure $routes)
 * @method static \Hypervel\Routing\Route unary(string $method, array<array-key, mixed>|callable|string $action)
 * @method static \Hypervel\Grpc\Server\PendingGrpcRegistration withoutMiddleware(array<int, string>|string $middleware)
 *
 * @see \Hypervel\Grpc\Server\GrpcRouteRegistrar
 */
class Grpc extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return GrpcRouteRegistrar::class;
    }
}
