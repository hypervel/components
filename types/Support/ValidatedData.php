<?php

declare(strict_types=1);

use Hypervel\Contracts\Support\ValidatedData;
use Hypervel\Support\ValidatedInput;

use function PHPStan\Testing\assertType;

/**
 * Check ValidatedData contract generic types.
 */
function assertValidatedDataTypes(ValidatedData $data): void
{
    assertType('array<mixed>', $data->toArray());
    assertType('mixed', $data['email']);

    foreach ($data as $key => $value) {
        assertType('(int|string)', $key);
        assertType('mixed', $value);
    }
}

$validatedInput = new ValidatedInput(['email' => 'taylor@example.com']);
assertValidatedDataTypes($validatedInput);
assertType('array<mixed>', $validatedInput->toArray());
