<?php

declare(strict_types=1);

namespace Hypervel\Http\Middleware;

use Closure;
use Hypervel\Http\Request;
use Hypervel\Support\Attributes\BootOnly;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function array_map;
use function array_values;
use function explode;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function str_starts_with;
use function trim;

class TrustProxies
{
    /**
     * The trusted proxies for the application.
     *
     * @var null|array<int, string>|string
     */
    protected array|string|null $proxies = null;

    /**
     * The trusted proxies headers for the application.
     *
     * @var int-mask-of<Request::HEADER_*>|string
     */
    protected int|string $headers = Request::HEADER_X_FORWARDED_FOR
        | Request::HEADER_X_FORWARDED_HOST
        | Request::HEADER_X_FORWARDED_PORT
        | Request::HEADER_X_FORWARDED_PROTO
        | Request::HEADER_X_FORWARDED_PREFIX
        | Request::HEADER_X_FORWARDED_AWS_ELB;

    /**
     * The proxies that have been configured to always be trusted.
     *
     * @var null|array<int, string>|string
     */
    protected static array|string|null $alwaysTrustProxies = null;

    /**
     * The proxies headers that have been configured to always be trusted.
     *
     * @var null|int-mask-of<Request::HEADER_*>
     */
    protected static ?int $alwaysTrustHeaders = null;

    /**
     * Handle an incoming request.
     *
     * @throws HttpException
     */
    public function handle(Request $request, Closure $next): Response
    {
        $request::setTrustedProxies([], $this->getTrustedHeaderNames());

        $this->setTrustedProxyIpAddresses($request);

        $this->normalizeForwardedPrefix($request);

        return $next($request);
    }

    /**
     * Ensure the X-Forwarded-Prefix header only contains valid URL paths.
     */
    protected function normalizeForwardedPrefix(Request $request): void
    {
        if (! $request->headers->has('X-Forwarded-Prefix')) {
            return;
        }

        $prefixes = [];

        foreach (explode(',', (string) $request->headers->get('X-Forwarded-Prefix')) as $prefix) {
            $prefix = trim($prefix);

            if ($prefix !== '' && ! str_starts_with($prefix, '/')) {
                $prefix = '/' . $prefix;
            }

            if (preg_match('#^(/[A-Za-z0-9\-._~%!$&*+;=:@]+)*/?$#D', $prefix) !== 1) {
                $request->headers->remove('X-Forwarded-Prefix');

                return;
            }

            $prefixes[] = $prefix;
        }

        $request->headers->set('X-Forwarded-Prefix', implode(', ', $prefixes));
    }

    /**
     * Set the trusted proxies on the request.
     */
    protected function setTrustedProxyIpAddresses(Request $request): void
    {
        $trustedIps = $this->proxies();

        // Laravel Cloud, Forge, and Vapor proxy discovery has no Hypervel equivalent.

        if ($trustedIps === '*' || $trustedIps === '**') {
            $this->setTrustedProxyIpAddressesToTheCallingIp($request);

            return;
        }

        $trustedIps = is_string($trustedIps)
            ? array_map(trim(...), explode(',', $trustedIps))
            : $trustedIps;

        if (is_array($trustedIps)) {
            $this->setTrustedProxyIpAddressesToSpecificIps($request, $trustedIps);
        }
    }

    /**
     * Specify the IP addresses to trust explicitly.
     *
     * @param array<int, string> $trustedIps
     */
    protected function setTrustedProxyIpAddressesToSpecificIps(Request $request, array $trustedIps): void
    {
        $request->setTrustedProxies(array_values($trustedIps), $this->getTrustedHeaderNames());
    }

    /**
     * Trust the proxy that connected to the server.
     */
    protected function setTrustedProxyIpAddressesToTheCallingIp(Request $request): void
    {
        $request->setTrustedProxies(['REMOTE_ADDR'], $this->getTrustedHeaderNames());
    }

    /**
     * Resolve the trusted-header bitmask.
     *
     * @return int-mask-of<Request::HEADER_*> a bit field of Request::HEADER_*, to set which headers to trust from your proxies
     */
    protected function getTrustedHeaderNames(): int
    {
        $headers = $this->headers();

        if (is_int($headers)) {
            return $headers;
        }

        return match ($headers) {
            'HEADER_X_FORWARDED_AWS_ELB' => Request::HEADER_X_FORWARDED_AWS_ELB,
            'HEADER_FORWARDED' => Request::HEADER_FORWARDED,
            'HEADER_X_FORWARDED_FOR' => Request::HEADER_X_FORWARDED_FOR,
            'HEADER_X_FORWARDED_HOST' => Request::HEADER_X_FORWARDED_HOST,
            'HEADER_X_FORWARDED_PORT' => Request::HEADER_X_FORWARDED_PORT,
            'HEADER_X_FORWARDED_PROTO' => Request::HEADER_X_FORWARDED_PROTO,
            'HEADER_X_FORWARDED_PREFIX' => Request::HEADER_X_FORWARDED_PREFIX,
            'HEADER_X_FORWARDED_ALL' => Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PREFIX | Request::HEADER_X_FORWARDED_AWS_ELB,
            'HEADER_X_FORWARDED_TRAEFIK' => Request::HEADER_X_FORWARDED_TRAEFIK,
            default => throw new InvalidArgumentException("Unsupported trusted header configuration [{$headers}]."),
        };
    }

    /**
     * Get the trusted headers.
     *
     * @return int-mask-of<Request::HEADER_*>|string
     */
    protected function headers(): int|string
    {
        return static::$alwaysTrustHeaders ?? $this->headers;
    }

    /**
     * Get the trusted proxies.
     *
     * @return null|array<int, string>|string
     */
    protected function proxies(): array|string|null
    {
        return static::$alwaysTrustProxies ?? $this->proxies;
    }

    /**
     * Specify the IP addresses of proxies that should always be trusted.
     *
     * The list persists in a static property for the worker lifetime and
     * applies to every subsequent request.
     *
     * @param array<int, string>|string $proxies
     */
    #[BootOnly]
    public static function at(array|string $proxies): void
    {
        static::$alwaysTrustProxies = $proxies;
    }

    /**
     * Specify the proxy headers that should always be trusted.
     *
     * The header set persists in a static property for the worker lifetime
     * and applies to every subsequent request.
     *
     * @param int-mask-of<Request::HEADER_*> $headers
     */
    #[BootOnly]
    public static function withHeaders(int $headers): void
    {
        static::$alwaysTrustHeaders = $headers;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$alwaysTrustHeaders = null;
        static::$alwaysTrustProxies = null;
    }
}
