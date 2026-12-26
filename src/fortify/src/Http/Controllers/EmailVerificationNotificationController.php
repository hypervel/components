<?php

declare(strict_types=1);

namespace Hypervel\Fortify\Http\Controllers;

use Hypervel\Contracts\Support\Responsable;
use Hypervel\Fortify\Contracts\EmailVerificationNotificationSentResponse;
use Hypervel\Fortify\Http\Responses\RedirectAsIntended;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\Request;
use Hypervel\Routing\Controller;

class EmailVerificationNotificationController extends Controller
{
    /**
     * Send a new email verification notification.
     */
    public function store(Request $request): JsonResponse|Responsable
    {
        $user = $request->user();

        // @phpstan-ignore method.nonObject (Fortify's verification routes require authentication)
        if ($user->hasVerifiedEmail()) {
            return $request->wantsJson()
                ? new JsonResponse('', 204)
                : app(RedirectAsIntended::class, ['name' => 'email-verification']);
        }

        // @phpstan-ignore method.nonObject (Fortify's verification routes require authentication)
        $user->sendEmailVerificationNotification();

        return app(EmailVerificationNotificationSentResponse::class);
    }
}
