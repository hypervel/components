<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Middleware;

use Closure;
use Hypervel\Http\Request;
use Hypervel\Tenancy\TenancyManager;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function in_array;

class RestrictToDomainRoles
{
    /**
     * Create the domain-role restriction middleware.
     */
    public function __construct(
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Restrict the request to the named effective roles.
     */
    public function handle(
        Request $request,
        Closure $next,
        string ...$roles,
    ): mixed {
        $role = $this->tenancy->currentRole();

        if (
            $role === null
            || ! in_array($role->name, $roles, true)
        ) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
