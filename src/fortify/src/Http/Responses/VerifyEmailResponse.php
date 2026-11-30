<?php

declare(strict_types=1);

namespace Hypervel\Fortify\Http\Responses;

use GuzzleHttp\Psr7\Uri;
use Hypervel\Fortify\Contracts\VerifyEmailResponse as VerifyEmailResponseContract;
use Hypervel\Fortify\Fortify;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyEmailResponse implements VerifyEmailResponseContract
{
    public function toResponse(Request $request): Response
    {
        if ($request->wantsJson()) {
            return new JsonResponse('', 204);
        }

        return redirect()->intended(static fn (): string => (string) Uri::withQueryValue(
            new Uri(Fortify::redirects('email-verification', request: $request)),
            'verified',
            '1',
        ));
    }
}
