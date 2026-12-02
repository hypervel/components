<?php

declare(strict_types=1);

namespace Hypervel\Fortify\Http\Responses;

use Hypervel\Auth\AuthenticationRedirects;
use Hypervel\Contracts\Config\Repository as Config;
use Hypervel\Fortify\Contracts\PasswordResetResponse as PasswordResetResponseContract;
use Hypervel\Fortify\Fortify;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PasswordResetResponse implements PasswordResetResponseContract
{
    /**
     * Create a new response instance.
     */
    public function __construct(
        protected string $status,
    ) {
    }

    /**
     * Create an HTTP response that represents the object.
     */
    public function toResponse(Request $request): Response
    {
        if ($request->wantsJson()) {
            return new JsonResponse(['message' => trans($this->status)], 200);
        }

        $login = app(Config::class)->boolean('fortify.views')
            ? static fn (): ?string => AuthenticationRedirects::guestDestination($request)
            : null;

        return redirect(Fortify::redirects('password-reset', $login, $request))
            ->with('status', trans($this->status));
    }
}
