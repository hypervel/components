<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Controllers;

use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Tenancy\TenantSessionHandoff;
use SensitiveParameter;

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
    public function __invoke(
        Request $request,
        #[SensitiveParameter]
        string $token,
    ): RedirectResponse {
        return $this->handoff->consume($request, $token);
    }
}
