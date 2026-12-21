<?php

declare(strict_types=1);

namespace Hypervel\Fortify\Http\Controllers;

use Hypervel\Auth\AuthenticationRedirects;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Container\Container;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Fortify\Concerns\DispatchesEvents;
use Hypervel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Hypervel\Fortify\Contracts\TwoFactorAuthenticationUser;
use Hypervel\Fortify\Contracts\TwoFactorChallengeViewResponse;
use Hypervel\Fortify\Contracts\TwoFactorLoginResponse;
use Hypervel\Fortify\Events\TwoFactorAuthenticationFailed;
use Hypervel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Hypervel\Fortify\Fortify;
use Hypervel\Fortify\Http\Requests\TwoFactorLoginRequest;
use Hypervel\Http\Exceptions\HttpResponseException;
use Hypervel\Routing\Controller;
use Symfony\Component\HttpFoundation\Response;

use function is_string;

class TwoFactorAuthenticatedSessionController extends Controller
{
    use DispatchesEvents;

    /**
     * Create a new controller instance.
     */
    public function __construct(
        private readonly Container $container,
    ) {
    }

    /**
     * Show the two factor authentication challenge view.
     */
    public function create(TwoFactorLoginRequest $request): TwoFactorChallengeViewResponse
    {
        if (! $request->hasChallengedUser()) {
            $destination = AuthenticationRedirects::guestDestination($request);

            if ($destination === null) {
                abort(401);
            }

            // A fresh login must not return the user to an expired challenge.
            throw new HttpResponseException(redirect($destination));
        }

        return $this->container->make(TwoFactorChallengeViewResponse::class);
    }

    /**
     * Attempt to authenticate a new session using the two factor authentication code.
     */
    public function store(TwoFactorLoginRequest $request): Response|TwoFactorLoginResponse
    {
        /** @var Authenticatable&Model&TwoFactorAuthenticationUser $user */
        $user = $request->challengedUser();

        if (! $this->hasValidRecoveryCode($request, $user)
            && ! $request->hasValidCode()) {
            $this->dispatchIfListening(
                TwoFactorAuthenticationFailed::class,
                static fn (): TwoFactorAuthenticationFailed => new TwoFactorAuthenticationFailed($user),
            );

            return $this->container->make(FailedTwoFactorLoginResponse::class)->toResponse($request);
        }

        $this->dispatchIfListening(
            ValidTwoFactorAuthenticationCodeProvided::class,
            static fn (): ValidTwoFactorAuthenticationCodeProvided => new ValidTwoFactorAuthenticationCodeProvided($user),
        );

        Fortify::guard()->login($user, $request->remember());

        $request->session()->regenerate();

        return $this->container->make(TwoFactorLoginResponse::class);
    }

    /**
     * Determine if the request has a valid recovery code.
     */
    protected function hasValidRecoveryCode(TwoFactorLoginRequest $request, Authenticatable&Model&TwoFactorAuthenticationUser $user): bool
    {
        $code = $request->input('recovery_code');

        $valid = is_string($code)
            && $code !== ''
            && $user->consumeRecoveryCode($code);

        if ($valid) {
            $request->session()->forget(['login.id', 'login.guard', 'login.tenant']);
        }

        return $valid;
    }
}
