<?php

declare(strict_types=1);

use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Cache;

use function PHPStan\Testing\assertType;

assertType('mixed', Cache::get('key'));
assertType('mixed', Cache::get('cache', 27));
assertType('mixed', Cache::get('cache', function (): int {
    return 26;
}));

assertType('mixed', Cache::pull('key'));
assertType('mixed', Cache::pull('cache', 28));
assertType('mixed', Cache::pull('cache', function (): int {
    return 30;
}));
assertType('33', Cache::rememberNullable('cache', null, function (): int {
    return 33;
}));
assertType('36', Cache::remember('cache', CarbonImmutable::now(), function (): int {
    return 36;
}));
assertType('null', Cache::rememberNullable('cache', fn (null $value): int => 10, fn () => null));
assertType('array{36, bool}', Cache::rememberWithWarmth('cache', CarbonImmutable::now(), function (): int {
    return 36;
}));
assertType('36', Cache::remember('cache', null, function (): int {
    return 36;
}));
