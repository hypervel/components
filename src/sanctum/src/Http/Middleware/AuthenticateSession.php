<?php

declare(strict_types=1);

namespace Hypervel\Sanctum\Http\Middleware;

use Closure;
use Hypervel\Auth\AuthenticationException;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Session\Middleware\AuthenticatesSessions;
use Hypervel\Http\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_values;
use function explode;
use function hash_equals;
use function is_array;
use function is_string;

class AuthenticateSession implements AuthenticatesSessions
{
    /**
     * Create a new middleware instance.
     */
    public function __construct(
        protected AuthFactory $auth,
        protected Repository $config,
    ) {
    }

    /**
     * Handle an incoming request.
     *
     * @throws AuthenticationException
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $guards = [];

        foreach ($this->sanctumSessionGuards() as $name) {
            $guard = $this->auth->guard($name);

            // Differs from upstream Sanctum's `instanceof SessionGuard`: Hypervel's StatefulGuard
            // contract provides the remember-cookie methods so custom stateful guards are validated too.
            if ($guard instanceof StatefulGuard) {
                $guards[$name] = $guard;
            }
        }

        $authenticatedGuards = [];

        foreach ($guards as $name => $guard) {
            if (($user = $guard->user()) !== null) {
                $authenticatedGuards[$name] = [$guard, $user];
            }
        }

        if ($authenticatedGuards === []) {
            return $next($request);
        }

        $guardsToLogout = [];
        $session = $request->session();

        foreach ($authenticatedGuards as $name => [$guard, $user]) {
            $passwordHash = $user->getAuthPassword();
            $hasStaleRecallerHash = $guard->viaRemember()
                && ! $this->validateRecallerPasswordHash($request, $guard, $passwordHash);
            $storedHash = $session->get('password_hash_' . $name);
            $hasStaleSessionHash = $storedHash !== null
                && ! $this->validatePasswordHash($guard, $passwordHash, $storedHash);

            if ($hasStaleRecallerHash || $hasStaleSessionHash) {
                $guardsToLogout[] = (string) $name;
            }
        }

        if ($guardsToLogout !== []) {
            foreach ($guardsToLogout as $name) {
                $guards[$name]->logoutCurrentDevice();
            }

            $request->session()->flush();

            throw new AuthenticationException('Unauthenticated.', [...$guardsToLogout, 'sanctum']);
        }

        $response = $next($request);

        foreach ($guards as $name => $guard) {
            if ($guard->hasUser() && ($user = $guard->user()) !== null) {
                $this->storePasswordHashInSession($request, (string) $name, $guard, $user);
            }
        }

        return $response;
    }

    /**
     * Get the session guards declared by the application's sanctum guards.
     *
     * The union across every sanctum-driver guard entry: password-hash
     * invalidation applies to any session guard participating in stateful
     * sanctum authentication anywhere in the application.
     *
     * @return list<string>
     */
    protected function sanctumSessionGuards(): array
    {
        $sessionGuards = [];

        foreach ($this->config->array('auth.guards') as $guard) {
            if (! is_array($guard) || ($guard['driver'] ?? null) !== 'sanctum') {
                continue;
            }

            $declared = $guard['session_guards'] ?? null;

            if (! is_array($declared)) {
                continue;
            }

            foreach ($declared as $name) {
                if (is_string($name) && $name !== '') {
                    $sessionGuards[$name] = $name;
                }
            }
        }

        return array_values($sessionGuards);
    }

    /**
     * Store the user's current password hash in the session.
     */
    protected function storePasswordHashInSession(Request $request, string $guard, StatefulGuard $guardInstance, Authenticatable $user): void
    {
        $request->session()->put(
            "password_hash_{$guard}",
            $guardInstance->hashPasswordForCookie($user->getAuthPassword())
        );
    }

    /**
     * Validate the password hash against the stored value.
     *
     * Only HMAC artifacts are valid; Hypervel has no released raw-hash
     * session artifacts to accept.
     */
    protected function validatePasswordHash(StatefulGuard $guard, ?string $passwordHash, mixed $storedValue): bool
    {
        return is_string($storedValue)
            && hash_equals($guard->hashPasswordForCookie($passwordHash), $storedValue);
    }

    /**
     * Validate the remembered-login password hash against the current user's password.
     */
    protected function validateRecallerPasswordHash(Request $request, StatefulGuard $guard, ?string $passwordHash): bool
    {
        $recaller = $request->cookies->get($guard->getRecallerName());

        if (! is_string($recaller)) {
            return false;
        }

        return $this->validatePasswordHash(
            $guard,
            $passwordHash,
            explode('|', $recaller)[2] ?? null
        );
    }
}
