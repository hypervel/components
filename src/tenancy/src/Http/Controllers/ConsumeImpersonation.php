<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Controllers;

use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Tenancy\TenantImpersonation;
use SensitiveParameter;

class ConsumeImpersonation
{
    /**
     * Create the impersonation controller.
     */
    public function __construct(
        protected TenantImpersonation $impersonation,
    ) {
    }

    /**
     * Consume a one-time tenant impersonation.
     */
    public function __invoke(
        Request $request,
        #[SensitiveParameter]
        string $token,
    ): RedirectResponse {
        return $this->impersonation->consume($request, $token);
    }
}
