<?php

declare(strict_types=1);

namespace Hypervel\Data\Support\Validation;

use ArrayAccess;
use Hypervel\Support\Arr;
use Stringable;

use function array_key_exists;
use function array_keys;
use function array_map;
use function array_push;
use function array_shift;
use function filter_var;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function preg_split;
use function str_replace;

class ValidationPath implements Stringable
{
    /**
     * Create a validation path.
     *
     * @param list<null|array-key> $path
     */
    public function __construct(
        protected readonly array $path = [],
    ) {
    }

    /**
     * Create a validation path from dot notation.
     */
    public static function create(?string $path = null): self
    {
        if ($path === null) {
            return new self;
        }

        return new self(self::parseDotPath($path));
    }

    /**
     * Append a property or collection segment.
     */
    public function property(string|int $property): self
    {
        $newPath = $this->path;

        array_push(
            $newPath,
            ...(is_int($property) ? [$property] : self::parseDotPath($property)),
        );

        return new self($newPath);
    }

    /**
     * Append one raw collection key.
     */
    public function key(int|string $key): self
    {
        $newPath = $this->path;

        $newPath[] = $key;

        return new self($newPath);
    }

    /**
     * Append a collection wildcard.
     */
    public function wildcard(): self
    {
        $newPath = $this->path;

        $newPath[] = null;

        return new self($newPath);
    }

    /**
     * Determine if this is the root path.
     */
    public function isRoot(): bool
    {
        return $this->path === [];
    }

    /**
     * Determine if this path equals another path.
     */
    public function equals(string|ValidationPath $other): bool
    {
        $otherPath = $other instanceof ValidationPath
            ? $other->path
            : self::parseDotPath($other);

        return $this->path === $otherPath;
    }

    /**
     * Get the path segments.
     *
     * @return list<'*'|array-key>
     */
    public function segments(): array
    {
        return array_map(
            fn (string|int|null $segment): string|int => $segment ?? '*',
            $this->path,
        );
    }

    /**
     * Get structural segments with wildcards represented by null.
     *
     * @return list<null|array-key>
     */
    public function rawSegments(): array
    {
        return $this->path;
    }

    /**
     * Get the path in dot notation.
     */
    public function get(bool $escaped = true): string
    {
        if (! $escaped) {
            return implode('.', $this->segments());
        }

        return implode('.', array_map(
            fn (string|int|null $segment): string => match (true) {
                $segment === null => '*',
                is_int($segment) => (string) $segment,
                default => str_replace(['.', '*'], ['\.', '\*'], $segment),
            },
            $this->path,
        ));
    }

    /**
     * Determine if this path exists in the given payload.
     *
     * @param array<array-key, mixed> $payload
     */
    public function existsIn(array $payload): bool
    {
        $value = $payload;

        foreach ($this->path as $segment) {
            if ($segment === null || ! $this->hasKey($value, $segment)) {
                return false;
            }

            $value = $value[$segment];
        }

        return true;
    }

    /**
     * Get the value at this path from the given payload.
     *
     * @param array<array-key, mixed> $payload
     */
    public function valueIn(array $payload, mixed $default = null): mixed
    {
        $value = $payload;

        foreach ($this->path as $segment) {
            if ($segment === null || ! $this->hasKey($value, $segment)) {
                return $default;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * Determine if the given value has the specified key.
     *
     * @phpstan-assert-if-true array<array-key, mixed>|ArrayAccess<array-key, mixed> $value
     */
    protected function hasKey(mixed $value, int|string $key): bool
    {
        return match (true) {
            is_array($value) => array_key_exists($key, $value),
            $value instanceof ArrayAccess => Arr::exists($value, $key),
            default => false,
        };
    }

    /**
     * Get the string form of the path.
     */
    public function __toString(): string
    {
        return $this->get();
    }

    /**
     * Determine if this path contains a wildcard.
     */
    public function containsWildcards(): bool
    {
        return in_array(null, $this->path, true);
    }

    /**
     * Get the concrete paths matching this wildcard path.
     *
     * @param array<array-key, mixed> $fullPayload
     * @return array<array-key, self>
     */
    public function matchingWildcardPayloadValidationPaths(array $fullPayload): array
    {
        return $this->expandWildcardPath($this->path, $fullPayload);
    }

    /**
     * Recursively expand wildcard segments against a payload.
     *
     * @param list<null|array-key> $remainingSegments
     * @param list<array-key> $resolvedSegments
     * @return list<self>
     */
    protected function expandWildcardPath(
        array $remainingSegments,
        mixed $payload,
        array $resolvedSegments = [],
    ): array {
        if ($remainingSegments === []) {
            return [new self($resolvedSegments)];
        }

        $segment = array_shift($remainingSegments);

        if ($segment === null) {
            if (! is_array($payload)) {
                return [];
            }

            $results = [];

            foreach (array_keys($payload) as $key) {
                array_push($results, ...$this->expandWildcardPath(
                    $remainingSegments,
                    $payload[$key],
                    [...$resolvedSegments, $key],
                ));
            }

            return $results;
        }

        return $this->expandWildcardPath(
            $remainingSegments,
            is_array($payload) && array_key_exists($segment, $payload)
                ? $payload[$segment]
                : null,
            [...$resolvedSegments, $segment],
        );
    }

    /**
     * Parse Validator dot notation into structural segments.
     *
     * @return list<null|array-key>
     */
    protected static function parseDotPath(string $path): array
    {
        $segments = preg_split('/(?<!\\\)\./', $path);

        // @phpstan-ignore return.type (preg_split with this fixed pattern returns a list)
        return array_map(
            static function (string $segment): string|int|null {
                if ($segment === '*') {
                    return null;
                }

                $segment = str_replace(['\.', '\*'], ['.', '*'], $segment);
                $integer = filter_var($segment, FILTER_VALIDATE_INT);

                return $integer !== false && (string) $integer === $segment
                    ? $integer
                    : $segment;
            },
            // @phpstan-ignore argument.type (preg_split with this fixed pattern returns a list)
            $segments,
        );
    }
}
