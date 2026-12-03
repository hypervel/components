<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Http\Responses;

use Hypervel\Http\Request;
use Hypervel\Oidc\Contracts\LoggedOutResponse as LoggedOutResponseContract;
use Symfony\Component\HttpFoundation\Response;

class LoggedOutResponse implements LoggedOutResponseContract
{
    /**
     * Confirm logout when no registered redirect destination was requested.
     */
    public function toResponse(Request $request): Response
    {
        return new Response('You have been logged out.', headers: ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
