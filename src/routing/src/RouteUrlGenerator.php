<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use Hypervel\Contracts\Routing\UrlRoutable;
use Hypervel\Routing\Exceptions\UrlGenerationException;
use Hypervel\Support\Arr;
use RuntimeException;
use Stringable;
use UnitEnum;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_merge;
use function count;
use function Hypervel\Support\enum_value;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function ltrim;
use function preg_last_error_msg;
use function preg_match_all;
use function preg_quote;
use function preg_replace;
use function preg_replace_callback;
use function rawurlencode;
use function str_contains;
use function str_ends_with;
use function strpos;
use function strtr;
use function substr_replace;
use function trim;

class RouteUrlGenerator
{
    /**
     * Characters that must remain encoded within route parameter values.
     *
     * The final URI pass restores only the outer percent escape around these values;
     * the $dontEncode map still owns structural URL syntax outside parameters. Brace
     * escapes keep substituted data from being rescanned as route placeholders.
     */
    protected const array PARAMETER_ESCAPES = [
        '%' => '%25',
        '?' => '%3F',
        '#' => '%23',
        '{' => '%7B',
        '}' => '%7D',
    ];

    /**
     * The global named parameter defaults.
     *
     * Request-scoped defaults are stored on UrlGenerator; read effective
     * defaults through UrlGenerator::getDefaultParameters().
     *
     * @var array<string, mixed>
     */
    public array $defaultParameters = [];

    /**
     * Characters that should not be URL-encoded.
     *
     * @var array<string, string>
     */
    public array $dontEncode = [
        '%2F' => '/',
        '%40' => '@',
        '%3A' => ':',
        '%3B' => ';',
        '%2C' => ',',
        '%3D' => '=',
        '%2B' => '+',
        '%21' => '!',
        '%2A' => '*',
        '%7C' => '|',
        '%3F' => '?',
        '%26' => '&',
        '%23' => '#',
        '%25' => '%',
    ];

    /**
     * Create a new route URL generator.
     */
    public function __construct(
        protected UrlGenerator $url,
    ) {
    }

    /**
     * Generate a URL for the given route.
     *
     * @throws UrlGenerationException
     */
    public function to(Route $route, mixed $parameters = [], bool $absolute = false): string
    {
        $defaultParameters = $this->url->getDefaultParameters();
        $parameters = $this->formatParameters($route, $parameters, $defaultParameters);

        $domain = $this->getRouteDomain($route, $parameters);

        // First we will construct the entire URI including the root and query string. Once it
        // has been constructed, we'll make sure we don't have any missing parameters or we
        // will need to throw the exception to let the developers know one was not given.
        $root = $this->replaceRootParameters($route, $domain, $parameters, $defaultParameters);
        $uri = $this->replaceRouteParameters($route->uri(), $parameters, []);
        $uri = $this->addQueryString($this->url->format($root, $uri, $route), $parameters);

        if (str_contains($uri, '{') && preg_match_all('/{(.*?)}/', $uri, $matchedMissingParameters)) {
            throw UrlGenerationException::forMissingParameters($route, $matchedMissingParameters[1]);
        }

        // Once we have ensured that there are no missing parameters in the URI we will encode
        // the URI and prepare it for returning to the developer. If the URI is supposed to
        // be absolute, we will return it as-is. Otherwise we will remove the URL's root.
        $uri = strtr(rawurlencode($uri), $this->dontEncode);

        if (! $absolute) {
            $uri = preg_replace('#^(//|[^/?])+#', '', $uri) ?? throw new RuntimeException(preg_last_error_msg());

            if ($base = $this->url->getRequest()->getBaseUrl()) {
                $encodedBase = strtr(rawurlencode($base), $this->dontEncode);

                $uri = preg_replace('#^' . preg_quote($encodedBase, '#') . '#i', '', $uri) ?? throw new RuntimeException(preg_last_error_msg());
            }

            return '/' . ltrim($uri, '/');
        }

        return $uri;
    }

    /**
     * Get the formatted domain for a given route.
     *
     * @param array<array-key, mixed> $parameters
     */
    protected function getRouteDomain(Route $route, array &$parameters): ?string
    {
        return $route->getDomain() ? $this->formatDomain($route, $parameters) : null;
    }

    /**
     * Format the domain and port for the route and request.
     *
     * @param array<array-key, mixed> $parameters
     */
    protected function formatDomain(Route $route, array &$parameters): string
    {
        return $this->addPortToDomain(
            $this->getRouteScheme($route) . $route->getDomain()
        );
    }

    /**
     * Get the scheme for the given route.
     */
    protected function getRouteScheme(Route $route): string
    {
        if ($route->httpOnly()) {
            return 'http://';
        }
        if ($route->httpsOnly()) {
            return 'https://';
        }

        return $this->url->formatScheme();
    }

    /**
     * Add the port to the domain if necessary.
     */
    protected function addPortToDomain(string $domain): string
    {
        $request = $this->url->getRequest();
        $secure = $request->isSecure();
        $port = (int) $request->getPort();

        return ($secure && $port === 443) || (! $secure && $port === 80)
            ? $domain
            : $domain . ':' . $port;
    }

    /**
     * Format the array of route parameters.
     *
     * @param array<string, mixed> $defaultParameters
     * @return array<array-key, mixed>
     */
    protected function formatParameters(Route $route, mixed $parameters, array $defaultParameters): array
    {
        $parameters = Arr::wrap($parameters);
        $named = [];
        $missing = [];
        $withoutDefaults = 0;
        $required = 0;
        $optional = null;

        foreach ($route->parameterNames() as $name) {
            $value = $parameters[$name] ?? null;
            $named[$name] = $value ?? '';
            unset($parameters[$name]);

            if ($named[$name] !== '') {
                continue;
            }

            // An explicit empty string can take a default but doesn't claim a positional value like null.
            $field = $route->bindingFieldFor($name);
            $missing[$name] = $defaultParameters[$field ? "{$name}:{$field}" : $name] ?? $value;

            if ($missing[$name] === null) {
                $optional ??= $route->optionalParameterNames();
                ++$withoutDefaults;
                if (! array_key_exists($name, $optional)) {
                    ++$required;
                }
            }
        }

        $query = [];
        $positional = [];
        foreach ($parameters as $key => $value) {
            if (is_int($key)) {
                $positional[] = $value;
            } else {
                $query[$key] = $value;
            }
        }

        $count = count($positional);
        $offset = count($missing) - $count;
        $index = 0;

        // When every missing parameter has a default, count only empty slots
        // from the right. Otherwise the offset includes named parameters.
        foreach ($named as $name => $value) {
            if ($value !== '') {
                if ($withoutDefaults > 0) {
                    --$offset;
                }
                continue;
            }

            // Leave enough values for required parameters after this one.
            $default = $missing[$name];
            if ($default !== null && ($count === $withoutDefaults
                || ($index === 0 && $offset > 0)
                || $count - $index <= $required)) {
                $named[$name] = $default;
            } else {
                // @phpstan-ignore argument.type (a parameter without a default loaded the optional names above)
                if ($default === null && ! array_key_exists($name, $optional)) {
                    --$required;
                }

                if ($index < $count) {
                    $value = $positional[$index++];
                    $named[$name] = $value === '' ? ($default ?? '') : $value;
                }
            }

            --$offset;
        }

        foreach ($named as $name => $value) {
            if ($value instanceof UrlRoutable && ($field = $route->bindingFieldFor($name))) {
                $value = $value->{$field};
            }

            $named[$name] = $value instanceof UnitEnum || is_array($value) ? $this->formatEnumValue($value) : $value;
        }

        foreach ($query as $key => $value) {
            $named[$key] = $this->formatEnumValue($value);
        }

        for (; $index < $count; ++$index) {
            $named[] = $this->formatEnumValue($positional[$index]);
        }

        return $this->url->formatParameters($named);
    }

    /**
     * Convert enums without writing through references in nested query parameters.
     */
    private function formatEnumValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map($this->formatEnumValue(...), $value);
        }

        return enum_value($value);
    }

    /**
     * Replace the parameters on the root path.
     *
     * @param array<array-key, mixed> $parameters
     * @param array<string, mixed> $defaultParameters
     */
    protected function replaceRootParameters(
        Route $route,
        ?string $domain,
        array &$parameters,
        array $defaultParameters,
    ): string {
        $scheme = $this->getRouteScheme($route);

        $root = $this->url->formatRoot($scheme, $domain);

        // Raw defaults belong only to placeholders in a configured root, not route domains.
        return $this->replaceRouteParameters(
            $root,
            $parameters,
            $domain === null ? $defaultParameters : [],
        );
    }

    /**
     * Replace all of the wildcard parameters for a route path.
     *
     * @param array<array-key, mixed> $parameters
     * @param array<string, mixed> $rootDefaultParameters
     */
    protected function replaceRouteParameters(
        string $path,
        array &$parameters,
        array $rootDefaultParameters,
    ): string {
        $path = $this->replaceNamedParameters($path, $parameters, $rootDefaultParameters);

        if (! str_contains($path, '{')) {
            return trim($path, '/');
        }

        $path = preg_replace_callback('/\{.*?\}/', function ($match) use (&$parameters) {
            // Reset only the numeric keys...
            $parameters = array_merge($parameters);

            return (! isset($parameters[0]) && ! str_ends_with($match[0], '?}'))
                ? $match[0]
                : $this->encodeParameter(Arr::pull($parameters, 0));
        }, $path) ?? throw new RuntimeException(preg_last_error_msg());

        return trim(preg_replace('/\{.*?\?\}/', '', $path) ?? throw new RuntimeException(preg_last_error_msg()), '/');
    }

    /**
     * Replace all of the named parameters in the path.
     *
     * @param array<array-key, mixed> $parameters
     * @param array<string, mixed> $rootDefaultParameters
     */
    protected function replaceNamedParameters(
        string $path,
        array &$parameters,
        array $rootDefaultParameters,
    ): string {
        if (! str_contains($path, '{')) {
            return $path;
        }

        return preg_replace_callback('/\{(.*?)(\?)?\}/', function ($m) use (&$parameters, $rootDefaultParameters) {
            $name = $m[1];
            if (isset($parameters[$name]) && $parameters[$name] !== '') {
                $value = $parameters[$name];
                unset($parameters[$name]);

                return $this->encodeParameter($value);
            }
            if (isset($rootDefaultParameters[$name])) {
                Arr::pull($parameters, $name);

                return $this->encodeParameter($rootDefaultParameters[$name]);
            }
            if (isset($parameters[$name])) {
                unset($parameters[$name]);
            }

            return $m[0];
        }, $path) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Encode a parameter value that is being substituted into a route URI.
     *
     * Values wrapped in an EncodedParameter are already URL-encoded and are used as-is.
     */
    protected function encodeParameter(mixed $value): mixed
    {
        if ($value instanceof EncodedParameter) {
            return $value->value();
        }

        return is_string($value) || $value instanceof Stringable
            ? strtr((string) $value, self::PARAMETER_ESCAPES)
            : $value;
    }

    /**
     * Add a query string to the URI.
     *
     * @param array<array-key, mixed> $parameters
     */
    protected function addQueryString(string $uri, array $parameters): string
    {
        $query = $this->getRouteQueryString($parameters);

        if ($query === '' || ($fragment = strpos($uri, '#')) === false) {
            return $uri . $query;
        }

        return substr_replace($uri, $query, $fragment, 0);
    }

    /**
     * Get the query string for a given route.
     *
     * @param array<array-key, mixed> $parameters
     */
    protected function getRouteQueryString(array $parameters): string
    {
        // First we will get all of the string parameters that are remaining after we
        // have replaced the route wildcards. We'll then build a query string from
        // these string parameters then use it as a starting point for the rest.
        if ($parameters === []) {
            return '';
        }

        $query = Arr::query(
            $keyed = $this->getStringParameters($parameters)
        );

        // Lastly, if there are still parameters remaining, we will fetch the numeric
        // parameters that are in the array and add them to the query string or we
        // will make the initial query string if it wasn't started with strings.
        if (count($keyed) < count($parameters)) {
            $query .= '&' . implode(
                '&',
                array_map(
                    fn ($value): string => $value instanceof EncodedParameter
                        ? $value->value()
                        : rawurlencode((string) $value),
                    $this->getNumericParameters($parameters)
                )
            );
        }

        $query = trim($query, '&');

        return $query === '' ? '' : "?{$query}";
    }

    /**
     * Get the string parameters from a given list.
     *
     * @param array<array-key, mixed> $parameters
     * @return array<string, mixed>
     */
    protected function getStringParameters(array $parameters): array
    {
        return array_filter($parameters, 'is_string', ARRAY_FILTER_USE_KEY);
    }

    /**
     * Get the unkeyed query values from a given list.
     *
     * @param array<array-key, mixed> $parameters
     * @return array<int, mixed>
     */
    protected function getNumericParameters(array $parameters): array
    {
        return array_filter($parameters, 'is_int', ARRAY_FILTER_USE_KEY);
    }

    /**
     * Set the default named parameters used by the URL generator.
     *
     * @param array<string, mixed> $defaults
     */
    public function defaults(array $defaults): void
    {
        $this->defaultParameters = array_merge(
            $this->defaultParameters,
            $defaults
        );
    }
}
