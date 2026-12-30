<?php

declare(strict_types=1);

namespace Hypervel\Testing;

use ArrayAccess;
use Closure;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Arr;
use Hypervel\Testing\Constraints\ArraySubset;
use PHPUnit\Framework\Assert as PHPUnit;
use stdClass;

use function is_array;
use function is_int;
use function is_object;
use function is_string;

/**
 * @internal this class is not meant to be used or overwritten outside the framework itself
 */
abstract class Assert extends PHPUnit
{
    /** @param list<string>|string $expected */
    public static function assertSubstrings(string $content, array|string $expected, bool $escape, bool $negate = false): void
    {
        if ($expected === []) {
            self::fail('Provide at least one substring.');
        }

        foreach ((array) $expected as $value) {
            $substring = $escape ? e($value) : $value;
            if ($substring === '') {
                self::fail('Provide a nonempty substring.');
            }

            if ($negate) {
                self::assertStringNotContainsString($substring, $content);
            } else {
                self::assertStringContainsString($substring, $content);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $data
     * @param array<array-key, mixed>|string $key
     */
    public static function assertViewBindings(array $data, array|string $key, mixed $value, bool $compare): void
    {
        if (is_array($key)) {
            if ($key === []) {
                self::fail('Provide at least one view key.');
            }
            if ($compare) {
                self::fail('Put expected view values in the array as key => value pairs.');
            }

            foreach ($key as $name => $expected) {
                if (is_int($name)) {
                    if (! is_string($expected)) {
                        self::fail('List view keys as strings or use key => value for comparisons.');
                    }

                    self::assertViewBindings($data, $expected, null, false);
                } else {
                    self::assertViewBindings($data, $name, $expected, true);
                }
            }

            return;
        }

        $actual = Arr::get($data, $key, $missing = new stdClass);
        self::assertNotSame($missing, $actual, "Failed asserting that the data contains the key [{$key}].");

        if (! $compare) {
            return;
        }

        if ($value instanceof Closure) {
            self::assertTrue($value($actual), "View data at [{$key}] failed the given predicate.");
        } elseif ($value instanceof Model) {
            self::assertTrue(
                $actual instanceof Model && ($value === $actual || $value->is($actual)),
                "Failed asserting that the model at [{$key}] matches the given model."
            );
        } elseif ($value instanceof EloquentCollection) {
            self::assertInstanceOf(EloquentCollection::class, $actual);
            self::assertSameSize($value, $actual);

            foreach ($value as $index => $item) {
                $actualItem = $actual->get($index);
                self::assertTrue(
                    $actualItem instanceof Model && ($item === $actualItem || $item->is($actualItem)),
                    "Failed asserting that the collection at [{$key}.{$index}] matches the given collection."
                );
            }
        } elseif (is_array($value) || is_object($value)) {
            self::assertEquals($value, $actual, "Unexpected view data at [{$key}].");
        } else {
            self::assertSame($value, $actual, "Unexpected view data at [{$key}].");
        }
    }

    /**
     * Assert that an array has a specified subset.
     *
     * @param array<array-key, mixed>|ArrayAccess<array-key, *> $subset
     * @param array<array-key, mixed>|ArrayAccess<array-key, *> $array
     */
    public static function assertArraySubset(
        ArrayAccess|array $subset,
        ArrayAccess|array $array,
        bool $checkForIdentity = false,
        string $msg = ''
    ): void {
        // @phpstan-ignore argument.type (a subset given as an object can be iterated)
        $constraint = new ArraySubset($subset, $checkForIdentity);

        PHPUnit::assertThat($array, $constraint, $msg);
    }
}
