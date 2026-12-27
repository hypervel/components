<?php

declare(strict_types=1);

namespace FormRequest;

use Hypervel\Contracts\Validation\Validator;
use Hypervel\Foundation\Http\FormRequest;

use function PHPStan\Testing\assertType;

function test(FormRequest $request, bool $condition): void
{
    assertType('Hypervel\Support\ValidatedInput', $request->safe());
    // only() omits missing keys.
    assertType('array{key?: mixed}', $request->safe(['key']));
    assertType('array{key?: mixed}|array{other?: mixed, another?: mixed}', $request->safe($condition ? ['key'] : ['other', 'another']));
    // A top-level wildcard such as '*.name' yields integer keys.
    assertType('array<mixed>', $request->validated());
}

/**
 *
 * @param list<string> $keys
 */
function undescribedKeys(FormRequest $request, Validator $validator, array $keys, string $key): void
{
    assertType('array{key?: mixed}', $validator->safe(['key']));
    assertType('array<mixed>', $request->safe(['user.name']));
    assertType('array<mixed>', $request->safe(['items*']));
    assertType('array<mixed>', $request->safe([$key]));
    assertType('array<mixed>', $request->safe(...[$keys]));
}
