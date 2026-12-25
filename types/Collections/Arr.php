<?php

declare(strict_types=1);

use ArrayIterator;
use ArrayObject;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use JsonSerializable;
use stdClass;
use Traversable;
use WeakMap;

use function PHPStan\Testing\assertType;

$array = [new User];
/** @var iterable<int, User> $iterable */
$iterable = [];
/** @var Traversable<int, User> $traversable */
$traversable = new ArrayIterator([new User]);

assertType('User|null', Arr::first($array));
assertType('User|null', Arr::first($array, function ($user): bool {
    assertType('User', $user);

    return true;
}));
assertType("'string'|User", Arr::first($array, function ($user): bool {
    assertType('User', $user);

    return false;
}, 'string'));
assertType("'string'|User", Arr::first($array, null, function (): string {
    return 'string';
}));

assertType('User', Arr::sole($array));
assertType('User', Arr::sole($array, function ($user, $key): bool {
    assertType('User', $user);
    assertType('0', $key);

    return true;
}));
assertType('User', Arr::sole($array, fn ($user) => $user->getKey() === 1));

assertType('User|null', Arr::first($iterable));
assertType('User|null', Arr::first($iterable, function ($user): bool {
    assertType('User', $user);

    return true;
}));
assertType("'string'|User", Arr::first($iterable, function ($user): bool {
    assertType('User', $user);

    return false;
}, 'string'));
assertType("'string'|User", Arr::first($iterable, null, function (): string {
    return 'string';
}));

assertType('User|null', Arr::first($traversable));
assertType('User|null', Arr::first($traversable, function ($user): bool {
    assertType('User', $user);

    return true;
}));
assertType("'string'|User", Arr::first($traversable, function ($user): bool {
    assertType('User', $user);

    return false;
}, 'string'));
assertType("'string'|User", Arr::first($traversable, null, function (): string {
    return 'string';
}));

assertType('User|null', Arr::last($array));
assertType('User|null', Arr::last($array, function ($user): bool {
    assertType('User', $user);

    return true;
}));
assertType("'string'|User", Arr::last($array, function ($user): bool {
    assertType('User', $user);

    return false;
}, 'string'));
assertType("'string'|User", Arr::last($array, null, function (): string {
    return 'string';
}));

assertType('User|null', Arr::last($iterable));
assertType('User|null', Arr::last($iterable, function ($user): bool {
    assertType('User', $user);

    return true;
}));
assertType("'string'|User", Arr::last($iterable, function ($user): bool {
    assertType('User', $user);

    return false;
}, 'string'));
assertType("'string'|User", Arr::last($iterable, null, function (): string {
    return 'string';
}));

assertType('User|null', Arr::last($traversable));
assertType('User|null', Arr::last($traversable, function ($user): bool {
    assertType('User', $user);

    return true;
}));
assertType("'string'|User", Arr::last($traversable, function ($user): bool {
    assertType('User', $user);

    return false;
}, 'string'));
assertType("'string'|User", Arr::last($traversable, null, function (): string {
    return 'string';
}));

assertType("array{array<'a'|'b'>, array<1|2>}", Arr::divide(['a' => 1, 'b' => 2]));
assertType('array{array<0>, array<1>}', Arr::divide([1]));

/**
 * Generate an iterable of integers.
 *
 * @return iterable<int>
 */
function generateArray(): iterable
{
    yield 1;
}

/* @phpstan-ignore staticMethod.alreadyNarrowedType (asserts the constant result) */
assertType('true', Arr::arrayable([]));
assertType('true', Arr::arrayable(new class implements Arrayable {
    /**
     * Get the instance as an array.
     */
    public function toArray(): array
    {
        return [];
    }
}));
assertType('true', Arr::arrayable(new class implements Jsonable {
    /**
     * Convert the object to its JSON representation.
     */
    public function toJson(int $options = 0): string
    {
        return '{"foo":"bar"}';
    }
}));
/* @phpstan-ignore staticMethod.alreadyNarrowedType (asserts the constant result) */
assertType('true', Arr::arrayable(generateArray()));
assertType('true', Arr::arrayable(new class implements JsonSerializable {
    /**
     * Return data for JSON serialization.
     */
    #[Override]
    public function jsonSerialize(): mixed
    {
        return '{"foo":"bar"}';
    }
}));
assertType('true', Arr::arrayable(new ArrayObject));
/* @phpstan-ignore staticMethod.impossibleType (asserts the constant result) */
assertType('false', Arr::arrayable(1));

assertType('array<int, array<1|2|3>>', Arr::crossJoin([1], [2], ['a' => 3]));

/* @phpstan-ignore staticMethod.impossibleType (asserts the constant result) */
assertType('false', Arr::isAssoc([1]));

/* @phpstan-ignore staticMethod.alreadyNarrowedType (asserts the constant result) */
assertType('true', Arr::isAssoc(['a' => 1]));

/* @phpstan-ignore staticMethod.alreadyNarrowedType (asserts the constant result) */
assertType('true', Arr::isList([1]));

/* @phpstan-ignore staticMethod.impossibleType (asserts the constant result) */
assertType('false', Arr::isList(['a' => 1]));

assertType('array<0|1|2, 1|2|3>', Arr::sort([1, 3, 2]));
assertType("array<'a'|'b'|'c', 1|2|3>", Arr::sort(['a' => 1, 'c' => 3, 'b' => 2]));
assertType('array<0|1|2, 1|2|3>', Arr::sortDesc([1, 3, 2]));
assertType("array<'a'|'b'|'c', 1|2|3>", Arr::sortDesc(['a' => 1, 'c' => 3, 'b' => 2]));
assertType('array<0|1|2, 1|2|3>', Arr::sortRecursive([1, 3, 2]));
assertType("array<'a'|'b'|'c', 1|2|3>", Arr::sortRecursive(['a' => 1, 'c' => 3, 'b' => 2]));
assertType('array<0|1, 3|array<mixed>>', Arr::sortRecursive([[2, 1], 3]));
assertType('array<0|1|2, 1|2|3>', Arr::sortRecursiveDesc([1, 3, 2]));
assertType("array<'a'|'b'|'c', 1|2|3>", Arr::sortRecursiveDesc(['a' => 1, 'c' => 3, 'b' => 2]));

// CSS entries do not guarantee a non-empty result, and empty styles gain a semicolon.
assertType('string', Arr::toCssClasses(['hidden' => false]));
assertType('string', Arr::toCssClasses([]));
assertType('string', Arr::toCssClasses(''));
assertType('string', Arr::toCssClasses(['hidden' => true]));
assertType('string', Arr::toCssClasses(['hidden']));
assertType('string', Arr::toCssClasses('hidden'));

assertType('string', Arr::toCssStyles(['background: red' => false]));
assertType('string', Arr::toCssStyles([]));
assertType('string', Arr::toCssStyles(''));
assertType('string', Arr::toCssStyles(['background: red' => true]));
assertType('string', Arr::toCssStyles(['background: red']));
assertType('string', Arr::toCssStyles('background: red'));

assertType('array{}', Arr::wrap(null));
assertType('array{}', Arr::wrap([]));
assertType('array{1}', Arr::wrap(1));
assertType("array{'hello'}", Arr::wrap('hello'));
assertType('array{stdClass}', Arr::wrap(new stdClass));
assertType('array{1}', Arr::wrap([1]));
assertType('array{a: 1, b: 2}', Arr::wrap(['a' => 1, 'b' => 2]));
/** @var list<object>|object $value */
assertType('list<object>', Arr::wrap($value));
/** @var null|float|float[] $value */
assertType('array<float>', Arr::wrap($value));
/** @var null|float|float[]|string|string[] $value */
assertType('array<float|string>', Arr::wrap($value));
/** @var null|array<string, float>|float $value */
assertType('array<0|string, float>', Arr::wrap($value));
/** @var array<float[]> $value */
assertType('array<array<float>>', Arr::wrap($value));
/** @var null|stdClass|stdClass[] $value */
assertType('array<stdClass>', Arr::wrap($value));

/** @var array<string, null|int> $arr */
assertType('array<string, int>', Arr::whereNotNull($arr));

/** @var list<null|int> $arr */
assertType('array<int<0, max>, int>', Arr::whereNotNull($arr));

assertType('User', Arr::random($array));
assertType('array<int, User>', Arr::random($array, 2));
assertType('array<0, User>', Arr::random($array, 2, true));
assertType("array<'id', User>", Arr::keyBy($array, fn (User $user): string => 'id'));
assertType('array<User>', Arr::keyBy($array, 'id'));
assertType('array<User>', Arr::keyBy($array, 0));

assertType('array<0|1, mixed>', Arr::mapSpread([[0, 1], [2, 3]], fn (int $even, int $odd): int => $even + $odd));
assertType("array<'first'|'last', 6>", Arr::map(['first' => 'taylor', 'last' => 'otwell'], fn (string $value, string $key): int => strlen($value)));
assertType("array<'name', 0>", Arr::mapWithKeys([new User], fn (User $user, int $key): array => ['name' => $key]));
assertType('array{array<int, User>, array<int, User>}', Arr::partition($iterable, fn (User $user, int $key): bool => $key > 0));

// Numeric prefixes can produce integer array keys.
assertType('array<User>', Arr::prependKeysWith($array, 'user_'));

$numbers = ['first' => 1, 'second' => 2, 'third' => 3];

assertType("array<'first'|'second'|'third', 1|2|3>", Arr::where($numbers, static fn (int $value): bool => $value > 1));
assertType("array<'first'|'second'|'third', 1|2|3>", Arr::reject($numbers, static fn (int $value): bool => $value > 1));

/** @var iterable<string, int> $iterable */
$iterable = new ArrayObject($numbers);
assertType('bool', Arr::every($iterable, static fn (int $value, string $key): bool => $value > 0 && $key !== ''));
assertType('bool', Arr::some($iterable, static fn (int $value, string $key): bool => $value > 0 && $key !== ''));

$users = [['name' => 'b'], ['name' => 'a']];
Arr::sort($users, ['name']);
Arr::sort($users, [['name', false]]);
Arr::sort([5, 1], [fn (int $a, int $b): int => $a - $b]);
Arr::sortDesc($users, [['name', true]]);

// A comparison list receives two values, while a top-level callback receives a value and key.
Arr::sort($users, fn (array $user, int $key): string => $user['name']);
Arr::sort($users, [fn (array $user, int $key): int => $key]); // @phpstan-ignore argument.type (asserts a comparison list rejects a value-and-key callback)

$pushArray = ['tags' => ['php']];
assertType('array<mixed>|ArrayAccess<(int|string), *>', Arr::push($pushArray, 'tags', 'hypervel'));

$pushObject = new ArrayObject(['tags' => ['php']]);
assertType('array<mixed>|ArrayAccess<(int|string), *>', Arr::push($pushObject, 'tags', 'hypervel'));

$pushNumericObject = new ArrayObject([0 => ['php']]);
assertType('array<mixed>|ArrayAccess<(int|string), *>', Arr::push($pushNumericObject, 0, 'hypervel'));

assertType('array<mixed>|ArrayAccess<(int|string), *>', Arr::set($pushArray, 'tags', []));
assertType('array<mixed>|ArrayAccess<(int|string), *>', Arr::set($pushObject, 'tags', []));

$replacement = new ArrayObject;
assertType('ArrayAccess<(int|string), *>', Arr::set($pushArray, null, $replacement));
assertType('ArrayAccess<(int|string), *>', $pushArray);

/** @var WeakMap<stdClass, int> $weakMap */
$weakMap = new WeakMap;
assertType('list<mixed>', Arr::from($weakMap));

/** @var Collection<string, int> $typedCollection */
$typedCollection = new Collection(['count' => 1]);
assertType('int', Arr::integer($typedCollection, 'count'));
