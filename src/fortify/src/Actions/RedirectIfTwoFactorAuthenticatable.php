<?php

declare(strict_types=1);

namespace Hypervel\Fortify\Actions;

use Closure;
use Hypervel\Auth\Events\Failed;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Contracts\Config\Repository as Config;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Fortify\Concerns\DispatchesEvents;
use Hypervel\Fortify\Contracts\RedirectsIfTwoFactorAuthenticatable;
use Hypervel\Fortify\Contracts\TwoFactorAuthenticationUser;
use Hypervel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Hypervel\Fortify\Fortify;
use Hypervel\Fortify\LoginRateLimiter;
use Hypervel\Fortify\TwoFactorAuthenticatable;
use Hypervel\Http\Request;
use Hypervel\Support\Timebox;
use Hypervel\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

use function in_array;

class RedirectIfTwoFactorAuthenticatable implements RedirectsIfTwoFactorAuthenticatable
{
    use DispatchesEvents;

    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected LoginRateLimiter $limiter,
        protected readonly Config $config,
    ) {
    }

    /**
     * Handle the incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $callback = Fortify::authenticateUsingCallback();

        if ($callback instanceof Closure) {
            $user = $this->validateUsingCustomCallback($request, $callback);

            if ($this->hasEnabledTwoFactorAuthentication($user)) {
                return $this->twoFactorChallengeResponse($request, $user);
            }

            // The callback may check a one-time code or call another service, so it runs once:
            // AttemptToAuthenticate signs in this user instead of calling it again.
            $request->attributes->set(AttemptToAuthenticate::VALIDATED_USER_ATTRIBUTE, $user);

            return $next($request);
        }

        $user = $this->provider()->retrieveByCredentials($request->only(Fortify::username(), 'password'));

        // Verifying a password blocks the worker, so it happens here only when this step answers
        // the request. Every other sign-in is verified once, by the guard in AttemptToAuthenticate.
        if (! $this->hasEnabledTwoFactorAuthentication($user)) {
            return $next($request);
        }

        $this->validateCredentials($request, $user);

        return $this->twoFactorChallengeResponse($request, $user);
    }

    /**
     * Determine if the given user has enabled two factor authentication.
     *
     * @phpstan-assert-if-true Authenticatable&Model&TwoFactorAuthenticationUser $user
     */
    protected function hasEnabledTwoFactorAuthentication(?Authenticatable $user): bool
    {
        if ($user === null || ! in_array(TwoFactorAuthenticatable::class, class_uses_recursive($user), true)) {
            return false;
        }

        /** @var Authenticatable&Model&TwoFactorAuthenticationUser $user */
        return $user->hasEnabledTwoFactorAuthentication();
    }

    /**
     * Attempt to authenticate using a custom callback.
     *
     * @throws ValidationException
     */
    protected function validateUsingCustomCallback(Request $request, Closure $callback): Authenticatable
    {
        return (new Timebox)->call(function (Timebox $timebox) use ($request, $callback): Authenticatable {
            $user = $callback($request);

            if (! $user instanceof Authenticatable || ! Fortify::allowsLogin($user)) {
                $this->fireFailedEvent($request, $user instanceof Authenticatable ? $user : null);

                $this->throwFailedAuthenticationException($request);
            }

            // Only failed attempts need a fixed duration, so successful logins skip the wait, as SessionGuard does.
            $timebox->returnEarly();

            return $user;
        }, $this->config->integer('auth.timebox_duration'));
    }

    /**
     * Attempt to validate the incoming credentials for the given user.
     *
     * @throws ValidationException
     */
    protected function validateCredentials(Request $request, Authenticatable $user): void
    {
        $provider = $this->provider();

        (new Timebox)->call(function (Timebox $timebox) use ($request, $provider, $user): void {
            $password = $request->input('password');

            if (! $provider->validateCredentials($user, ['password' => $password]) || ! Fortify::allowsLogin($user)) {
                $this->fireFailedEvent($request, $user);

                $this->throwFailedAuthenticationException($request);
            }

            if ($this->config->boolean('hashing.rehash_on_login')) {
                $provider->rehashPasswordIfRequired($user, ['password' => $password]);
            }

            // Only failed attempts need a fixed duration, so successful logins skip the wait, as SessionGuard does.
            $timebox->returnEarly();
        }, $this->config->integer('auth.timebox_duration'));
    }

    /**
     * Get the current guard's user provider.
     */
    protected function provider(): UserProvider
    {
        $provider = Fortify::guard()->getProvider();

        if ($provider === null) {
            throw new RuntimeException('Fortify password authentication requires a guard with a user provider.');
        }

        return $provider;
    }

    /**
     * Throw a failed authentication validation exception.
     *
     * @throws ValidationException
     */
    protected function throwFailedAuthenticationException(Request $request): never
    {
        $this->limiter->increment($request);

        throw ValidationException::withMessages([
            Fortify::username() => [trans('auth.failed')],
        ]);
    }

    /**
     * Fire the failed authentication attempt event with the given arguments.
     */
    protected function fireFailedEvent(Request $request, ?Authenticatable $user = null): void
    {
        $this->dispatchIfListening(
            Failed::class,
            static fn (): Failed => new Failed(Fortify::guardName(), $user, [
                Fortify::username() => $request->{Fortify::username()},
                'password' => $request->input('password'),
            ]),
        );
    }

    /**
     * Get the two factor authentication enabled response.
     */
    protected function twoFactorChallengeResponse(Request $request, Authenticatable&Model $user): Response
    {
        $request->session()->put([
            'login.id' => $user->getKey(),
            'login.remember' => $request->boolean('remember'),
            'login.guard' => Fortify::guardName(),
            'login.tenant' => Fortify::currentTenantKey(),
        ]);

        $this->dispatchIfListening(
            TwoFactorAuthenticationChallenged::class,
            static fn (): TwoFactorAuthenticationChallenged => new TwoFactorAuthenticationChallenged($user),
        );

        return $request->wantsJson()
            ? response()->json(['two_factor' => true])
            : redirect()->route('two-factor.login');
    }
}
