<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Auth\AuthManager;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Session\Session;
use Hypervel\Support\Facades\Date;

use function array_flip;
use function array_intersect_key;
use function hash;

class AuthenticationContext
{
    protected const string REQUEST_SESSION_KEY = 'oidc.requested_authentication';

    /**
     * Keep authentication evidence in the current browser session, never on the service.
     */
    public function __construct(protected AuthManager $auth, protected Session $session)
    {
    }

    /**
     * Record an actual authentication, with assurance supplied by the authenticating application.
     *
     * @param list<string> $amr
     */
    public function recordAuthentication(string $guard, ?int $time = null, ?string $acr = null, array $amr = []): void
    {
        $this->session->put($this->sessionKey($guard), [
            // @phpstan-ignore argument.type (called after the guard authenticated a user)
            ...$this->identity($this->auth->guard($guard)->user(), $this->auth->getUserProviderName($guard)),
            'auth_time' => $time ?? Date::now()->unix(),
            'acr' => $acr,
            'amr' => $amr,
        ]);
    }

    /**
     * Return evidence only for the guard's current principal and provider.
     *
     * @return null|array{auth_time: int, acr: null|string, amr: list<string>}
     */
    public function evidence(string $guard): ?array
    {
        $user = $this->auth->guard($guard)->user();
        $evidence = $this->session->get($this->sessionKey($guard));

        if ($user === null || $evidence === null
            || $this->identity($user, $this->auth->getUserProviderName($guard)) !== array_intersect_key($evidence, array_flip(['user_id', 'provider']))) {
            return null;
        }

        return [
            'auth_time' => $evidence['auth_time'],
            'acr' => $evidence['acr'],
            'amr' => $evidence['amr'],
        ];
    }

    /**
     * Return the actual authentication time, or null when no matching proof is known.
     */
    public function authenticationTime(string $guard): ?int
    {
        return $this->evidence($guard)['auth_time'] ?? null;
    }

    /**
     * Forget the evidence when a guard's browser identity ends.
     */
    public function forgetAuthentication(string $guard): void
    {
        $this->session->forget($this->sessionKey($guard));
    }

    /**
     * Expose the validated request to the application's authentication UI.
     *
     * @internal populated by the authorization listener
     * @param list<string> $acrValues
     */
    public function setRequestedAuthentication(array $acrValues, ?string $loginHint): void
    {
        $this->session->put(self::REQUEST_SESSION_KEY, ['acr_values' => $acrValues, 'login_hint' => $loginHint]);
    }

    /**
     * Clear UI preferences after approval; they are never authorization evidence.
     *
     * @internal called by the authorization listener
     */
    public function forgetRequestedAuthentication(): void
    {
        $this->session->forget(self::REQUEST_SESSION_KEY);
    }

    /**
     * Return the requested assurance classes in preference order.
     *
     * @return list<string>
     */
    public function requestedAcrValues(): array
    {
        return $this->session->get(self::REQUEST_SESSION_KEY)['acr_values'] ?? [];
    }

    /**
     * Return the client's login hint for display or routing, never as authentication evidence.
     */
    public function loginHint(): ?string
    {
        return $this->session->get(self::REQUEST_SESSION_KEY)['login_hint'] ?? null;
    }

    /**
     * Bind evidence to the same identity even when providers share a user model.
     *
     * @return array{user_id: string, provider: null|string}
     */
    protected function identity(Authenticatable $user, ?string $provider): array
    {
        return ['user_id' => (string) $user->getAuthIdentifier(), 'provider' => $provider];
    }

    /**
     * Keep guard names containing dots separate from session key nesting.
     */
    protected function sessionKey(string $guard): string
    {
        return 'oidc.authentication.' . hash('xxh128', $guard);
    }
}
