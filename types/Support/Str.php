<?php

declare(strict_types=1);

use Hypervel\Support\Str;

use function PHPStan\Testing\assertType;

Str::macro('greet', static fn (string $name): string => "Hello {$name}");

/**
 * @var mixed $json
 * @var mixed $ulid
 * @var mixed $url
 * @var mixed $uuid
 * @var string $strStartsWith
 */
if (Str::isJson($json)) {
    assertType('non-empty-string', $json);
} else {
    assertType('mixed', $json);
}

if (Str::isUlid($ulid)) {
    assertType('non-empty-string', $ulid);
} else {
    assertType('mixed', $ulid);
}

if (Str::isUrl($url)) {
    assertType('non-empty-string', $url);
} else {
    assertType('mixed', $url);
}

if (Str::isUuid($uuid)) {
    assertType('non-empty-string', $uuid);
} else {
    assertType('mixed', $uuid);
}

if (Str::startsWith($strStartsWith, '')) {
    assertType('non-empty-string', $strStartsWith);
} else {
    assertType('string', $strStartsWith);
}

if (Str::doesntStartWith($strStartsWith, '')) {
    assertType('string', $strStartsWith);
} else {
    assertType('non-empty-string', $strStartsWith);
}

/** @var int $number */
if (Str::startsWith($number, '1')) {
    assertType('int', $number);
}

if (! Str::doesntStartWith($number, '1')) {
    assertType('int', $number);
}

/**
 * @var string $search
 * @var string $replace
 * @var string $subject
 */
assertType('string', Str::replace($search, $replace, $subject));
assertType('array<0, string>', Str::replace($search, $replace, [$subject]));
assertType("array<'name', string>", Str::replace($search, $replace, ['name' => $subject]));
assertType('array<int, string>', Str::replace($search, $replace, collect([$subject])));

assertType('\'\'', Str::camel(''));
assertType('string', Str::camel('Taylor Otwell'));

assertType('false', Str::contains('Taylor Otwell', []));
assertType('false', Str::contains('', 'Taylor'));
assertType('bool', Str::contains('Taylor Otwell', 'Taylor'));

assertType('false', Str::containsAll('Taylor Otwell', []));
assertType('bool', Str::containsAll('Taylor Otwell', ['Taylor']));

assertType('true', Str::doesntContain('Taylor Otwell', []));
assertType('true', Str::doesntContain('', 'Taylor'));
assertType('bool', Str::doesntContain('Taylor Otwell', 'Taylor'));

assertType('\'\'', Str::convertCase(''));
assertType('string', Str::convertCase('Taylor Otwell'));

assertType('\'\'', Str::deduplicate(''));
assertType('string', Str::deduplicate('Taylor Otwell'));

assertType('false', Str::endsWith('Taylor Otwell', []));
assertType('false', Str::endsWith('', 'Taylor'));
assertType('bool', Str::endsWith('Taylor Otwell', 'Taylor'));
assertType('bool', Str::endsWith(123, '3'));
assertType('bool', Str::endsWith('123', 3));
assertType('bool', Str::of('123')->endsWith(3));

assertType('true', Str::doesntEndWith('Taylor Otwell', []));
assertType('true', Str::doesntEndWith('', 'Taylor'));
assertType('bool', Str::doesntEndWith('Taylor Otwell', 'Taylor'));
assertType('bool', Str::doesntEndWith(123, '3'));
assertType('bool', Str::of('123')->doesntEndWith(3));

assertType('\'\'', Str::kebab(''));
assertType('string', Str::kebab('Taylor Otwell'));

assertType('\'\'', Str::lower(''));
assertType('lowercase-string&non-empty-string', Str::lower('Taylor'));
assertType('\'\'', Str::upper(''));
assertType('non-empty-string&uppercase-string', Str::upper('Taylor'));

assertType('\'\'', Str::markdown(''));
assertType('string', Str::markdown('Taylor Otwell'));

assertType('\'\'', Str::inlineMarkdown(''));
assertType('string', Str::inlineMarkdown('Taylor Otwell'));

assertType('false', Str::isMatch([], 'Taylor Otwell'));
assertType('bool', Str::isMatch(['Taylor'], 'Taylor Otwell'));

assertType('string', Str::numbers('(555) 123-4567'));
assertType('array<string>', Str::numbers(['(555) 123-4567']));

assertType('numeric-string', Str::password(letters: false, symbols: false, spaces: false));
assertType('string', Str::password());
assertType("''", Str::password(0, letters: false, symbols: false, spaces: false));
assertType("''", Str::password(-2));

assertType('int', Str::position('Taylor Otwell', ''));
assertType('int', Str::position('', ''));
assertType('false', Str::position('', 'Taylor'));
assertType('int|false', Str::position('Taylor Otwell', 'Taylor'));

assertType('string|null', Str::replaceMatches('', '', 'Taylor Otwell'));
assertType('array<string>|null', Str::replaceMatches('', '', ['Taylor', 'Otwell']));

assertType('false', Str::startsWith('Taylor Otwell', []));
assertType('false', Str::startsWith('', 'Taylor'));
assertType('bool', Str::startsWith('Taylor Otwell', 'Taylor'));
assertType('bool', Str::startsWith(123, '1'));
assertType('bool', Str::startsWith('123', 1));
assertType('bool', Str::of('123')->startsWith(1));

/** @var Stringable $stringable */
assertType('bool', Str::startsWith($stringable, '1'));
assertType('bool', Str::endsWith('123', $stringable));

assertType('true', Str::doesntStartWith('Taylor Otwell', []));
assertType('true', Str::doesntStartWith('', 'Taylor'));
assertType('bool', Str::doesntStartWith('Taylor Otwell', 'Taylor'));
assertType('bool', Str::doesntStartWith(123, '1'));
assertType('bool', Str::of('123')->doesntStartWith(1));

Str::of('123')->whenStartsWith([1], static fn (): null => null);
Str::of('123')->whenDoesntStartWith([1], static fn (): null => null);
Str::of('123')->whenEndsWith($stringable, static fn (): null => null);
Str::of('123')->whenDoesntEndWith($stringable, static fn (): null => null);

assertType('bool', Str::is($stringable, '123'));
assertType('bool', Str::of('123')->is([123]));
Str::of('123')->whenIs([123], static fn (): null => null);

Str::createUuidsUsing(static fn (): string => '00000000-0000-0000-0000-000000000000');
Str::createUuidsUsingSequence(['00000000-0000-0000-0000-000000000000'], static fn (): string => '00000000-0000-0000-0000-000000000000');

assertType('\'\'', Str::studly(''));
assertType('string', Str::studly('Taylor Otwell'));

assertType('\'\'', Str::pascal(''));
assertType('string', Str::pascal('Taylor Otwell'));

assertType('\'\'', Str::toBase64(''));
assertType('string', Str::toBase64('Taylor Otwell'));

assertType('\'\'', Str::fromBase64(''));
assertType('string', Str::fromBase64('Taylor Otwell'));

assertType('\'\'', Str::lcfirst(''));
assertType('non-empty-string', Str::lcfirst('Taylor Otwell'));

assertType('\'\'', Str::ucfirst(''));
assertType('non-empty-string', Str::ucfirst('Taylor Otwell'));

assertType('\'\'', Str::ucwords(''));
assertType('non-empty-string', Str::ucwords('Taylor Otwell'));

assertType('array{}', Str::ucsplit(''));
assertType('array<string>', Str::ucsplit('Taylor Otwell'));
