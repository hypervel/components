<?php

declare(strict_types=1);

namespace Hypervel\Http\Middleware\Concerns;

use Hypervel\Http\Request;
use Hypervel\Support\Str;

use function str_contains;
use function str_starts_with;
use function strpos;
use function strstr;
use function substr;
use function trim;

trait MatchesRequestPaths
{
    /**
     * Determine if the request's URL or decoded path matches one of the given patterns.
     *
     * Laravel tries every pattern against the URL before the path. The outcome is the same
     * here, but the URL is only assembled for a pattern that could match one.
     *
     * @param array<array-key, string> $paths
     */
    protected function requestMatchesPaths(Request $request, array $paths): bool
    {
        $url = null;
        $fullUrl = null;
        $decodedPath = null;
        $validated = false;

        foreach ($paths as $path) {
            if ($path !== '/') {
                $path = trim($path, '/');
            }

            if ($this->mayMatchUrl($path)) {
                // A request must not be able to match a pattern just by adding a query string, so
                // the query string is only considered for patterns that include one themselves.
                $matches = str_contains($path, '?')
                    ? $this->fullUrlMatchesPattern($fullUrl ??= $request->fullUrl(), $path)
                    : Str::is($path, $url ??= $request->url());

                if ($matches) {
                    return true;
                }
            } elseif ($url === null && $fullUrl === null && ! $validated) {
                // Building the URL is what rejects an untrusted host or conflicting forwarded
                // headers. A pattern that cannot match a URL still relies on that rejection, so
                // the scheme, host and port are resolved without assembling the rest of the URL.
                $request->getSchemeAndHttpHost();
                $validated = true;
            }

            if (Str::is($path, $decodedPath ??= $request->decodedPath())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the pattern could match a URL that starts with a scheme.
     */
    protected function mayMatchUrl(string $pattern): bool
    {
        if (! str_starts_with($pattern, 'h')) {
            return str_starts_with($pattern, '*');
        }

        if (str_starts_with($pattern, 'http://') || str_starts_with($pattern, 'https://')) {
            return true;
        }

        $literal = strstr($pattern, '*', true);

        return $literal !== false
            && (str_starts_with('http://', $literal) || str_starts_with('https://', $literal));
    }

    /**
     * Determine if the pattern matches the full URL with its query string starting at any parameter.
     */
    protected function fullUrlMatchesPattern(string $fullUrl, string $pattern): bool
    {
        if (Str::is($pattern, $fullUrl)) {
            return true;
        }

        $offset = strpos($fullUrl, '?');

        if ($offset === false) {
            return false;
        }

        $url = substr($fullUrl, 0, $offset + 1);

        while (($offset = strpos($fullUrl, '&', $offset + 1)) !== false) {
            if (Str::is($pattern, $url . substr($fullUrl, $offset + 1))) {
                return true;
            }
        }

        return false;
    }
}
