<?php

declare(strict_types=1);

namespace Hypervel\Grpc\Integrations\Tenancy\Middleware;

use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\StatusCode;
use Hypervel\Tenancy\Http\Middleware\CheckTenantMaintenance as HttpCheckTenantMaintenance;

class CheckTenantMaintenance extends HttpCheckTenantMaintenance
{
    /**
     * Throw the tenant-maintenance denial.
     */
    protected function deny(?int $retryAfter): never
    {
        $exception = new RpcException(
            StatusCode::Unavailable,
            'Service Unavailable',
        );

        if ($retryAfter !== null) {
            $exception = $exception->withRetryAfter((float) $retryAfter);
        }

        throw $exception;
    }
}
