<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Grpc\Middleware;

use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\StatusCode;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Http\Middleware\VerifyTenantAccess as HttpVerifyTenantAccess;
use Hypervel\Tenancy\Integrations\Grpc\GrpcIntegration;

class VerifyTenantAccess extends HttpVerifyTenantAccess
{
    /**
     * Throw the configured tenant-access denial.
     */
    protected function deny(): never
    {
        $configuredStatus = $this->config->integer(
            'tenancy.access_denial_status',
        );
        $status = match ($configuredStatus) {
            403 => StatusCode::PermissionDenied,
            404 => StatusCode::NotFound,
            default => throw MisconfigurationException::because(
                "configuration [tenancy.access_denial_status] must be [403] or [404]; [{$configuredStatus}] given.",
            ),
        };

        throw new RpcException(
            $status,
            $status === StatusCode::NotFound
                ? GrpcIntegration::TENANT_NOT_FOUND_MESSAGE
                : 'The caller cannot access the current tenant.',
        );
    }
}
