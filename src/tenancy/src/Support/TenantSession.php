<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Support;

use Closure;
use Hypervel\Auth\SessionGuard;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Session\Session;

/** @internal */
class TenantSession
{
    /**
     * End authentication on this device, even if resolving or logging out the guard fails.
     *
     * @param Closure(): ?StatefulGuard $resolveGuard
     */
    public static function terminate(Session $session, Closure $resolveGuard): void
    {
        try {
            $guard = $resolveGuard();
            if ($guard instanceof SessionGuard) {
                $guard->logoutCurrentDevice();
            } else {
                $guard?->logout();
            }
        } finally {
            try {
                $session->invalidate();
            } finally {
                $session->regenerateToken();
            }
        }
    }
}
