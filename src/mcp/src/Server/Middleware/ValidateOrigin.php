<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server\Middleware;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Http\Origin;
use Hypervel\Http\Request;
use Hypervel\Mcp\Enums\ErrorCode;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Symfony\Component\HttpFoundation\Response;

use function array_any;
use function count;
use function is_string;

class ValidateOrigin
{
    /**
     * The callback used to resolve the proved serving origin for the current request.
     *
     * @var null|Closure(): ?string
     */
    protected static ?Closure $servingOriginResolver = null;

    /**
     * Create the origin middleware.
     */
    public function __construct(protected Repository $config)
    {
    }

    /**
     * Reject browser origins that the application has not allowed.
     *
     * @param Closure(Request): (Response) $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $origins = $request->headers->all('origin');

        // @phpstan-ignore argument.type (a received header has a string value)
        if ($origins === [] || (count($origins) === 1 && $this->allowed($origins[0]))) {
            return $next($request);
        }

        return response()->json([
            'jsonrpc' => '2.0',
            'error' => [
                'code' => ErrorCode::INVALID_REQUEST->value,
                'message' => 'Forbidden: The request origin is not allowed.',
            ],
        ], 403);
    }

    /**
     * Determine whether the request origin is allowed.
     */
    protected function allowed(string $origin): bool
    {
        $normalized = Origin::fromHeader($origin);

        if ($normalized === null) {
            return false;
        }

        $servingOrigin = static::$servingOriginResolver !== null
            ? (static::$servingOriginResolver)()
            : null;

        if ($servingOrigin !== null && $normalized === Origin::normalize($servingOrigin)) {
            return true;
        }

        // Trust configured origins, never the incoming request's Host header.
        if ($normalized === Origin::normalize($this->config->string('app.url'))) {
            return true;
        }

        // Unlike upstream, loopback origins are not trusted implicitly: a local web app on the
        // browser user's machine is not necessarily one the server operator trusts.
        return array_any(
            // @phpstan-ignore hypervel.untypedConfigRead (An origin may be configured as one string or a list.)
            Arr::wrap($this->config->get('mcp.allowed_origins')),
            static fn (mixed $allowed): bool => is_string($allowed) && Origin::matches($normalized, $allowed),
        );
    }

    /**
     * Register the callback that resolves the proved serving origin.
     *
     * The callback persists in shared static state for the worker lifetime and
     * runs on every browser origin check across all coroutines.
     *
     * @internal
     *
     * @param null|Closure(): ?string $resolver
     */
    #[BootOnly]
    public static function resolveServingOriginUsing(?Closure $resolver): void
    {
        static::$servingOriginResolver = $resolver;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$servingOriginResolver = null;
    }
}
