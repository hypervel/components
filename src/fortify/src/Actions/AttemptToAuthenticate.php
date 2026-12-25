<?php

declare(strict_types=1);

namespace Hypervel\Fortify\Actions;

use Closure;
use Hypervel\Auth\Events\Failed;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Config\Repository as Config;
use Hypervel\Fortify\Concerns\DispatchesEvents;
use Hypervel\Fortify\Fortify;
use Hypervel\Fortify\LoginRateLimiter;
use Hypervel\Http\Request;
use Hypervel\Support\Timebox;
use Hypervel\Validation\ValidationException;

class AttemptToAuthenticate
{
    use DispatchesEvents;

    /**
     * The request attribute holding a user the custom callback has already authenticated.
     */
    public const string VALIDATED_USER_ATTRIBUTE = 'fortify.validated_user';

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
     *
     * @throws ValidationException
     */
    public function handle(Request $request, Closure $next): mixed
    {
        if (Fortify::authenticateUsingCallback() instanceof Closure) {
            return $this->handleUsingCustomCallback($request, $next);
        }

        $credentials = $request->only(Fortify::username(), 'password');
        $remember = $request->boolean('remember');

        $authenticated = Fortify::hasLoginRestriction()
            ? Fortify::guard()->attemptWhen(
                $credentials,
                static fn (Authenticatable $user): bool => Fortify::allowsLogin($user),
                $remember,
            )
            : Fortify::guard()->attempt($credentials, $remember);

        if ($authenticated) {
            return $next($request);
        }

        $this->throwFailedAuthenticationException($request);
    }

    /**
     * Attempt to authenticate using a custom callback.
     *
     * @throws ValidationException
     */
    protected function handleUsingCustomCallback(Request $request, Closure $next): mixed
    {
        $callback = Fortify::authenticateUsingCallback();

        $user = $request->attributes->get(self::VALIDATED_USER_ATTRIBUTE);
        $request->attributes->remove(self::VALIDATED_USER_ATTRIBUTE);

        $user ??= (new Timebox)->call(function (Timebox $timebox) use ($request, $callback): Authenticatable {
            $user = $callback instanceof Closure ? $callback($request) : null;

            if (! $user instanceof Authenticatable || ! Fortify::allowsLogin($user)) {
                $this->fireFailedEvent($request, $user instanceof Authenticatable ? $user : null);

                $this->throwFailedAuthenticationException($request);
            }

            // Only failed attempts need a fixed duration, so successful logins skip the wait, as SessionGuard does.
            $timebox->returnEarly();

            return $user;
        }, $this->config->integer('auth.timebox_duration'));

        Fortify::guard()->login($user, $request->boolean('remember'));

        return $next($request);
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
}
