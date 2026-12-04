<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Middleware;

use Closure;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Events\CrossTenantSessionAttempt;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\TenancyManager;

class VerifyTenantSession
{
    /**
     * Create the tenant-session middleware.
     */
    public function __construct(
        protected TenancyManager $tenancy,
        protected AuthFactory $auth,
        protected DomainRoleRegistry $roles,
        protected Dispatcher $events,
    ) {
    }

    /**
     * Bind an authenticated session to the current tenant.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $tenantKey = $this->tenancy->tenantKey();
        $role = $this->tenancy->currentRole();

        if (
            $tenantKey === null
            || $role === null
            || ! $this->roles->bindsTenantSession($role)
        ) {
            return $next($request);
        }

        if (! $request->hasSession()) {
            throw MisconfigurationException::because(
                'tenant session verification requires StartSession to run first. Register StartSession before the tenancy session middleware.',
            );
        }

        $guard = $this->auth->guard($role->guard);

        if (! $guard instanceof StatefulGuard) {
            throw MisconfigurationException::because(
                "tenant role [{$role->name}] uses session policy [{$role->session}] but guard [{$role->guard}] is not stateful. Configure a stateful guard or remove the role's session policy.",
            );
        }

        $session = $request->session();
        $bindingKey = "_tenancy.binding.v1.{$role->guard}";

        if (! $guard->check()) {
            // A downstream exception whose own reporting or rendering fails escapes past this
            // middleware and is rendered by an enclosing pipeline slice, so ordinary
            // post-handler code is skipped while the outer session middleware still persists
            // and cookies the regenerated session. Bind on both exits.
            try {
                return $next($request);
            } finally {
                if ($guard->check()) {
                    $session->put($bindingKey, $tenantKey);
                }
            }
        }

        $boundTenantKey = $session->get($bindingKey);

        if ($boundTenantKey === null) {
            $session->put($bindingKey, $tenantKey);

            return $next($request);
        }

        if ($boundTenantKey === $tenantKey) {
            return $next($request);
        }

        try {
            $this->terminateSession($guard, $request);
        } finally {
            $this->events->dispatch(new CrossTenantSessionAttempt(
                guard: $role->guard,
                boundTenantKey: is_string($boundTenantKey)
                    ? $boundTenantKey
                    : '[invalid]',
                currentTenantKey: $tenantKey,
            ));
        }

        throw TenantMismatchException::forSession();
    }

    /**
     * Terminate a mismatched session independently of guard failures.
     */
    private function terminateSession(
        StatefulGuard $guard,
        Request $request,
    ): void {
        $session = $request->session();

        // Session teardown must not depend on an earlier guard read having
        // warmed its user state; that incidental ordering can change.
        try {
            $guard->logout();
        } finally {
            try {
                $session->invalidate();
            } finally {
                $session->regenerateToken();
            }
        }
    }
}
