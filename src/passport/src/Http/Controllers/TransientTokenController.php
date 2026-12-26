<?php

declare(strict_types=1);

namespace Hypervel\Passport\Http\Controllers;

use Hypervel\Auth\Access\AuthorizationException;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Passport\ApiTokenCookieFactory;
use Hypervel\Passport\Passport;

class TransientTokenController
{
    /**
     * Create a new controller instance.
     */
    public function __construct(
        protected ApiTokenCookieFactory $cookieFactory,
    ) {
    }

    /**
     * Get a fresh transient token cookie for the authenticated user.
     */
    public function refresh(Request $request): Response
    {
        $user = $request->user();

        if (! (Passport::tenancyIntegration()?->allowsUser($user) ?? true)) {
            throw new AuthorizationException;
        }

        return (new Response('Refreshed.'))->withCookie($this->cookieFactory->make(
            // @phpstan-ignore method.nonObject (Passport's approval routes require authentication)
            $user->getAuthIdentifier(),
            // @phpstan-ignore argument.type (a started session has a token)
            $request->session()->token()
        ));
    }
}
