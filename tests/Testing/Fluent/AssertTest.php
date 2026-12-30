<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing\Fluent;

use ArgumentCountError;
use Hypervel\Support\Collection;
use Hypervel\Testing\Fluent\AssertableJson;
use Hypervel\Tests\TestCase;
use Hypervel\Tests\Testing\Fixtures\ArrayableStubObject;
use Hypervel\Tests\Testing\Fixtures\BackedEnum;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use TypeError;

class AssertTest extends TestCase
{
    public function testAssertHas(): void
    {
        $assert = AssertableJson::fromArray([
            'prop' => 'value',
        ]);

        $assert->has('prop');
    }

    public function testAssertHasFailsWhenPropMissing(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'value',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [prop] does not exist.'));

        $assert->has('prop');
    }

    public function testAssertHasNestedProp(): void
    {
        $assert = AssertableJson::fromArray([
            'example' => [
                'nested' => 'nested-value',
            ],
        ]);

        $assert->has('example.nested');
    }

    public function testAssertHasFailsWhenNestedPropMissing(): void
    {
        $assert = AssertableJson::fromArray([
            'example' => [
                'nested' => 'nested-value',
            ],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [example.another] does not exist.'));

        $assert->has('example.another');
    }

    public function testAssertHasCountItemsInProp(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => [
                'baz' => 'example',
                'prop' => 'value',
            ],
        ]);

        $assert->has('bar', 2);
    }

    public function testAssertHasCountFailsWhenAmountOfItemsDoesNotMatch(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => [
                'baz' => 'example',
                'prop' => 'value',
            ],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [bar] does not have the expected size.'));

        $assert->has('bar', 1);
    }

    public function testAssertHasCountFailsWhenPropMissing(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => [
                'baz' => 'example',
                'prop' => 'value',
            ],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [baz] does not exist.'));

        $assert->has('baz', 1);
    }

    public function testAssertHasFailsWhenSecondArgumentUnsupportedType(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'baz',
        ]);

        $this->expectException(TypeError::class);

        $assert->has('bar', 'invalid');
    }

    public function testHasRejectsAnIntegerCount(): void
    {
        $this->expectException(TypeError::class);

        AssertableJson::fromArray(['one'])->has(1);
    }

    public function testAssertHasWithWhereNotDoesNotFail(): void
    {
        $assert = AssertableJson::fromArray([
            'data' => [
                [
                    'id' => 1,
                    'name' => 'Taylor',
                ],
                [
                    'id' => 2,
                    'name' => 'Nuno',
                ],
            ],
        ]);

        $assert->has('data', function ($bar) {
            $bar->count(2)
                ->each(fn ($json) => $json->whereNot('id', 3)->etc());
        });
    }

    public function testAssertHasWithWhereNotFails(): void
    {
        $assert = AssertableJson::fromArray([
            'data' => [
                [
                    'id' => 1,
                    'name' => 'Taylor',
                ],
                [
                    'id' => 2,
                    'name' => 'Mateus',
                ],
            ],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [data.1.id] contains a value that should be missing: [id, 2]'));

        $assert->has('data', function (AssertableJson $bar): void {
            $bar->count(2)
                ->each(fn (AssertableJson $json): AssertableJson => $json->whereNot('id', 2)->etc());
        });
    }

    public function testAssertHasWithWhereNotDoesNotFailClosure(): void
    {
        $assert = AssertableJson::fromArray([
            'data' => [
                [
                    'id' => 1,
                    'name' => 'Taylor',
                ],
                [
                    'id' => 2,
                    'name' => 'Mateus',
                ],
            ],
        ]);

        $assert->has('data', function ($bar) {
            $bar->count(2)
                ->each(fn ($json) => $json->whereNot('id', fn ($value) => $value === 3)->etc());
        });
    }

    public function testAssertHasWithWhereNotFailsClosure(): void
    {
        $assert = AssertableJson::fromArray([
            'data' => [
                [
                    'id' => 1,
                    'name' => 'Taylor',
                ],
                [
                    'id' => 2,
                    'name' => 'Mateus',
                ],
            ],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [data.1.id] was marked as invalid using a closure.'));

        $assert->has('data', function (AssertableJson $bar): void {
            $bar->count(2)
                ->each(fn (AssertableJson $json): AssertableJson => $json->whereNot('id', fn (int $value): bool => $value === 2)->etc());
        });
    }

    public function testAssertCount(): void
    {
        $assert = AssertableJson::fromArray([
            'foo',
            'bar',
            'baz',
        ]);

        $assert->count(3);
    }

    public function testAssertCountFails(): void
    {
        $assert = AssertableJson::fromArray([
            'foo',
            'bar',
            'baz',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Root level does not have the expected size.'));

        $assert->count(2);
    }

    public function testAssertCountFailsScoped(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => [
                'baz' => 'example',
                'prop' => 'value',
            ],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [bar] does not have the expected size.'));

        $assert->has('bar', function (AssertableJson $bar): void {
            $bar->count(3);
        });
    }

    public function testAssertBetween(): void
    {
        $assert = AssertableJson::fromArray([
            'foo',
            'bar',
            'baz',
        ]);

        $assert->countBetween(1, 3);
    }

    public function testAssertBetweenFails(): void
    {
        $assert = AssertableJson::fromArray([
            'foo',
            'bar',
            'baz',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Root level size is not less than or equal to [2].'));

        $assert->countBetween(1, 2);
    }

    public function testAssertBetweenLowestValueFails(): void
    {
        $assert = AssertableJson::fromArray([
            'foo',
            'bar',
            'baz',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Root level size is not greater than or equal to [4].'));

        $assert->countBetween(4, 3);
    }

    public function testAssertBetweenFailsScoped(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => [
                'baz' => 'example',
                'prop' => 'value',
                'foo' => 'value',
            ],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [bar] size is not less than or equal to [2].'));

        $assert->has('bar', function (AssertableJson $bar): void {
            $bar->countBetween(1, 2);
        });
    }

    public function testAssertMissing(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => [
                'bar' => true,
            ],
        ]);

        $assert->missing('foo.baz');
    }

    public function testAssertMissingFailsWhenPropExists(): void
    {
        $assert = AssertableJson::fromArray([
            'prop' => 'value',
            'foo' => [
                'bar' => true,
            ],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [foo.bar] was found while it was expected to be missing.'));

        $assert->missing('foo.bar');
    }

    public function testAssertWhereMatchesValue(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'value',
        ]);

        $assert->where('bar', 'value');
    }

    public function testAssertWhereFailsWhenDoesNotMatchValue(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'value',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [bar] does not match the expected value.'));

        $assert->where('bar', 'invalid');
    }

    public function testAssertWhereFailsWhenMissing(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'value',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [baz] does not exist.'));

        $assert->where('baz', 'invalid');
    }

    public function testAssertWhereFailsWhenMatchingLoosely(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 1,
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [bar] does not match the expected value.'));

        $assert->where('bar', true);
    }

    public function testAssertWhereUsingClosure(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'baz',
        ]);

        $assert->where('bar', function ($value) {
            return $value === 'baz';
        });
    }

    public function testAssertWhereFailsWhenDoesNotMatchValueUsingClosure(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'baz',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [bar] was marked as invalid using a closure.'));

        $assert->where('bar', function (string $value): bool {
            return $value === 'invalid';
        });
    }

    public function testAssertWhereClosureArrayValuesAreAutomaticallyCastedToCollections(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => [
                'baz' => 'foo',
                'example' => 'value',
            ],
        ]);

        $assert->where('bar', function ($value) {
            $this->assertInstanceOf(Collection::class, $value);

            return $value->count() === 2;
        });
    }

    public function testAssertWhereMatchesValueUsingArrayable(): void
    {
        $stub = ArrayableStubObject::make(['foo' => 'bar']);

        $assert = AssertableJson::fromArray([
            'bar' => $stub->toArray(),
        ]);

        $assert->where('bar', $stub);
    }

    public function testWhereIgnoresNestedObjectKeyOrder(): void
    {
        $assert = AssertableJson::fromArray([
            'data' => [
                'labels' => [1 => 'one', '01' => 'zero one'],
                'user' => [
                    'id' => 1,
                    'name' => 'Taylor',
                ],
            ],
        ]);

        $assert->where('data', [
            'user' => [
                'name' => 'Taylor',
                'id' => 1,
            ],
            'labels' => ['01' => 'zero one', 1 => 'one'],
        ]);
    }

    public function testAssertWhereFailsWhenDoesNotMatchValueUsingArrayable(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => ['id' => 1, 'name' => 'Example'],
            'baz' => [
                'id' => 1,
                'name' => 'Taylor Otwell',
                'email' => 'taylor@laravel.com',
                'email_verified_at' => '2021-01-22T10:34:42.000000Z',
                'created_at' => '2021-01-22T10:34:42.000000Z',
                'updated_at' => '2021-01-22T10:34:42.000000Z',
            ],
        ]);

        $assert
            ->where('bar', ArrayableStubObject::make(['name' => 'Example', 'id' => 1]))
            ->where('baz', [
                'name' => 'Taylor Otwell',
                'email' => 'taylor@laravel.com',
                'id' => 1,
                'email_verified_at' => '2021-01-22T10:34:42.000000Z',
                'updated_at' => '2021-01-22T10:34:42.000000Z',
                'created_at' => '2021-01-22T10:34:42.000000Z',
            ]);
    }

    public function testAssertWhereUsingBackedEnum(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => BackedEnum::Test->value,
        ]);

        $assert->where('bar', BackedEnum::Test);

        $assert = AssertableJson::fromArray([
            'bar' => BackedEnum::TestEmpty->value,
        ]);

        $assert->where('bar', BackedEnum::TestEmpty);
    }

    public function testAssertWhereFailsUsingBackedEnum(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => BackedEnum::Test->value,
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [bar] does not match the expected value.'));

        $assert->where('bar', BackedEnum::TestEmpty);
    }

    public function testAssertWhereNullMatchesValue(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => null,
        ]);

        $assert->whereNull('bar');
    }

    public function testAssertWhereNullFailsWhenNotNull(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'value',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [bar] should be null.'));

        $assert->whereNull('bar');
    }

    public function testAssertWhereNullFailsWhenMissing(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'value',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [baz] does not exist.'));

        $assert->whereNull('baz');
    }

    public function testAssertWhereNotNullMatchesValue(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'value',
        ]);

        $assert->whereNotNull('bar');
    }

    public function testAssertWhereNotNullFailsWhenNull(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => null,
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [bar] should not be null.'));

        $assert->whereNotNull('bar');
    }

    public function testAssertWhereNotNullFailsWhenMissing(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'value',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [baz] does not exist.'));

        $assert->whereNotNull('baz');
    }

    public function testAssertWhereContainsFailsWithEmptyValue(): void
    {
        $assert = AssertableJson::fromArray([]);

        $this->expectExceptionObject(new AssertionFailedError('Property [foo] does not contain [\'1\'].'));

        $assert->whereContains('foo', '1');
    }

    public function testAssertWhereContainsFailsWithMissingValue(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => ['bar', 'baz'],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [foo] does not contain [\'invalid\'].'));

        $assert->whereContains('foo', 'bar')->whereContains('foo', 'baz')->whereContains('foo', 'invalid');
    }

    public function testAssertWhereContainsFailsWithMissingNestedValue(): void
    {
        $assert = AssertableJson::fromArray([
            ['id' => 1],
            ['id' => 2],
            ['id' => 3],
            ['id' => 4],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [id] does not contain [5].'));

        foreach ([1, 2, 3, 4, 5] as $id) {
            $assert->whereContains('id', $id);
        }
    }

    public function testAssertWhereContainsFailsWhenDoesNotMatchType(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => [1, 2, 3, 4],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [foo] does not contain [\'1\'].'));

        $assert->whereContains('foo', '1');
    }

    public function testAssertWhereContainsFailsWhenDoesNotSatisfyClosure(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => [1, 2, 3, 4],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [foo] does not contain a value matching the predicate.'));

        $assert->whereContains('foo', fn (int $actual): bool => $actual === 5);
    }

    public function testAssertWhereContainsWithNestedValue(): void
    {
        $assert = AssertableJson::fromArray([
            ['id' => 1],
            ['id' => 2],
            ['id' => 3],
            ['id' => 4],
        ]);

        $assert->whereContains('id', 1)->interacted();
        foreach ([4, 3, 2, 1] as $id) {
            $assert->whereContains('id', $id);
        }
    }

    public function testAssertWhereContainsWithMatchingType(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => [1, 2, 3, 4],
        ]);

        $assert->whereContains('foo', 1);
    }

    public function testAssertWhereContainsWithNullValue(): void
    {
        $assert = AssertableJson::fromArray(['foo' => [null]]);

        $assert->whereContains('foo', null)->interacted();
    }

    public function testMissingRecordFieldCannotMatchNull(): void
    {
        $this->expectException(AssertionFailedError::class);

        AssertableJson::fromArray([['id' => 1], ['name' => 'one']])->whereContains('id', null);
    }

    public function testWhereContainsCannotMatchASiblingOfANullProperty(): void
    {
        $this->expectException(AssertionFailedError::class);

        AssertableJson::fromArray(['tags' => null, 'name' => 'one'])->whereContains('tags', 'one');
    }

    public function testWhereContainsIgnoresObjectKeyOrderButPreservesListOrder(): void
    {
        $tag = ['name' => 'php', 'ids' => [1, 2]];
        $expected = ['ids' => [1, 2], 'name' => 'php'];

        $json = AssertableJson::fromArray(['tags' => [$tag]]);
        $json->whereContains('tags', $expected);
        AssertableJson::fromArray([['tag' => $tag]])->whereContains('tag', $expected);

        $this->expectException(AssertionFailedError::class);

        $json->whereContains('tags', ['name' => 'php', 'ids' => [2, 1]]);
    }

    public function testWhereContainsDoesNotSearchInsideAnArrayElement(): void
    {
        $assert = AssertableJson::fromArray(['tags' => [['tags' => 'one']]]);

        $assert->whereContains('tags', ['tags' => 'one'])->whereNot('tags', [['tags' => 'two']]);

        $this->expectException(AssertionFailedError::class);

        $assert->whereContains('tags', 'one');
    }

    public function testAssertWhereContainsWithOutOfOrderMatchingType(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => [4, 1, 7, 3],
        ]);

        foreach ([1, 7, 4, 3] as $value) {
            $assert->whereContains('foo', $value);
        }
    }

    public function testAssertWhereContainsWithOutOfOrderNestedMatchingType(): void
    {
        $assert = AssertableJson::fromArray([
            ['bar' => 5],
            ['baz' => 4],
            ['zal' => 8],
        ]);

        $assert->whereContains('baz', 4);
    }

    public function testAssertWhereContainsWithClosure(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => [1, 2, 3, 4],
        ]);

        $assert->whereContains('foo', function ($actual) {
            return $actual % 3 === 0;
        });
    }

    public function testAssertWhereContainsWithNestedClosure(): void
    {
        $assert = AssertableJson::fromArray([['id' => 1], ['id' => 3]]);

        $assert->whereContains('id', fn (int $id): bool => $id % 3 === 0);
    }

    public function testWhereContainsRequiresAnArrayEvenForNullExpectations(): void
    {
        $this->expectException(AssertionFailedError::class);

        AssertableJson::fromArray(['foo' => 1])->whereContains('foo', null);
    }

    public function testAssertWhereContainsUsingBackedEnum(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => [BackedEnum::Test->value],
        ]);

        $assert->whereContains('bar', BackedEnum::Test);

        $assert = AssertableJson::fromArray([
            'bar' => [BackedEnum::TestEmpty->value],
        ]);

        $assert->whereContains('bar', BackedEnum::TestEmpty);
    }

    public function testAssertWhereContainsFailsUsingBackedEnum(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => [BackedEnum::TestEmpty->value],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [bar] does not contain [\'test\'].'));

        $assert->whereContains('bar', BackedEnum::Test);
    }

    public function testAssertNestedWhereMatchesValue(): void
    {
        $assert = AssertableJson::fromArray([
            'example' => [
                'nested' => 'nested-value',
            ],
        ]);

        $assert->where('example.nested', 'nested-value');
    }

    public function testAssertNestedWhereFailsWhenDoesNotMatchValue(): void
    {
        $assert = AssertableJson::fromArray([
            'example' => [
                'nested' => 'nested-value',
            ],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [example.nested] does not match the expected value.'));

        $assert->where('example.nested', 'another-value');
    }

    public function testAssertNestedWhereUsingBackedEnum(): void
    {
        $assert = AssertableJson::fromArray([
            'example' => [
                'nested' => BackedEnum::Test->value,
            ],
        ]);

        $assert->where('example.nested', BackedEnum::Test);
    }

    public function testAssertNestedWhereFailsUsingBackedEnum(): void
    {
        $assert = AssertableJson::fromArray([
            'example' => [
                'nested' => BackedEnum::TestEmpty->value,
            ],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [example.nested] does not match the expected value.'));

        $assert->where('example.nested', BackedEnum::Test);
    }

    public function testAssertWhereDoesNotMatchValue(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'value',
        ]);

        $assert->whereNot('bar', 'different_value');
    }

    public function testAssertWhereNotFailsWhenMatchingValue(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'value',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [bar] contains a value that should be missing: [bar, value]'));

        $assert->whereNot('bar', 'value');
    }

    public function testAssertWhereNotFailsWhenNotMissing(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'value',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [baz] does not exist.'));

        $assert->whereNot('baz', 'value');
    }

    public function testAssertWhereNotUsingClosure(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'baz',
        ]);

        $assert->whereNot('bar', function ($value) {
            return $value === 'foo';
        });
    }

    public function testAssertWhereNotFailsWhenMatchesValueUsingClosure(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'baz',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [bar] was marked as invalid using a closure.'));

        $assert->whereNot('bar', function (string $value): bool {
            return $value === 'baz';
        });
    }

    public function testAssertWhereNotUsingBackedEnum(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => BackedEnum::Test->value,
        ]);

        $assert->whereNot('bar', BackedEnum::TestEmpty);
    }

    public function testAssertWhereNotFailsUsingBackedEnum(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => BackedEnum::Test->value,
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [bar] contains a value that should be missing: [bar, test]'));

        $assert->whereNot('bar', BackedEnum::Test);
    }

    public function testStringIndexesScopeAndCountListItems(): void
    {
        $assert = AssertableJson::fromArray([
            ['id' => 1, 'tags' => ['a', 'b']],
        ]);

        $assert->has('0', fn (AssertableJson $item) => $item->where('id', 1)->etc());
        $assert->has('0', 2);
    }

    public function testHasTracksLiteralDottedAndNumericKeys(): void
    {
        AssertableJson::fromArray(['a.b' => [], 'a' => ['b' => [1]], 3 => true])
            ->has('a.b', 0)
            ->has('a', 1)
            ->has('3')
            ->interacted();
    }

    public function testHasRejectsASizeForAScalarProperty(): void
    {
        $this->expectException(AssertionFailedError::class);

        AssertableJson::fromArray(['name' => 'Sam'])->has('name', 3);
    }

    public function testScope(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => [
                'baz' => 'example',
                'prop' => 'value',
            ],
        ]);

        $called = false;
        $assert->has('bar', function (AssertableJson $assert) use (&$called) {
            $called = true;
            $assert
                ->where('baz', 'example')
                ->where('prop', 'value');
        });

        $this->assertTrue($called, 'The scoped query was never actually called.');
    }

    public function testScopeFailsWhenPropMissing(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => [
                'baz' => 'example',
                'prop' => 'value',
            ],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [baz] does not exist.'));

        $assert->has('baz', function (AssertableJson $item): void {
            $item->where('baz', 'example');
        });
    }

    public function testScopeFailsWhenPropSingleValue(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => 'value',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [bar] is not scopeable.'));

        $assert->has('bar', function (AssertableJson $item): void {
        });
    }

    public function testCountRejectsAnIgnoredPropertySize(): void
    {
        $this->expectException(ArgumentCountError::class);

        // @phpstan-ignore hypervel.extraArguments (the old form would only check the root count)
        AssertableJson::fromArray([])->count(0, 2);
    }

    public function testHasRejectsAnIgnoredCallback(): void
    {
        $this->expectException(ArgumentCountError::class);

        // @phpstan-ignore hypervel.extraArguments (the item check must not disappear)
        AssertableJson::fromArray(['bar' => []])->has('bar', 0, fn (AssertableJson $item) => $item->has('key'));
    }

    public function testCountAndScopeTheFirstItem(): void
    {
        AssertableJson::fromArray(['bar' => [['key' => 'first'], ['key' => 'second']]])
            ->has('bar', 2)
            ->has('bar.0', fn (AssertableJson $item) => $item->where('key', 'first'));
    }

    public function testFirstScope(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => [
                'key' => 'first',
            ],
            'bar' => [
                'key' => 'second',
            ],
        ]);

        $assert->first(function (AssertableJson $item) {
            $item->where('key', 'first');
        });
    }

    public function testFirstScopeFailsWhenNoProps(): void
    {
        $assert = AssertableJson::fromArray([]);

        $this->expectExceptionObject(new AssertionFailedError('Cannot scope directly onto the first element of the root level because it is empty.'));

        $assert->first(function (AssertableJson $item): void {
        });
    }

    public function testFirstNestedScopeFailsWhenNoProps(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => [],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Cannot scope directly onto the first element of property [foo] because it is empty.'));

        $assert->has('foo', function (AssertableJson $assert): void {
            $assert->count(0)->first(function (AssertableJson $item): void {
            });
        });
    }

    public function testFirstScopeFailsWhenPropSingleValue(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => 'bar',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [foo] is not scopeable.'));

        $assert->first(function (AssertableJson $item): void {
        });
    }

    public function testEachScope(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => [
                'key' => 'first',
            ],
            'bar' => [
                'key' => 'second',
            ],
        ]);

        $assert->each(function (AssertableJson $item) {
            $item->whereType('key', 'string');
        });
    }

    public function testEachScopeFailsWhenNoProps(): void
    {
        $assert = AssertableJson::fromArray([]);

        $this->expectExceptionObject(new AssertionFailedError('Cannot scope directly onto each element of the root level because it is empty.'));

        $assert->each(function (AssertableJson $item): void {
        });
    }

    public function testEachNestedScopeFailsWhenNoProps(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => [],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Cannot scope directly onto each element of property [foo] because it is empty.'));

        $assert->has('foo', function (AssertableJson $assert): void {
            $assert->each(function (AssertableJson $item): void {
            });
        });
    }

    public function testEachScopeFailsWhenPropSingleValue(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => 'bar',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [foo] is not scopeable.'));

        $assert->each(function (AssertableJson $item): void {
        });
    }

    public function testFailsWhenNotInteractingWithAllPropsInScope(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => [
                'baz' => 'example',
                'prop' => 'value',
            ],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Unexpected properties were found in scope [bar].'));

        $assert->has('bar', function (AssertableJson $item): void {
            $item->where('baz', 'example');
        });
    }

    public function testDisableInteractionCheckForCurrentScope(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => [
                'baz' => 'example',
                'prop' => 'value',
            ],
        ]);

        $assert->has('bar', function (AssertableJson $item) {
            $item->etc();
        });
    }

    public function testCannotDisableInteractionCheckForDifferentScopes(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => [
                'baz' => [
                    'foo' => 'bar',
                    'example' => 'value',
                ],
                'prop' => 'value',
            ],
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Unexpected properties were found in scope [bar.baz].'));

        $assert->has('bar', function (AssertableJson $item): void {
            $item
                ->etc()
                ->has('baz', function (AssertableJson $item): void {
                });
        });
    }

    public function testTopLevelPropInteractionDisabledByDefault(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => 'bar',
            'bar' => 'baz',
        ]);

        $assert->has('foo');
    }

    public function testTopLevelInteractionEnabledWhenInteractedFlagSet(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => 'bar',
            'bar' => 'baz',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Unexpected properties were found on the root level.'));

        $assert
            ->has('foo')
            ->interacted();
    }

    public function testAssertWhereTypeString(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => 'bar',
        ]);

        $assert->whereType('foo', 'string');
    }

    public function testAssertWhereTypeInteger(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => 123,
        ]);

        $assert->whereType('foo', 'integer');
    }

    public function testAssertWhereTypeBoolean(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => true,
        ]);

        $assert->whereType('foo', 'boolean');
    }

    public function testAssertWhereTypeDouble(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => 12.3,
        ]);

        $assert->whereType('foo', 'double');
    }

    public function testAssertWhereTypeArray(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => ['bar', 'baz'],
            'bar' => ['foo' => 'baz'],
        ]);

        $assert->whereType('foo', 'array');
        $assert->whereType('bar', 'array');
    }

    public function testAssertWhereTypeNull(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => null,
        ]);

        $assert->whereType('foo', 'null');
    }

    public function testAssertWhereTypeWhenWrongTypeIsGiven(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => 'bar',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [foo] is not of expected type [integer].'));

        $assert->whereType('foo', 'integer');
    }

    public function testAssertWhereTypeWithUnionTypes(): void
    {
        $firstAssert = AssertableJson::fromArray([
            'foo' => 'bar',
        ]);

        $secondAssert = AssertableJson::fromArray([
            'foo' => null,
        ]);

        $firstAssert->whereType('foo', ['string', 'null']);
        $secondAssert->whereType('foo', ['string', 'null']);
    }

    public function testAssertWhereTypeWhenWrongUnionTypeIsGiven(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => 123,
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [foo] is not of expected type [string|null].'));

        $assert->whereType('foo', ['string', 'null']);
    }

    public function testAssertWhereTypeWithPipeInUnionType(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => 'bar',
        ]);

        $assert->whereType('foo', 'string|null');
    }

    public function testAssertWhereTypeWithPipeInWrongUnionType(): void
    {
        $assert = AssertableJson::fromArray([
            'foo' => 'bar',
        ]);

        $this->expectExceptionObject(new AssertionFailedError('Property [foo] is not of expected type [integer|null].'));

        $assert->whereType('foo', 'integer|null');
    }

    public function testHasAnyTracksAllMatchesAndRequiresOne(): void
    {
        $json = AssertableJson::fromArray(['id' => 1, 'name' => null]);
        $json->hasAny(['email', 'id', 'name'])->interacted();

        $this->expectException(AssertionFailedError::class);

        $json->hasAny(['email', 'phone']);
    }

    public function testHasAnyRejectsIgnoredArguments(): void
    {
        $this->expectException(ArgumentCountError::class);

        // @phpstan-ignore hypervel.extraArguments (verify that a second argument cannot silently drop a check)
        AssertableJson::fromArray(['id' => 1])->hasAny(['id'], 'name');
    }

    /** @param list<string> $keys */
    #[TestWith([[]])]
    #[TestWith([['id', ' ']])]
    public function testHasAnyRejectsEmptyListsAndBlankNames(array $keys): void
    {
        $this->expectException(AssertionFailedError::class);

        AssertableJson::fromArray(['id' => 1])->hasAny($keys);
    }

    public function testMacroable(): void
    {
        AssertableJson::macro('myCustomMacro', function (): never {
            throw new RuntimeException('My Custom Macro was called!');
        });

        $this->expectExceptionObject(new RuntimeException('My Custom Macro was called!'));

        $assert = AssertableJson::fromArray(['foo' => 'bar']);
        $assert->myCustomMacro();
    }

    public function testTappable(): void
    {
        $assert = AssertableJson::fromArray([
            'bar' => [
                'baz' => 'example',
                'prop' => 'value',
            ],
        ]);

        $called = false;
        $assert->has('bar', function (AssertableJson $assert) use (&$called) {
            $assert->etc();
            $assert->tap(function (AssertableJson $assert) use (&$called) {
                $called = true;
            });
        });

        $this->assertTrue($called, 'The scoped query was never actually called.');
    }
}
