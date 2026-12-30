<?php

declare(strict_types=1);

namespace Hypervel\Inertia\DevTools;

use function array_intersect;
use function array_map;
use function array_unique;
use function array_values;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function preg_replace;
use function preg_split;
use function rawurlencode;
use function str_contains;
use function strtolower;
use function urldecode;

trait RedactsSensitiveData
{
    protected const string REDACTED = '[REDACTED]';

    /**
     * The headers whose value is a URL, so their sensitive query parameters are redacted.
     */
    protected const array URL_HEADERS = ['location', 'referer', 'x-inertia-location', 'x-inertia-redirect', 'url'];

    /**
     * Redact the values of the given lowercase keys at every depth.
     *
     * @param array<array-key, mixed> $data
     * @param array<int, string> $loweredKeys
     * @return array<array-key, mixed>
     */
    protected function redact(array $data, array $loweredKeys): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $name = is_string($key) ? strtolower($key) : null;
            $result[$key] = match (true) {
                $name !== null && in_array($name, $loweredKeys, true) => self::REDACTED,
                is_array($value) => $this->redact($value, $loweredKeys),
                is_string($value) && ($name === 'url' || $name === 'redirectlocation') => $this->redactUrl($value, $loweredKeys),
                default => $value,
            };
        }

        return $result;
    }

    /**
     * Flatten the given headers, redacting the sensitive ones and the sensitive query
     * parameters of URL headers.
     *
     * @param array<array-key, mixed> $headers
     * @param list<string> $keys
     * @param list<string> $sensitive
     * @return array<array-key, string>
     */
    protected function redactHeaders(array $headers, array $keys, array $sensitive): array
    {
        $result = [];
        foreach ($headers as $name => $values) {
            $header = strtolower((string) $name);
            if (in_array($header, $sensitive, true) || in_array($header, $keys, true)) {
                $result[$name] = self::REDACTED;
                continue;
            }

            $value = is_array($values) ? implode(', ', $values) : (string) $values;
            $result[$name] = in_array($header, self::URL_HEADERS, true) ? $this->redactUrl($value, $keys) : $value;
        }

        return $result;
    }

    /**
     * Normalize the configured sensitive keys to unique lowercase strings.
     *
     * @param array<array-key, mixed> $keys
     * @return list<string>
     */
    protected function normalizeSensitiveKeys(array $keys): array
    {
        $normalized = [];

        foreach ($keys as $key) {
            if (! is_string($key) || $key === '') {
                continue;
            }

            $normalized[] = strtolower($key);
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Redact the values of sensitive query parameters. A parameter matches when its decoded
     * name or any of its bracketed segments (e.g. `filter[secret]`) is a sensitive key. The
     * query is not parsed and rebuilt, so every other byte of the URL is kept as recorded,
     * and relative or malformed URLs are redacted the same way.
     *
     * @param array<int, string> $keys
     */
    protected function redactUrl(string $url, array $keys): string
    {
        if (str_contains($url, '@')) {
            $url = preg_replace('~^((?:[a-z][a-z0-9+.-]*:)?//)[^/?#]*@~i', '$1' . self::REDACTED . '@', $url) ?? self::REDACTED;
        }

        $parts = explode('#', $url, 2);
        if (isset($parts[1]) && str_contains($parts[1], '=')) {
            $parts[1] = $this->redactParameters($parts[1], $keys);
        }
        if (str_contains($parts[0], '?')) {
            [$location, $query] = explode('?', $parts[0], 2);
            $parts[0] = $location . '?' . $this->redactParameters($query, $keys);
        }

        return implode('#', $parts);
    }

    /** @param array<int, string> $lowered */
    private function redactParameters(string $query, array $lowered): string
    {
        $parameters = array_map(function (string $parameter) use ($lowered): string {
            $parameterParts = explode('=', $parameter, 2);
            $segments = preg_split('/[\[\]]+/', strtolower(urldecode($parameterParts[0])), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            return isset($parameterParts[1]) && (($segments[0] ?? null) === 'code' || array_intersect($segments, $lowered) !== [])
                ? $parameterParts[0] . '=' . rawurlencode(self::REDACTED)
                : $parameter;
        }, explode('&', $query));

        return implode('&', $parameters);
    }
}
