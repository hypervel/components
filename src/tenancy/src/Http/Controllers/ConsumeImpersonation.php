<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Controllers;

use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Tenancy\TenantImpersonation;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function is_string;
use function trim;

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
    public function __invoke(Request $request): RedirectResponse
    {
        $token = $request->query('token');
        if (! is_string($token) || trim($token) === '') {
            throw new NotFoundHttpException;
        }

        return $this->impersonation->consume($request, $token);
    }
}
