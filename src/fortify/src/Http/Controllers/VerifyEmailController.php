<?php

declare(strict_types=1);

namespace Hypervel\Fortify\Http\Controllers;

use Hypervel\Auth\Events\Verified;
use Hypervel\Fortify\Concerns\DispatchesEvents;
use Hypervel\Fortify\Contracts\VerifyEmailResponse;
use Hypervel\Fortify\Http\Requests\VerifyEmailRequest;
use Hypervel\Routing\Controller;

class VerifyEmailController extends Controller
{
    use DispatchesEvents;

    /**
     * Mark the authenticated user's email address as verified.
     */
    public function __invoke(VerifyEmailRequest $request): VerifyEmailResponse
    {
        $user = $request->user();

        // @phpstan-ignore method.nonObject (Fortify's verification routes require authentication)
        if ($user->hasVerifiedEmail()) {
            return app(VerifyEmailResponse::class);
        }

        // @phpstan-ignore method.nonObject (Fortify's verification routes require authentication)
        if ($user->markEmailAsVerified()) {
            $this->dispatchIfListening(
                Verified::class,
                // @phpstan-ignore argument.type (Fortify's verification routes require authentication)
                fn (): Verified => new Verified($user),
            );
        }

        return app(VerifyEmailResponse::class);
    }
}
