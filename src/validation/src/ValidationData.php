<?php

declare(strict_types=1);

namespace Hypervel\Validation;

use Hypervel\Support\Arr;
use Hypervel\Support\Str;
use Hypervel\Support\UndefinedValue;

use function array_key_exists;
use function array_replace;
use function count;
use function explode;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function preg_quote;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function strpos;
use function strrpos;
use function substr;

class ValidationData
{
    /**
     * The current placeholder hash.
     */
    protected static ?string $placeholderHash = null;

    /**
     * Encode escaped dots and asterisks in an attribute.
     */
    public static function encodeAttribute(string $attribute): string
    {
        if (! str_contains($attribute, '\\')) {
            return $attribute;
        }

        return str_replace(['\.', '\*'], self::placeholders(), $attribute);
    }

    /**
     * Decode escaped dots and asterisks in an attribute.
     */
    public static function decodeAttribute(string $attribute): string
    {
        if (! str_contains($attribute, '__')) {
            return $attribute;
        }

        return str_replace(self::placeholders(), ['\.', '\*'], $attribute);
    }

    /**
     * Encode literal dots and asterisks in a data key.
     */
    public static function encodeKey(int|string $key): string
    {
        if (is_int($key) || (! str_contains($key, '.') && ! str_contains($key, '*'))) {
            return (string) $key;
        }

        return str_replace(['.', '*'], self::placeholders(), $key);
    }

    /**
     * Encode literal dots and asterisks in data keys.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function encodeKeys(array $data): array
    {
        $encodedData = [];

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $value = static::encodeKeys($value);
            }

            // Keep this inline so ordinary form keys need neither a method call nor a placeholder lookup.
            if (is_string($key) && (str_contains($key, '.') || str_contains($key, '*'))) {
                $key = str_replace(['.', '*'], $placeholders ??= self::placeholders(), $key);
            }

            $encodedData[$key] = $value;
        }

        return $encodedData;
    }

    /**
     * Decode literal dots and asterisks in data keys.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function decodeKeys(array $data): array
    {
        $decodedData = [];

        foreach ($data as $key => $value) {
            if (static::class !== self::class || (is_string($key) && str_contains($key, '__'))) {
                $key = static::replacePlaceholderInString((string) $key);
            }

            $decodedData[$key] = is_array($value)
                ? static::decodeKeys($value)
                : $value;
        }

        return $decodedData;
    }

    /**
     * Replace placeholders in the given string.
     */
    public static function replacePlaceholderInString(string $value): string
    {
        if (! str_contains($value, '__')) {
            return $value;
        }

        return str_replace(self::placeholders(), ['.', '*'], $value);
    }

    /**
     * Expand a wildcard attribute into its matching concrete keys.
     *
     * @param array<array-key, mixed> $data
     * @return list<string>
     */
    public static function expandWildcardKeys(string $attribute, array $data): array
    {
        $segments = explode('.', $attribute);
        $results = [];

        self::traverseWildcardSegments($segments, 0, $data, '', $results);

        return $results;
    }

    /**
     * Initialize and gather data for the given attribute.
     *
     * @param array<array-key, mixed> $masterData
     * @return array<array-key, mixed>
     */
    public static function initializeAndGatherData(string $attribute, array $masterData): array
    {
        $data = Arr::dot(static::initializeAttributeOnData($attribute, $masterData));

        return array_replace($data, static::extractValuesForWildcards(
            $masterData,
            $data,
            $attribute
        ));
    }

    /**
     * Gather a copy of the attribute data filled with any missing attributes.
     *
     * @param array<array-key, mixed> $masterData
     * @return array<array-key, mixed>
     */
    protected static function initializeAttributeOnData(string $attribute, array $masterData): array
    {
        $explicitPath = static::getLeadingExplicitAttributePath($attribute);

        $data = static::extractDataFromPath($explicitPath, $masterData);

        if (! str_contains($attribute, '*') || str_ends_with($attribute, '*')) {
            return $data;
        }

        // Unlike upstream, fill only the copied arrays. data_set() would write through objects shared with the caller's input.
        foreach (static::expandWildcardKeys($attribute, $data) as $key) {
            Arr::set($data, $key, null);
        }

        return $data;
    }

    /**
     * Get all of the exact attribute values for a given wildcard attribute.
     *
     * @param array<array-key, mixed> $masterData
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    protected static function extractValuesForWildcards(array $masterData, array $data, string $attribute): array
    {
        if ($data === []) {
            return [];
        }

        $values = [];
        $pattern = '/^' . str_replace('\*', '[^\.]*', preg_quote($attribute, '/')) . '/';

        foreach ($data as $key => $value) {
            if (preg_match($pattern, (string) $key, $matches) === 1 && ! array_key_exists($matches[0], $values)) {
                $values[$matches[0]] = Arr::get($masterData, $matches[0]);
            }
        }

        return $values;
    }

    /**
     * Extract data based on the given dot-notated path.
     *
     * Used to extract a sub-section of the data for faster iteration.
     *
     * @param array<array-key, mixed> $masterData
     * @return array<array-key, mixed>
     */
    public static function extractDataFromPath(?string $attribute, array $masterData): array
    {
        $results = [];

        $value = Arr::get($masterData, $attribute, new UndefinedValue);

        if (! $value instanceof UndefinedValue) {
            Arr::set($results, $attribute, $value);
        }

        // @phpstan-ignore return.type (a null key copies the entire input array)
        return $results;
    }

    /**
     * Get the explicit part of the attribute name.
     *
     * E.g. 'foo.bar.*.baz' -> 'foo.bar'
     *
     * Allows us to not spin through all of the flattened data for some operations.
     */
    public static function getLeadingExplicitAttributePath(string $attribute): ?string
    {
        $wildcard = strpos($attribute, '*');
        if ($wildcard === false) {
            return $attribute;
        }

        $separator = strrpos(substr($attribute, 0, $wildcard), '.');

        return $separator === false ? null : substr($attribute, 0, $separator);
    }

    /**
     * Get the placeholders for literal dots and asterisks.
     *
     * @return array{string, string}
     */
    private static function placeholders(): array
    {
        $hash = static::placeholderHash();

        return ['__dot__' . $hash, '__asterisk__' . $hash];
    }

    /**
     * Get the placeholder hash.
     */
    protected static function placeholderHash(): string
    {
        return static::$placeholderHash ??= Str::random();
    }

    /**
     * Recursively traverse data segments to expand wildcard keys.
     *
     * @param list<string> $segments
     * @param list<string> $results
     */
    private static function traverseWildcardSegments(
        array $segments,
        int $index,
        mixed $data,
        string $prefix,
        array &$results,
    ): void {
        if ($index >= count($segments)) {
            // Remove only the appended separator so empty trailing keys survive.
            $results[] = substr($prefix, 0, -1);

            return;
        }

        $segment = $segments[$index];

        if ($segment === '*') {
            if (! is_array($data)) {
                return;
            }

            foreach ($data as $key => $value) {
                self::traverseWildcardSegments($segments, $index + 1, $value, $prefix . $key . '.', $results);
            }

            return;
        }

        if (str_contains($segment, '*')) {
            if (! is_array($data)) {
                return;
            }

            $pattern = '/^' . str_replace('\*', '[^\.]*', preg_quote($segment, '/')) . '\z/';

            foreach ($data as $key => $value) {
                if (preg_match($pattern, (string) $key) === 1) {
                    self::traverseWildcardSegments($segments, $index + 1, $value, $prefix . $key . '.', $results);
                }
            }

            return;
        }

        $nextData = is_array($data) && array_key_exists($segment, $data) ? $data[$segment] : null;

        self::traverseWildcardSegments($segments, $index + 1, $nextData, $prefix . $segment . '.', $results);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$placeholderHash = null;
    }
}
