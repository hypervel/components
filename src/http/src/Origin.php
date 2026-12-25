<?php

declare(strict_types=1);

namespace Hypervel\Http;

use Hypervel\Support\Str;
use Hypervel\Support\Uri;
use InvalidArgumentException;

use function in_array;
use function strpbrk;
use function substr_count;

class Origin
{
    /**
     * Normalize an Origin header value, or return null when it is not an HTTP origin a browser would send.
     */
    public static function fromHeader(string $origin): ?string
    {
        // Browsers send only a scheme, host and port, so a header with a path, query or fragment is malformed.
        return static::isBare($origin) ? static::normalize($origin) : null;
    }

    /**
     * Determine whether a normalized origin matches an allowed origin or the "*" wildcard.
     */
    public static function matches(string $origin, string $allowed): bool
    {
        // An allowed entry with a path never matches, rather than trusting every app on its host.
        return $allowed === '*' || (
            static::isBare(Str::chopEnd($allowed, '/'))
            && static::normalize($allowed) === $origin
        );
    }

    /**
     * Determine whether the value has no path, query or fragment after its scheme and authority.
     */
    public static function isBare(string $value): bool
    {
        // URL parsing reads a backslash as a slash, so one after the authority starts a path.
        return substr_count($value, '/') === 2 && strpbrk($value, '?#\\') === false;
    }

    /**
     * Reduce an HTTP URL to its normalized origin without making a network request.
     */
    public static function normalize(string $origin): ?string
    {
        try {
            $uri = Uri::of($origin);
        } catch (InvalidArgumentException) {
            return null;
        }

        if (! in_array($uri->scheme(), ['http', 'https'], true)
            || $uri->host() === null || $uri->user() !== null) {
            return null;
        }

        return $uri->scheme() . '://' . $uri->authority();
    }
}
