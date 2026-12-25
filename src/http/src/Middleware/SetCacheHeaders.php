<?php

declare(strict_types=1);

namespace Hypervel\Http\Middleware;

use Closure;
use Hypervel\Http\Request;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

use function date_default_timezone_get;
use function explode;
use function hash;
use function is_bool;
use function is_int;
use function is_numeric;
use function is_string;
use function rtrim;

class SetCacheHeaders
{
    /**
     * Specify the options for the middleware.
     *
     * @param array<array-key, bool|int|string>|string $options
     */
    public static function using(array|string $options): string
    {
        if (is_string($options)) {
            return static::class . ':' . $options;
        }

        return (new Collection($options))
            ->map(function ($value, $key) {
                if (is_bool($value)) {
                    return $value ? $key : null;
                }

                return is_int($key) ? $value : "{$key}={$value}";
            })
            ->filter()
            // @phpstan-ignore argument.type (a directive listed without a name is a string)
            ->map(fn ($value) => Str::finish($value, ';'))
            ->pipe(fn ($options) => rtrim(static::class . ':' . $options->implode(''), ';'));
    }

    /**
     * Add cache related HTTP headers.
     *
     * @param array<string, mixed>|string $options
     * @throws InvalidArgumentException
     */
    public function handle(Request $request, Closure $next, array|string $options = []): Response
    {
        $response = $next($request);
        $content = $response->getContent();

        if (! $request->isMethodCacheable() || ($content === '' && ! $request->isMethod('HEAD') && ! $response instanceof BinaryFileResponse && ! $response instanceof StreamedResponse)) {
            return $response;
        }

        if (is_string($options)) {
            $options = $this->parseOptions($options);
        }

        if (! $response->isSuccessful()) {
            return $response;
        }

        if (isset($options['etag']) && $options['etag'] === true) {
            $options['etag'] = $response->getEtag() ?? ($content !== '' && $content !== false ? hash('xxh128', $content) : null);
        }

        if (isset($options['last_modified'])) {
            if (is_numeric($options['last_modified'])) {
                $options['last_modified'] = CarbonImmutable::createFromTimestamp($options['last_modified'], date_default_timezone_get());
            } else {
                $options['last_modified'] = CarbonImmutable::parse($options['last_modified']);
            }
        }

        $response->setCache($options);
        $response->isNotModified($request);

        return $response;
    }

    /**
     * Parse the given header options.
     *
     * @return array<string, bool|string>
     */
    protected function parseOptions(string $options): array
    {
        // Keep this explode() to avoid an extra Stringable allocation per call.
        return (new Collection(explode(';', rtrim($options, ';'))))->mapWithKeys(function ($option) {
            $data = explode('=', $option, 2);

            return [$data[0] => $data[1] ?? true];
        })->all();
    }
}
