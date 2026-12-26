<?php

declare(strict_types=1);

namespace Hypervel\WebSocketServer\Middleware;

use Closure;
use Hypervel\Http\Origin;
use Hypervel\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

use function array_any;
use function count;
use function implode;
use function in_array;

class ValidateOrigin
{
    /**
     * Specify the additional origins allowed to open the WebSocket.
     */
    public static function allow(string ...$origins): string
    {
        return $origins === [] ? static::class : static::class . ':' . implode(',', $origins);
    }

    /**
     * Reject browser handshakes from origins the endpoint has not allowed.
     *
     * @param Closure(Request): (Response) $next
     *
     * @throws AccessDeniedHttpException
     */
    public function handle(Request $request, Closure $next, string ...$origins): Response
    {
        $headers = $request->headers->all('origin');

        // Browsers always send an Origin header on a handshake; other clients carry no ambient cookies.
        if ($headers === [] || in_array('*', $origins, true)) {
            return $next($request);
        }

        // @phpstan-ignore argument.type (a received header has a string value)
        $origin = count($headers) === 1 ? Origin::fromHeader($headers[0]) : null;

        // A browser sends the application's cookies only to the host it connects to, so an Origin
        // equal to the request's own origin means one of the application's pages opened the socket.
        if ($origin !== null && (
            $origin === Origin::normalize($request->getSchemeAndHttpHost())
            || array_any($origins, static fn (string $allowed): bool => Origin::matches($origin, $allowed))
        )) {
            return $next($request);
        }

        throw new AccessDeniedHttpException('The request origin is not allowed.');
    }
}
