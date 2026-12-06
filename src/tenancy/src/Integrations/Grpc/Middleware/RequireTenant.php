<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Grpc\Middleware;

use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\StatusCode;
use Hypervel\Tenancy\Http\Middleware\RequireTenant as HttpRequireTenant;
use Hypervel\Tenancy\Integrations\Grpc\GrpcIntegration;

class RequireTenant extends HttpRequireTenant
{
    /**
     * Throw the tenant-requirement denial.
     */
    protected function deny(): never
    {
        throw new RpcException(
            StatusCode::NotFound,
            GrpcIntegration::TENANT_NOT_FOUND_MESSAGE,
        );
    }
}
