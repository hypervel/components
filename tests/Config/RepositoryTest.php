<?php

declare(strict_types=1);

namespace Hypervel\Tests\Config;

use Hypervel\Config\Repository;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Config;
use Hypervel\Tests\Support\Fixtures\TestEnum;
use Hypervel\Tests\Support\Fixtures\TestIntegerBackedEnum;
use Hypervel\Tests\Support\Fixtures\TestStringBackedEnum;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function sprintf;

class RepositoryTest extends TestCase
{
    protected Repository $repository;

    protected array $config;

    protected function setUp(): void
    {
        $this->repository = new Repository($this->config = [
            'foo' => 'bar',
            'bar' => 'baz',
            'baz' => 'bat',
            'null' => null,
            'boolean' => true,
            'integer' => 1,
            'float' => 1.1,
            'associate' => [
                'x' => 'xxx',
                'y' => 'yyy',
            ],
            'array' => [
                'aaa',
                'zzz',
            ],
            'x' => [
                'z' => 'zoo',
            ],
            'a.b' => 'c',
            'a' => [
                'b.c' => 'd',
            ],
        ]);

        parent::setUp();
    }

    public function testGetValueWhenKeyContainDot(): void
    {
        $this->assertSame(
            'c',
            $this->repository->get('a.b')
        );
        $this->assertNull(
            $this->repository->get('a.b.c')
        );

        $this->assertNull($this->repository->get('x.y.z'));
        $this->assertNull($this->repository->get('.'));
    }

    public function testGetBooleanValue(): void
    {
        $this->assertTrue(
            $this->repository->get('boolean')
        );
    }

    public function testGetNullValue(): void
    {
        $this->assertNull(
            $this->repository->get('null')
        );
    }

    public function testConstruct(): void
    {
        $this->assertInstanceOf(Repository::class, $this->repository);
    }

    public function testHasIsTrue(): void
    {
        $this->assertTrue($this->repository->has('foo'));
    }

    public function testHasIsFalse(): void
    {
        $this->assertFalse($this->repository->has('not-exist'));
    }

    public function testGet(): void
    {
        $this->assertSame('bar', $this->repository->get('foo'));
    }

    public function testGetWithArrayOfKeys(): void
    {
        $this->assertSame([
            'foo' => 'bar',
            'bar' => 'baz',
            'none' => null,
        ], $this->repository->get([
            'foo',
            'bar',
            'none',
        ]));

        $this->assertSame([
            'x.y' => 'default',
            'x.z' => 'zoo',
            'bar' => 'baz',
            'baz' => 'bat',
        ], $this->repository->get([
            'x.y' => 'default',
            'x.z' => 'default',
            'bar' => 'default',
            'baz',
        ]));
    }

    public function testGetMany(): void
    {
        $this->assertSame([
            'foo' => 'bar',
            'bar' => 'baz',
            'none' => null,
        ], $this->repository->getMany([
            'foo',
            'bar',
            'none',
        ]));

        $this->assertSame([
            'x.y' => 'default',
            'x.z' => 'zoo',
            'bar' => 'baz',
            'baz' => 'bat',
        ], $this->repository->getMany([
            'x.y' => 'default',
            'x.z' => 'default',
            'bar' => 'default',
            'baz',
        ]));
    }

    public function testGetWithDefault(): void
    {
        $this->assertSame('default', $this->repository->get('not-exist', 'default'));
    }

    public function testSet(): void
    {
        $this->repository->set('key', 'value');
        $this->assertSame('value', $this->repository->get('key'));
    }

    public function testSetArray(): void
    {
        $this->repository->set([
            'key1' => 'value1',
            'key2' => 'value2',
            'key3',
            'key4' => [
                'foo' => 'bar',
                'bar' => [
                    'foo' => 'bar',
                ],
            ],
        ]);
        $this->assertSame('value1', $this->repository->get('key1'));
        $this->assertSame('value2', $this->repository->get('key2'));
        $this->assertNull($this->repository->get('key3'));
        $this->assertSame('bar', $this->repository->get('key4.foo'));
        $this->assertSame('bar', $this->repository->get('key4.bar.foo'));
        $this->assertNull($this->repository->get('key5'));
    }

    public function testMutationObserver(): void
    {
        $result = null;
        $this->repository->setMutationObserver(function (array $values) use (&$result) {
            $result = $values;
        });

        $this->repository->set($expected = [
            'key1' => 'value1',
            'key2' => 'value2',
        ]);

        $this->assertSame($expected, $result);

        $this->repository->replaceItems(['replacement' => true]);

        $this->assertSame($expected, $result);
        $this->assertSame(['replacement' => true], $this->repository->all());
    }

    public function testPrepend(): void
    {
        $this->assertSame('aaa', $this->repository->get('array.0'));
        $this->assertSame('zzz', $this->repository->get('array.1'));

        $this->repository->prepend('array', 'xxx');
        $this->assertSame('xxx', $this->repository->get('array.0'));
        $this->assertSame('aaa', $this->repository->get('array.1'));
        $this->assertSame('zzz', $this->repository->get('array.2'));
        $this->assertNull($this->repository->get('array.3'));
        $this->assertCount(3, $this->repository->get('array'));
    }

    public function testPush(): void
    {
        $this->assertSame('aaa', $this->repository->get('array.0'));
        $this->assertSame('zzz', $this->repository->get('array.1'));
        $this->repository->push('array', 'xxx');
        $this->assertSame('aaa', $this->repository->get('array.0'));
        $this->assertSame('zzz', $this->repository->get('array.1'));
        $this->assertSame('xxx', $this->repository->get('array.2'));

        $this->assertCount(3, $this->repository->get('array'));
    }

    public function testPrependWithNewKey(): void
    {
        $this->repository->prepend('new_key', 'xxx');
        $this->assertSame(['xxx'], $this->repository->get('new_key'));
    }

    public function testPushWithNewKey(): void
    {
        $this->repository->push('new_key', 'xxx');
        $this->assertSame(['xxx'], $this->repository->get('new_key'));
    }

    public function testAll(): void
    {
        $this->assertSame($this->config, $this->repository->all());
    }

    public function testOffsetExists(): void
    {
        $data = [
            'foo' => 'bar',
            'null_value' => null,
            'empty_string' => '',
            'numeric_value' => 123,
        ];
        $this->repository->set($data);

        $this->assertTrue(isset($this->repository['foo']));
        $this->assertFalse(isset($this->repository['not-exist']));
        $this->assertTrue(isset($this->repository['null_value']));
        $this->assertTrue(isset($this->repository['empty_string']));
        $this->assertTrue(isset($this->repository['numeric_value']));
        $this->assertFalse(isset($this->repository['non_numeric']));
        $this->assertFalse(isset($this->repository[-1]));
    }

    public function testOffsetGet(): void
    {
        $this->assertNull($this->repository['not-exist']);
        $this->assertSame('bar', $this->repository['foo']);
        $this->assertSame([
            'x' => 'xxx',
            'y' => 'yyy',
        ], $this->repository['associate']);

        $this->repository[-1] = 'negative';

        $this->assertSame('negative', $this->repository[-1]);
    }

    public function testOffsetSet(): void
    {
        $this->assertNull($this->repository['key']);

        $this->repository['key'] = 'value';

        $this->assertSame('value', $this->repository['key']);

        $this->repository['key'] = 'new_value';
        $this->assertSame('new_value', $this->repository['key']);

        $this->repository['new_key'] = null;
        $this->assertNull($this->repository['new_key']);

        $this->repository[''] = 'value';
        $this->assertSame('value', $this->repository['']);

        $this->repository[123] = '123';
        $this->assertSame('123', $this->repository[123]);
    }

    public function testOffsetUnset(): void
    {
        $this->assertArrayHasKey('associate', $this->repository->all());
        $this->assertSame($this->config['associate'], $this->repository->get('associate'));

        unset($this->repository['associate']);

        $this->assertArrayHasKey('associate', $this->repository->all());
        $this->assertNull($this->repository->get('associate'));

        $this->repository[-1] = 'negative';
        unset($this->repository[-1]);

        $this->assertTrue(isset($this->repository[-1]));
        $this->assertNull($this->repository[-1]);
    }

    public function testsItIsMacroable(): void
    {
        $this->repository->macro('foo', function () {
            return 'macroable';
        });

        $this->assertSame('macroable', $this->repository->foo());
    }

    public function testItGetsAsString(): void
    {
        $this->assertSame(
            'c',
            $this->repository->string('a.b')
        );
    }

    public function testEnumGettersReadCasesAndUseDefaultsOnlyForMissingKeys(): void
    {
        $repository = new Repository(['unit' => TestEnum::A, 'backed' => TestStringBackedEnum::B, 'disabled' => null]);
        Config::swap($repository);

        $this->assertSame(TestEnum::A, $repository->enum('unit', TestEnum::class));
        $this->assertSame(TestStringBackedEnum::B, Config::nullableEnum('backed', TestStringBackedEnum::class));
        $this->assertSame(TestEnum::A, $repository->enum('missing', TestEnum::class, static fn () => TestEnum::A));
        $this->assertNull(Config::nullableEnum('disabled', TestEnum::class, TestEnum::A));
        $this->assertNull(Config::nullableEnum('missing', TestEnum::class, null));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Configuration value for key [missing] is not defined.');
        Config::nullableEnum('missing', TestEnum::class);
    }

    public function testEnumGettersResolveExactBackingValues(): void
    {
        $repository = new Repository(['text' => 'B', 'number' => 0]);

        $this->assertSame(TestStringBackedEnum::B, $repository->enum('text', TestStringBackedEnum::class));
        $this->assertSame(TestIntegerBackedEnum::Zero, $repository->nullableEnum('number', TestIntegerBackedEnum::class));
    }

    #[TestWith(['0', TestIntegerBackedEnum::class, "'0'"])]
    #[TestWith(['typo', TestStringBackedEnum::class, "'typo'"])]
    #[TestWith(['A', TestEnum::class, "'A'"])]
    #[TestWith([TestStringBackedEnum::A, TestEnum::class, TestStringBackedEnum::class])]
    public function testEnumGetterRejectsInvalidValues(mixed $value, string $enumClass, string $description): void
    {
        $repository = new Repository(['mode' => $value]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(sprintf('Configuration value for key [mode] must be a case or backing value of [%s], %s given.', $enumClass, $description));
        $repository->enum('mode', $enumClass);
    }

    #[DataProvider('nullableGetters')]
    public function testNullableGetterPreservesValuesAndOnlyEvaluatesDefaultsForMissingKeys(string $getter, mixed $value): void
    {
        $repository = new Repository(['settings' => ['present' => $value, 'disabled' => null]]);
        $calls = 0;
        $default = static function () use (&$calls, $value): mixed {
            ++$calls;

            return $value;
        };

        $this->assertSame($value, $repository->{$getter}('settings.present', $default));
        $this->assertNull($repository->{$getter}('settings.disabled', $default));
        $this->assertSame(0, $calls);
        $this->assertSame($value, $repository->{$getter}('missing', $default));
        $this->assertSame(1, $calls);
        $this->assertSame($value, $repository->{$getter}('missing', $value));
        $this->assertNull($repository->{$getter}('missing', null));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Configuration value for key [settings.missing] is not defined.');
        $repository->{$getter}('settings.missing');
    }

    #[DataProvider('nullableGetters')]
    public function testNullableGetterRejectsWrongType(string $getter, mixed $value): void
    {
        $repository = new Repository(['invalid' => $getter === 'nullableString' ? false : '0']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Configuration value for key [invalid] must be');
        $repository->{$getter}('invalid', $value);
    }

    /**
     * Supply a falsy value of each supported type.
     */
    public static function nullableGetters(): array
    {
        return [
            ['nullableString', ''],
            ['nullableInteger', 0],
            ['nullableFloat', 0.0],
            ['nullableBoolean', false],
            ['nullableArray', []],
        ];
    }

    public function testNullableGetterChecksTheResultOfALazyDefault(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Configuration value for key [missing] must be a string or null, integer given.');
        $this->repository->nullableString('missing', static fn () => 1);
    }

    public function testNullableGetterUsesTheOverriddenLookupThroughTheFacade(): void
    {
        $repository = new class extends Repository {
            public array $lookups = [];

            public function get(array|string $key, mixed $default = null): mixed
            {
                $this->lookups[] = $key;

                return $key === 'computed' ? 'value' : parent::get($key, $default);
            }
        };
        Config::swap($repository);

        $this->assertSame('value', Config::nullableString(key: 'computed'));
        $this->assertNull(Config::nullableString(default: null, key: 'missing'));
        $this->assertSame(['computed', 'missing'], $repository->lookups);

        $this->expectException(InvalidArgumentException::class);
        Config::nullableString(key: 'missing');
    }

    public function testItThrowsAnExceptionWhenTryingToGetNonStringValueAsString(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('#^Configuration value for key \[a\] must be a string, (.*) given.#');

        $this->repository->string('a');
    }

    public function testItGetsAsArray(): void
    {
        $this->assertSame(
            ['aaa', 'zzz'],
            $this->repository->array('array')
        );
    }

    public function testItThrowsAnExceptionWhenTryingToGetNonArrayValueAsArray(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('#Configuration value for key \[a.b\] must be an array, (.*) given.#');

        $this->repository->array('a.b');
    }

    public function testItGetsAsCollection(): void
    {
        $this->assertEquals(
            new Collection(['aaa', 'zzz']),
            $this->repository->collection('array')
        );
    }

    public function testItGetsAsBoolean(): void
    {
        $this->assertTrue(
            $this->repository->boolean('boolean')
        );
    }

    public function testItThrowsAnExceptionWhenTryingToGetNonBooleanValueAsBoolean(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('#Configuration value for key \[a.b\] must be a boolean, (.*) given.#');

        $this->repository->boolean('a.b');
    }

    public function testItGetsAsInteger(): void
    {
        $this->assertSame(
            1,
            $this->repository->integer('integer')
        );
    }

    public function testItThrowsAnExceptionWhenTryingToGetNonIntegerValueAsInteger(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('#Configuration value for key \[a.b\] must be an integer, (.*) given.#');

        $this->repository->integer('a.b');
    }

    public function testItGetsAsFloat(): void
    {
        $this->assertSame(
            1.1,
            $this->repository->float('float')
        );
    }

    public function testItThrowsAnExceptionWhenTryingToGetNonFloatValueAsFloat(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('#^Configuration value for key \[a.b\] must be a float, (.*) given.#');

        $this->repository->float('a.b');
    }
}
