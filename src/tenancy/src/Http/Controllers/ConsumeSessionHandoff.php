<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Controllers;

use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Tenancy\TenantSessionHandoff;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function is_string;
use function trim;

class ConsumeSessionHandoff
{
    /**
     * Create the session-handoff controller.
     */
    public function __construct(
        protected TenantSessionHandoff $handoff,
    ) {
    }

    /**
     * Consume a one-time session handoff.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $token = $request->query('token');
        if (! is_string($token) || trim($token) === '') {
            throw new NotFoundHttpException;
        }

        return $this->handoff->consume($request, $token);
    }
}
