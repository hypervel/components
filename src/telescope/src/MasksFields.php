<?php

declare(strict_types=1);

namespace Hypervel\Telescope;

use Hypervel\Support\Json;
use Stringable;

use function array_key_exists;
use function array_replace;
use function array_shift;
use function explode;
use function implode;
use function is_array;
use function is_object;
use function is_string;
use function preg_replace;
use function str_contains;
use function strpos;
use function strstr;
use function substr;
use function urldecode;

trait MasksFields
{
    protected static function isHiddenField(string|int $key): bool
    {
        $hidden = Telescope::$hiddenFields;

        return isset($hidden['names'][$key]) || ($hidden['paths'][$key] ?? null) === true;
    }

    protected static function maskPayload(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = JsonNormalizer::normalize($value);
        }

        return is_array($value) ? self::hideParameters($value) : $value;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    protected static function hideParameters(array $data, bool $request = false): array
    {
        $hidden = Telescope::$hiddenFields;
        if ($request && array_key_exists('code', $data)) {
            $hidden['paths']['code'] = true;
        }

        return self::maskFields($data, $hidden['names'], $hidden['paths'], Json::MAXIMUM_NESTING_DEPTH - 1) ?? $data;
    }

    /**
     * Return null for unchanged branches. Storage purges fields beyond its depth limit.
     *
     * @param array<array-key, mixed> $data
     * @param array<array-key, true> $names
     * @param array<array-key, array<array-key, mixed>|true> $paths
     * @return null|array<array-key, mixed>
     */
    private static function maskFields(array $data, array $names, array $paths, int $depth): ?array
    {
        $changes = [];
        foreach ($data as $key => $value) {
            $path = $paths[$key] ?? null;
            if (isset($names[$key]) || $path === true) {
                $changes[$key] = Telescope::REDACTED_VALUE;
                continue;
            }

            if (is_object($value)) {
                $value = $key === 'url' && $value instanceof Stringable
                    ? (string) $value
                    : JsonNormalizer::normalize($value);
                $changes[$key] = $value;
            }

            if (is_array($value) && $depth > 1) {
                $masked = self::maskFields($value, $names, $path ?? [], $depth - 1);
                if ($masked !== null) {
                    $changes[$key] = $masked;
                }
            } elseif ($key === 'url' && is_string($value)) {
                $url = self::hideQueryParameters($value);
                if ($url !== $value) {
                    $changes[$key] = $url;
                }
            }
        }

        // Replace keys without writing through references in application data.
        return $changes === [] ? null : array_replace($data, $changes);
    }

    /**
     * Hide query credentials without changing unrelated URL bytes.
     */
    protected static function hideQueryParameters(string $uri): string
    {
        if (str_contains($uri, '@')) {
            $uri = preg_replace('~^((?:[a-z][a-z0-9+.-]*:)?//)[^/?#]*@~i', '$1' . Telescope::REDACTED_VALUE . '@', $uri) ?? Telescope::PURGED_VALUE;
        }

        $fragment = '';
        $fragmentStart = strpos($uri, '#');
        if ($fragmentStart !== false) {
            $fragment = substr($uri, $fragmentStart + 1);
            $fragment = '#' . (str_contains($fragment, '=') ? self::maskParameters($fragment) : $fragment);
            $uri = substr($uri, 0, $fragmentStart);
        }

        $queryStart = strpos($uri, '?');
        if ($queryStart === false) {
            return $uri . $fragment;
        }

        return substr($uri, 0, $queryStart + 1) . self::maskParameters(substr($uri, $queryStart + 1)) . $fragment;
    }

    private static function maskParameters(string $parameters): string
    {
        $parts = explode('&', $parameters);

        // Parsing into an array would collapse repeated keys and rewrite dotted names.
        foreach ($parts as $index => $part) {
            $name = explode('=', $part, 2)[0];
            if (self::isHiddenInput(urldecode($name))) {
                $parts[$index] = $name . '=' . Telescope::REDACTED_VALUE;
            }
        }

        return implode('&', $parts);
    }

    protected static function isHiddenInput(string $name): bool
    {
        if ($name === 'code' || self::isHiddenField($name)) {
            return true;
        }

        if (! str_contains($name, '[')) {
            return false;
        }

        $hidden = Telescope::$hiddenFields;
        $segments = explode('[', $name);
        $root = array_shift($segments);
        if ($root === 'code') {
            return true;
        }
        $path = $hidden['names'][$root] ?? $hidden['paths'][$root] ?? null;
        foreach ($segments as $segment) {
            if ($path === true) {
                return true;
            }

            $key = strstr($segment, ']', true);
            if ($key === false) {
                return false;
            }

            if (isset($hidden['names'][$key])) {
                return true;
            }

            $path = $key === '' ? null : ($path[$key] ?? null);
        }

        return $path === true;
    }
}
