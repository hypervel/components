<?php

declare(strict_types=1);

use Hypervel\Contracts\Support\ValidatedData;

use function PHPStan\Testing\assertType;

/**
 * Check ValidatedData contract generic types.
 */
function assertValidatedDataTypes(ValidatedData $data): void
{
    foreach ($data as $key => $value) {
        assertType('(int|string)', $key);
    }
}
