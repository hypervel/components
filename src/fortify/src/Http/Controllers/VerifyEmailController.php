<?php

declare(strict_types=1);

namespace Hypervel\Fortify\Http\Controllers;

use Hypervel\Fortify\Contracts\VerifyEmailResponse;
use Hypervel\Foundation\Auth\EmailVerificationRequest;
use Hypervel\Routing\Controller;

class VerifyEmailController extends Controller
{
    /**
     * Mark the authenticated user's email address as verified.
     */
    public function __invoke(EmailVerificationRequest $request): VerifyEmailResponse
    {
        $request->fulfill();

        return app(VerifyEmailResponse::class);
    }
}
