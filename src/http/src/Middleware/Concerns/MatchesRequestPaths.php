<?php

declare(strict_types=1);

namespace Hypervel\Http\Middleware\Concerns;

use Hypervel\Http\Request;
use Hypervel\Support\Str;

use function str_starts_with;
use function strstr;
use function trim;

trait MatchesRequestPaths
{
    /**
     * Determine if the request's full URL or decoded path matches one of the given patterns.
     *
     * Laravel tries every pattern against the full URL before the path. The outcome is the same
     * here, but the URL is only assembled for a pattern that could match one.
     *
     * @param array<array-key, string> $paths
     */
    protected function requestMatchesPaths(Request $request, array $paths): bool
    {
        $fullUrl = null;
        $decodedPath = null;
        $validated = false;

        foreach ($paths as $path) {
            if ($path !== '/') {
                $path = trim($path, '/');
            }

            if ($this->mayMatchFullUrl($path)) {
                if (Str::is($path, $fullUrl ??= $request->fullUrl())) {
                    return true;
                }
            } elseif ($fullUrl === null && ! $validated) {
                // Building the full URL is what rejects an untrusted host or conflicting forwarded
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
    protected function mayMatchFullUrl(string $pattern): bool
    {
        $literal = strstr($pattern, '*', true);

        if ($literal === false) {
            return str_starts_with($pattern, 'http://') || str_starts_with($pattern, 'https://');
        }

        return $literal === ''
            || str_starts_with($literal, 'http://')
            || str_starts_with($literal, 'https://')
            || str_starts_with('http://', $literal)
            || str_starts_with('https://', $literal);
    }
}
