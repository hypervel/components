<?php

declare(strict_types=1);

namespace Hypervel\Grpc\Integrations\Tenancy\Middleware;

use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Grpc\StatusCode;
use Hypervel\Tenancy\Http\Middleware\RequireTenant as HttpRequireTenant;

class RequireTenant extends HttpRequireTenant
{
    /**
     * Throw the tenant-requirement denial.
     */
    protected function deny(): never
    {
        throw new RpcException(
            StatusCode::NotFound,
            TenancyIntegration::TENANT_NOT_FOUND_MESSAGE,
        );
    }
}
