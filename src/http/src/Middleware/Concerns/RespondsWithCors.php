<?php

declare(strict_types=1);

namespace Hypervel\Http\Middleware\Concerns;

use Closure;
use Fruitcake\Cors\CorsService;
use Hypervel\Http\Request;
use Symfony\Component\HttpFoundation\Response;

trait RespondsWithCors
{
    /**
     * Handle a CORS preflight or actual request and apply Vary headers.
     */
    protected function respondWithCors(
        CorsService $cors,
        Request $request,
        Closure $next,
        bool $varyOrigin,
    ): Response {
        $response = $cors->isPreflightRequest($request)
            ? $cors->handlePreflightRequest($request)
            : $cors->addActualRequestHeaders($next($request), $request);

        if ($request->getMethod() === 'OPTIONS') {
            $cors->varyHeader($response, 'Access-Control-Request-Method');
        }

        if ($varyOrigin) {
            $cors->varyHeader($response, 'Origin');
        }

        return $response;
    }
}
