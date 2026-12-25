<?php

declare(strict_types=1);

namespace Hypervel\Testing;

use ArrayAccess;
use Hypervel\Testing\Constraints\ArraySubset;
use PHPUnit\Framework\Assert as PHPUnit;

/**
 * @internal this class is not meant to be used or overwritten outside the framework itself
 */
abstract class Assert extends PHPUnit
{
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
