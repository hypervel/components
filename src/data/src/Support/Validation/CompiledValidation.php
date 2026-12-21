<?php

declare(strict_types=1);

namespace Hypervel\Data\Support\Validation;

use Hypervel\Validation\ValidationData;

use function array_key_exists;
use function count;
use function is_array;
use function is_int;

/**
 * Immutable output from one complete validation-rule compilation.
 */
final readonly class CompiledValidation
{
    /**
     * Create a compiled validation result.
     *
     * @param array<array-key, list<array<int, mixed>|object|string>> $rules
     * @param array<array-key, array<string, array<string, string>|string>|string> $messages
     * @param array<array-key, string> $attributes
     * @param list<ValidationPath> $preservedPaths
     * @param list<ValidationPath> $containerPaths
     * @param list<string> $additionalFields
     * @param list<string> $allowedSubtrees
     */
    public function __construct(
        public array $rules,
        public array $messages = [],
        public array $attributes = [],
        public array $preservedPaths = [],
        public array $containerPaths = [],
        public array $additionalFields = [],
        public array $allowedSubtrees = [],
    ) {
    }

    /**
     * Restore only values deliberately excluded from validation.
     *
     * Values come from the validator's own data, which has already dropped everything an exclusion
     * rule removed, so an excluded parent is never recreated.
     *
     * @param array<array-key, mixed> $payload
     * @param array<array-key, mixed> $validatorData the validator's data, with its encoded keys
     * @return array<array-key, mixed>
     */
    public function restorePreservedValues(array $payload, array $validatorData): array
    {
        foreach ($this->preservedPaths as $path) {
            $this->restoreValueAtPath(
                $payload,
                $validatorData,
                $path->rawSegments(),
            );
        }

        foreach ($this->containerPaths as $path) {
            $this->restoreValueAtPath(
                $payload,
                $validatorData,
                $path->rawSegments(),
                shellOnly: true,
            );
        }

        return $payload;
    }

    /**
     * Restore one exact or wildcard path from the validator's data.
     *
     * When restoring container shells only, missing branches are built locally and inserted only when
     * an array leaf survives exclusion.
     *
     * @param list<null|array-key> $segments
     */
    private function restoreValueAtPath(
        mixed &$target,
        mixed $source,
        array $segments,
        int $offset = 0,
        bool $shellOnly = false,
    ): bool {
        if ($offset === count($segments)) {
            if ($shellOnly) {
                if (! is_array($source)) {
                    return false;
                }

                if (! is_array($target)) {
                    $target = [];
                }

                return true;
            }

            $target = is_array($source) ? ValidationData::decodeKeys($source) : $source;

            return true;
        }

        if (! is_array($source)) {
            return false;
        }

        $segment = $segments[$offset];

        if ($segment === null) {
            $restored = false;

            foreach ($source as $encodedKey => $value) {
                $key = is_int($encodedKey) ? $encodedKey : ValidationData::replacePlaceholderInString($encodedKey);

                if ($this->descendAndRestore($target, $key, $value, $segments, $offset + 1, $shellOnly)) {
                    $restored = true;
                }
            }

            return $restored;
        }

        $encodedSegment = ValidationData::encodeKey($segment);

        if (! array_key_exists($encodedSegment, $source)) {
            return false;
        }

        $value = $source[$encodedSegment];
        $nextOffset = $offset + 1;

        // A failed descent must not materialize an empty container in the validated payload.
        if ($nextOffset !== count($segments) && ! is_array($value)) {
            return false;
        }

        return $this->descendAndRestore($target, $segment, $value, $segments, $nextOffset, $shellOnly);
    }

    /**
     * Descend into one target key and restore the remaining path segments.
     *
     * @param list<null|array-key> $segments
     */
    private function descendAndRestore(
        mixed &$target,
        int|string $key,
        mixed $value,
        array $segments,
        int $nextOffset,
        bool $shellOnly,
    ): bool {
        if ($shellOnly) {
            if (is_array($target) && array_key_exists($key, $target)) {
                return $this->restoreValueAtPath($target[$key], $value, $segments, $nextOffset, true);
            }

            $branch = null;

            if (! $this->restoreValueAtPath($branch, $value, $segments, $nextOffset, true)) {
                return false;
            }

            if (! is_array($target)) {
                $target = [];
            }

            $target[$key] = $branch;

            return true;
        }

        if (! is_array($target)) {
            $target = [];
        }

        if (! array_key_exists($key, $target)) {
            $target[$key] = [];
        }

        return $this->restoreValueAtPath($target[$key], $value, $segments, $nextOffset, false);
    }
}
