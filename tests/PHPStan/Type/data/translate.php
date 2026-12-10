<?php

declare(strict_types=1);

namespace Translate;

use function PHPStan\Testing\assertType;

/**
 * @param list<string> $keys
 * @param non-empty-list<string> $someKeys
 * @param array<string, string> $named
 * @param array{key: string, locale?: string} $titled
 */
function test(?string $key, array $keys, array $someKeys, array $named, array $titled): void
{
    assertType('(array<mixed>|string)', trans('foo'));
    assertType('(array<mixed>|string)', trans(key: 'foo'));
    assertType('(array<mixed>|string)', trans(...['foo', [], 'en']));
    assertType('(array<mixed>|string)', trans('Hi :name', ['name' => 'Niek']));

    assertType('null', __());
    assertType('(array<mixed>|string)', __('foo'));
    assertType('(array<mixed>|string)', __('Hi :name', ['name' => 'Niek']));

    assertType('null', __(null));
    assertType('array<mixed>|string|null', __($key));

    // An empty unpacked list leaves the key null.
    assertType('array<mixed>|Hypervel\Translation\Translator|string', trans(...$keys));
    assertType('(array<mixed>|string)', trans(...$someKeys));
    assertType('array<mixed>|string|null', __(...$keys));
    assertType('(array<mixed>|string)', __(...$someKeys));
    // @TODO: Restore Translator in the expected type once the minimum PHPStan version includes the fix for https://github.com/phpstan/phpstan/issues/15962.
    assertType('array<mixed>|string', trans(...$keys, replace: []));

    // The key is omitted only when every leading unpacked list is empty.
    assertType('array<mixed>|Hypervel\Translation\Translator|string', trans(...$keys, ...$keys));
    assertType('(array<mixed>|string)', trans(...$keys, ...$someKeys));

    // A string-keyed unpack with the key passes it by name.
    assertType('(array<mixed>|string)', trans(...['key' => 'title']));
    assertType('(array<mixed>|string)', __(...['key' => 'title']));
    assertType('(array<mixed>|string)', trans(...$titled));
    assertType('(array<mixed>|string)', __(...$titled));

    // Hypervel: known PHPStan limitation. String keys name parameters, so this may omit the key too.
    assertType('array<mixed>|string', trans(...$named));

    // An empty leading unpack supplies nothing, so the next one supplies the key.
    assertType('null', __(...[]));
    assertType('(array<mixed>|string)', __(...[], ...['title']));

    if ($keys === []) {
        assertType('(array<mixed>|string)', trans(...$keys, ...['title']));
    }
}
