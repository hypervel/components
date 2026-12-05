<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Grpc;
use Hypervel\Tests\Integration\Tenancy\Fixtures\Grpc\TenancyGrpcAuthenticationMiddleware;
use Hypervel\Tests\Integration\Tenancy\Fixtures\Grpc\TenancyGrpcService;

Grpc::service('tenancy.grpc.testing.TenancyService', function (): void {
    Grpc::middleware([
        'tenancy.grpc.access',
        TenancyGrpcAuthenticationMiddleware::class,
        'tenancy.grpc.require',
        'tenancy.grpc.resolve:grpc-header',
    ])->unary('HeaderUnary', [TenancyGrpcService::class, 'unary']);

    Grpc::middleware([
        'tenancy.grpc.access',
        'tenancy.grpc.require',
        'tenancy.grpc.resolve-token',
        TenancyGrpcAuthenticationMiddleware::class,
        'tenancy.grpc.resolve:grpc-token',
    ])->unary('TokenUnary', [TenancyGrpcService::class, 'unary']);

    Grpc::middleware([
        'tenancy.grpc.access',
        TenancyGrpcAuthenticationMiddleware::class,
        'tenancy.grpc.require',
        'tenancy.grpc.resolve:landlord',
    ])->unary('LandlordUnary', [TenancyGrpcService::class, 'unary']);

    Grpc::middleware([
        'tenancy.grpc.access',
        TenancyGrpcAuthenticationMiddleware::class,
        'tenancy.grpc.require',
        'tenancy.grpc.resolve:grpc-header',
    ])->serverStream(
        'HeaderStream',
        [TenancyGrpcService::class, 'serverStream'],
    );

    Grpc::unary('Plain', [TenancyGrpcService::class, 'plain']);
});
