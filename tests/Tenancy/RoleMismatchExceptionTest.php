<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Tenancy\Exceptions\RoleMismatchException;
use Hypervel\Tests\TestCase;

class RoleMismatchExceptionTest extends TestCase
{
    /**
     * Assert role mismatches separate HTTP output from diagnostics.
     */
    public function testExposesNativeNotFoundContractAndReportContext(): void
    {
        $exception = RoleMismatchException::landlordOffHost(
            'tenant.example.com',
        );

        $this->assertSame(404, $exception->getStatusCode());
        $this->assertSame([], $exception->getHeaders());
        $this->assertSame('', $exception->getMessage());
        $this->assertStringContainsString(
            'tenant.example.com',
            $exception->diagnosticMessage(),
        );
        $this->assertSame(
            [
                'role_mismatch' => $exception->diagnosticMessage(),
            ],
            $exception->context(),
        );
    }

    /**
     * Assert landlord-surface conflicts identify the route-side remedy.
     */
    public function testReportsNonLandlordRouteOnLandlordHost(): void
    {
        $exception = RoleMismatchException::nonLandlordOnLandlordHost(
            'app',
            'admin.example.com',
        );

        $this->assertStringContainsString(
            'Route role [app]',
            $exception->diagnosticMessage(),
        );
        $this->assertStringContainsString(
            'configured landlord surface [admin.example.com]',
            $exception->diagnosticMessage(),
        );
        $this->assertStringContainsString(
            'Move the route to a tenant or central hostname',
            $exception->diagnosticMessage(),
        );
    }
}
