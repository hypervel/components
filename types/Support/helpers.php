<?php

declare(strict_types=1);

use Hypervel\Support\Env;
use Throwable;

use function PHPStan\Testing\assertType;

/** @var null|bool|float|int|string $value */
if (filled($value)) {
    assertType('bool|float|int|non-empty-string', $value);
} else {
    assertType('string|null', $value);
}

if (blank($value)) {
    assertType('string|null', $value);
} else {
    assertType('bool|float|int|non-empty-string', $value);
}

// The default does not decide the type of a value that is set.
assertType('bool|string|null', env('FOO'));
assertType('1|bool|string|null', env('FOO', 1));
assertType('1|bool|string|null', env('FOO', fn () => 1));
assertType('1|bool|string|null', Env::get('FOO', fn () => 1));

assertType('1', once(fn () => 1));
assertType('null', once(function () { /* @phpstan-ignore function.void (testing void) */
}));

assertType('1', retry(5, fn () => 1));
assertType('1', retry(2, fn () => 1, fn (int $attempt, Throwable $exception): int => 1000));

// The analyzer does not model the anonymous class that passes calls to Str, so it types it as mixed.
assertType('mixed', str());
assertType('Hypervel\Support\Stringable', str('foo'));

assertType('User', tap(new User, function ($user) {
    assertType('User', $user);
}));
assertType('Hypervel\Support\HigherOrderTapProxy<User>', tap(new User));

assertType('1|true', transform('filled', fn () => 1, true));
assertType('1', transform(0, fn () => 1));
assertType('1', transform(['filled'], fn () => 1));
assertType('null', transform('', fn () => 1));
assertType('true', transform('', fn () => 1, true));
assertType('true', transform('', fn () => 1, fn () => true));

assertType('User', with(new User)); // @phpstan-ignore hypervel.uselessConstructs.with (asserts the helper's own type)
assertType('User|null', with(new User)->fresh()); // @phpstan-ignore hypervel.uselessConstructs.with (asserts the helper's own type)
assertType('10', with(new User, function ($user) {
    assertType('User', $user);

    return 10;
}));
