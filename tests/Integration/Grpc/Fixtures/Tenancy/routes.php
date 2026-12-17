<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Grpc;
use Hypervel\Tests\Integration\Grpc\Fixtures\Tenancy\TenancyGrpcAuthenticationMiddleware;
use Hypervel\Tests\Integration\Grpc\Fixtures\Tenancy\TenancyGrpcService;

Grpc::service('tenancy.grpc.testing.TenancyService', function (): void {
    Grpc::middleware([
        'tenant.grpc.grpc-header',
        TenancyGrpcAuthenticationMiddleware::class,
    ])->unary('HeaderUnary', [TenancyGrpcService::class, 'unary']);

    Grpc::middleware([
        'tenant.grpc.grpc-token',
        TenancyGrpcAuthenticationMiddleware::class,
    ])->unary('TokenUnary', [TenancyGrpcService::class, 'unary']);

    Grpc::middleware([
        'tenant.grpc.landlord',
        TenancyGrpcAuthenticationMiddleware::class,
    ])->unary('LandlordUnary', [TenancyGrpcService::class, 'unary']);

    Grpc::middleware([
        'tenant.grpc.grpc-header',
        TenancyGrpcAuthenticationMiddleware::class,
    ])->serverStream(
        'HeaderStream',
        [TenancyGrpcService::class, 'serverStream'],
    );

    Grpc::unary('Plain', [TenancyGrpcService::class, 'plain']);
});
