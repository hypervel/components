<?php

declare(strict_types=1);

namespace RequestHeader;

use Hypervel\Http\Request;

use function PHPStan\Testing\assertType;

function test(Request $request): void
{
    assertType('array<list<string|null>>', $request->header());
    assertType('string|null', $request->header('key'));
    // A stored null takes precedence over the default.
    assertType('string|null', $request->header('key', 'default'));
}
