<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Hypervel\JmesPath\Exceptions\EvaluationException;
use Hypervel\JmesPath\Exceptions\ExpressionBudgetExceededException;
use Hypervel\JmesPath\Expression;
use Hypervel\JmesPath\ExpressionFunction;
use Hypervel\JmesPath\ExpressionFunctions;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function array_fill;
use function array_filter;
use function array_map;
use function array_merge;
use function array_values;
use function end;
use function implode;
use function json_decode;
use function json_encode;
use function range;

class EvaluationTest extends TestCase
{
    #[DataProvider('invalidEvaluationProvider')]
    public function testRejectsInvalidValues(string $expression, mixed $data, string $message, bool $associative = false): void
    {
        $exception = null;

        try {
            Expression::compile($expression, associative: $associative)->search($data);
        } catch (EvaluationException $exception) {
        }

        $this->assertInstanceOf(EvaluationException::class, $exception);
        $this->assertNotInstanceOf(ExpressionBudgetExceededException::class, $exception);
        $this->assertSame($message, $exception->getMessage());
    }

    /**
     * Return expressions whose evaluation must fail, including single-element collections.
     *
     * @return iterable<string, array{0: string, 1: mixed, 2: string, 3?: bool}>
     */
    public static function invalidEvaluationProvider(): iterable
    {
        yield 'variable outside its scope' => ['[let $foo = @ in $foo, $foo]', [], 'Undefined variable: $foo'];
        yield 'null merge argument' => ['merge(`{"x":1}`, `null`)', null, 'Argument 2 of merge() must be an object; null given.'];
        yield 'min of one array' => ['min(@)', [[1]], 'Argument 1 of min() must contain only numbers or only strings; array found.'];
        yield 'min_by with one invalid key' => ['min_by(@, &a)', [['a' => false]], 'The expression in argument 2 of min_by() must return only numbers or only strings; boolean returned.'];
        yield 'sum of a boolean' => ['sum(@)', [false], 'Argument 1 of sum() must contain only numbers; boolean found.'];
        yield 'sum of one string' => ['sum(@)', ['a'], 'Argument 1 of sum() must contain only numbers; string found.'];
        yield 'avg of a boolean' => ['avg(@)', [false], 'Argument 1 of avg() must contain only numbers; boolean found.'];
        yield 'average starts with a string' => ['avg(@)', ['a', 1, 2], 'Argument 1 of avg() must contain only numbers; string found.'];
        yield 'sum starts with a string' => ['sum(@)', ['a', 1, 2], 'Argument 1 of sum() must contain only numbers; string found.'];
        yield 'sort of one array' => ['sort(@)', [[1]], 'Argument 1 of sort() must contain only numbers or only strings; array found.'];
        yield 'max of one array' => ['max(@)', [[1]], 'Argument 1 of max() must contain only numbers or only strings; array found.'];
        yield 'max of one boolean' => ['max(@)', [true], 'Argument 1 of max() must contain only numbers or only strings; boolean found.'];
        yield 'sort of one boolean' => ['sort(@)', [true], 'Argument 1 of sort() must contain only numbers or only strings; boolean found.'];
        yield 'sort_by with one boolean key' => ['sort_by(@, &k)', [['k' => true]], 'The expression in argument 2 of sort_by() must return only numbers or only strings; boolean returned.'];
        yield 'max_by with one invalid key' => ['max_by(@, &a)', [['a' => false]], 'The expression in argument 2 of max_by() must return only numbers or only strings; boolean returned.'];
        yield 'sort_by with one invalid key' => ['sort_by(@, &a)', [['a' => [1]]], 'The expression in argument 2 of sort_by() must return only numbers or only strings; array returned.'];
        yield 'max of mixed types' => ['max(@)', [1, 'a'], 'Argument 1 of max() must contain only numbers or only strings; string found.'];
        yield 'sort of mixed types' => ['sort(@)', [1, 'a'], 'Argument 1 of sort() must contain only numbers or only strings; string found.'];
        yield 'max_by with mixed key types' => ['max_by(@, &k)', [['k' => 1], ['k' => 'a']], 'The expression in argument 2 of max_by() must return only numbers or only strings; string returned.'];
        yield 'min_by with mixed key types' => ['min_by(@, &k)', [['k' => 1], ['k' => 'a']], 'The expression in argument 2 of min_by() must return only numbers or only strings; string returned.'];
        yield 'map of a non-array' => ['map(&a, @)', null, 'Argument 2 of map() must be an array; null given.'];
        yield 'join of one number' => ["join(',', @)", [1], 'Argument 2 of join() must contain only strings; number found.'];
        yield 'join of null' => ["join('|', @)", [null], 'Argument 2 of join() must contain only strings; null found.'];
        yield 'merge of a list' => ['merge(@)', [1], 'Argument 1 of merge() must be an object; array given.'];
        yield 'merge of a single number' => ['merge(@)', 1, 'Argument 1 of merge() must be an object; number given.'];
        yield 'merge of a number' => ['merge(`{"a": 1}`, `1`)', null, 'Argument 2 of merge() must be an object; number given.'];
        yield 'merge of an integer-like property in associative mode' => ['merge(@)', json_decode('{"1": 2}'), 'Argument 1 of merge() has a property name that cannot be an array key in associative mode.', true];
        yield 'merge of a null-byte key in object mode' => ['merge(@)', ["\0a" => 1], 'Argument 1 of merge() has a key that cannot be an object property.'];
        yield 'values of a list' => ['values(@)', [1], 'Argument 1 of values() must be an object; array given.'];
        yield 'values of a list in associative mode' => ['values(@)', [1], 'Argument 1 of values() must be an object; array given.', true];
        yield 'values of an empty list' => ['values(@)', [], 'Argument 1 of values() must be an object; array given.'];
        yield 'to_string of a non-finite number' => ['to_string(sum(@))', [1e308, 1e308], 'The JMESPath expression produced a value that is not JSON [non-finite number].'];
        yield 'a nested non-finite result' => ['[sum(@)]', [1e308, 1e308], 'The JMESPath expression produced a value that is not JSON [non-finite number].'];
        yield 'an expression reference result' => ['&a', null, 'The JMESPath expression produced a value that is not JSON [Closure].'];
    }

    #[DataProvider('invalidUtf8Results')]
    public function testRejectsInvalidUtf8FromACustomFunction(mixed $result): void
    {
        $functions = new ExpressionFunctions(new ExpressionFunction('output', [], static fn () => $result));

        $this->expectException(EvaluationException::class);
        $this->expectExceptionMessage('not valid UTF-8');
        Expression::compile('output()', functions: $functions)->search(null);
    }

    public static function invalidUtf8Results(): iterable
    {
        yield 'string' => ["\xFF"];
        yield 'list member' => [["\xFF"]];
        yield 'member name' => [["\xFF" => 1]];
    }

    #[DataProvider('functionResultProvider')]
    public function testEvaluatesFunctions(string $expression, mixed $data, mixed $expected): void
    {
        $this->assertSame($expected, Expression::compile($expression)->search($data));
    }

    /**
     * Return function calls and their results.
     *
     * @return iterable<string, array{string, mixed, mixed}>
     */
    public static function functionResultProvider(): iterable
    {
        yield 'average with an overflowing sum' => ['avg(@)', [1e308, 1e308], 1e308];
        yield 'average of maximal floats' => ['avg(@)', array_fill(0, 3, PHP_FLOAT_MAX), PHP_FLOAT_MAX];
        yield 'subnormal residual after overflow and cancellation' => ['avg(@)', [1e308, 1e308, -1e308, -1e308, 4e-323], 4e-323 / 5];
        yield 'average of one float' => ['avg(@)', [1.5], 1.5];
        yield 'sum of one float' => ['sum(@)', [1.5], 1.5];
        yield 'join of one string' => ["join('|', @)", ['a'], 'a'];
        yield 'sort of one string' => ['sort(@)', ['a'], ['a']];
        yield 'max_by of one element' => ['max_by(@, &k)', [['k' => 1]], ['k' => 1]];
        yield 'min_by of one element' => ['min_by(@, &k)', [['k' => 1]], ['k' => 1]];
        yield 'sort_by of one element' => ['sort_by(@, &k)', [['k' => 1]], [['k' => 1]]];
        yield 'flatten preserves mixed elements in order' => ['[]', [1, ['name' => 'x'], [], [2, 3], 4, 5, [6], 7], [1, ['name' => 'x'], 2, 3, 4, 5, 6, 7]];
        yield 'function sees a missing field as null' => ['missing.type(@)', [], 'null'];
        yield 'function supplies a fallback for a missing field' => ["missing.not_null(@, 'fallback')", [], 'fallback'];
        yield 'function supplies a fallback for an unordered comparison' => ["not_null('a' < `1`, 'fallback')", null, 'fallback'];
        yield 'comparison of strings is null' => ["'a' > 'a'", null, null];
        yield 'comparison of a number and a list is null' => ['`1` >= `[]`', null, null];
        yield 'comparison with a missing field is null' => ['missing <= `1`', [], null];
        yield 'contains finds an empty search in text' => ["contains(@, '')", 'foobar', true];
        yield 'projected function receives null for missing and null fields' => [
            'items[*].a.type(@)',
            ['items' => [['a' => 1], ['a' => null], []]],
            ['number', 'null', 'null'],
        ];
        yield 'a non-numeric comparison passes null to the next function' => ["('a' < `1`).not_null(@, 'fallback')", null, 'fallback'];
        yield 'contains finds an empty string in an empty string' => ["contains(@, '')", '', true];
        yield 'to_string of an object' => ['to_string(@)', (object) ['foo' => 'bar'], '{"foo":"bar"}'];
        yield 'values of an empty object' => ['values(@)', new stdClass, []];
        yield 'reverse of a two-byte character' => ['reverse(@)', "\u{00E9}a", "a\u{00E9}"];
        yield 'reverse of a three-byte character' => ['reverse(@)', "ab\u{2603}", "\u{2603}ba"];
        yield 'contains does not convert strings' => ["contains(@, '2')", [1, 2, 3], false];
        yield 'contains does not convert numbers' => ['contains(@, `1`)', ['1', 8], false];
        yield 'contains compares numbers numerically' => ['contains(@, `2.0`)', [1, 2], true];
        yield 'contains compares a map with an object' => ['contains(list, object)', ['list' => [['a' => 1]], 'object' => (object) ['a' => 1]], true];
        yield 'contains of a number in a string' => ['contains(@, `123`)', 'foobar', false];
        yield 'max of numeric strings' => ['max(@)', ['10', '9'], '9'];
        yield 'max of a leading zero' => ['max(@)', ['01', '1'], '1'];
        yield 'max of an exponent' => ['max(@)', ['1e2', '50'], '50'];
        yield 'min of numeric strings' => ['min(@)', ['10', '9'], '10'];
        yield 'min of a leading zero' => ['min(@)', ['01', '1'], '01'];
        yield 'min of an exponent' => ['min(@)', ['1e2', '50'], '1e2'];
        yield 'max_by of string keys' => ['max_by(@, &k)', [['k' => '10'], ['k' => '9']], ['k' => '9']];
        yield 'min_by of string keys' => ['min_by(@, &k)', [['k' => '10'], ['k' => '9']], ['k' => '10']];
        yield 'max after a zero' => ['max(@)', [0, 1], 1];
        yield 'max of zero' => ['max(@)', [0], 0];
        yield 'max of an empty string' => ['max(@)', [''], ''];
        yield 'max after a zero string' => ['max(@)', ['0', '1'], '1'];
        yield 'max of mixed numbers' => ['max(@)', [2.5, 10, 2], 10];
        yield 'max_by keeps the first of equal keys' => ['max_by(@, &k)', [['k' => 1, 'name' => 'first'], ['k' => 1, 'name' => 'second']], ['k' => 1, 'name' => 'first']];
        yield 'min_by keeps the first of equal keys' => ['min_by(@, &k)', [['k' => 1, 'name' => 'first'], ['k' => 1, 'name' => 'second']], ['k' => 1, 'name' => 'first']];
        yield 'max_by compares the surviving key again' => ['max_by(@, &k)', [['k' => 3], ['k' => 1], ['k' => 2]], ['k' => 3]];
        yield 'sort of floats' => ['sort(@)', [0.6058, 0.20155, 0.63554], [0.20155, 0.6058, 0.63554]];
        yield 'sort of negative numbers' => ['sort(@)', [-1, -2, 3], [-2, -1, 3]];
        yield 'sort of a large float' => ['sort(@)', [1.0E+20, 5], [5, 1.0E+20]];
        yield 'sort of mixed numbers' => ['sort(@)', [2.5, 10, 2], [2, 2.5, 10]];
        yield 'sort of prefixed strings' => ['sort(@)', ['x10', 'x2', 'x1'], ['x1', 'x10', 'x2']];
        yield 'sort of numeric strings' => ['sort(@)', ['10', '9', '2'], ['10', '2', '9']];
        yield 'sort of leading zeros' => ['sort(@)', ['1', '01', '001'], ['001', '01', '1']];
        yield 'sort_by of float keys' => ['sort_by(@, &w)[].v', [['v' => 'A', 'w' => 0.63554], ['v' => 'B', 'w' => 0.20155], ['v' => 'C', 'w' => 0.6058]], ['B', 'C', 'A']];
        yield 'sort_by of converted float keys' => ['sort_by(@, &to_number(w))[].v', [['v' => 'A', 'w' => 0.63554], ['v' => 'B', 'w' => 0.20155], ['v' => 'C', 'w' => 0.6058]], ['B', 'C', 'A']];
    }

    #[DataProvider('toNumberProvider')]
    public function testConvertsJsonNumberStrings(string $input, int|float|null $expected): void
    {
        $this->assertSame($expected, Expression::compile('to_number(@)')->search($input));
    }

    /**
     * Return strings and the numbers to_number() makes of them.
     *
     * @return list<array{string, null|float|int}>
     */
    public static function toNumberProvider(): array
    {
        return [
            ['1e2', 100.0],
            ['1E+2', 100.0],
            ['1E-2', 0.01],
            ['1.5', 1.5],
            ['-0', 0],
            [(string) PHP_INT_MAX, PHP_INT_MAX],
            [(string) PHP_INT_MIN, PHP_INT_MIN],
            ['9223372036854775808', 9.223372036854776E+18],
            ['+1', null],
            ['01', null],
            [' 1', null],
            ['1 ', null],
            ["1\n", null],
            ['.5', null],
            ['1.', null],
            ['NaN', null],
            ['INF', null],
            ['0x1A', null],
            ['1e10000', null],
        ];
    }

    #[DataProvider('typeProvider')]
    public function testReportsTypes(string $expression, mixed $data, string $type, bool $associative = false): void
    {
        $this->assertSame($type, Expression::compile($expression, associative: $associative)->search($data));
    }

    /**
     * Return PHP values and their JMESPath types.
     *
     * @return iterable<string, array{0: string, 1: mixed, 2: string, 3?: bool}>
     */
    public static function typeProvider(): iterable
    {
        yield 'empty array' => ['type(@)', [], 'array'];
        yield 'empty array in associative mode' => ['type(@)', [], 'array', true];
        yield 'map' => ['type(@)', ['a' => 1], 'object'];
        yield 'expression reference' => ['type(&a)', null, 'expression'];
    }

    #[DataProvider('classificationProvider')]
    public function testClassifiesArraysAndObjects(string $expression, mixed $data, mixed $expected, bool $associative = false): void
    {
        $this->assertSame($expected, Expression::compile($expression, associative: $associative)->search($data));
    }

    /**
     * Return indexes and object projections over arrays and objects.
     *
     * @return iterable<string, array{0: string, 1: mixed, 2: mixed, 3?: bool}>
     */
    public static function classificationProvider(): iterable
    {
        $list = [1, 2];
        end($list);
        yield 'list with its internal pointer advanced' => ['[type(@), *]', $list, ['array', null]];
        yield 'index of a map' => ['@[0]', ['a' => 1], null];
        yield 'index of an object' => ['@[0]', (object) ['a' => 1], null];
        yield 'object projection of a list' => ['*', [1, 2], null];
        yield 'object projection of a map' => ['*', ['a' => 1], [1]];
        yield 'object projection of an object' => ['*', (object) ['a' => 1], [1]];
        yield 'object projection of an empty array' => ['*', [], null];
        yield 'object projection of an empty array in associative mode' => ['*', [], [], true];
    }

    #[DataProvider('truthinessProvider')]
    public function testAppliesJmesPathTruthiness(mixed $value, bool $truthy): void
    {
        $data = ['a' => $value, 'b' => 'x'];

        $this->assertSame(! $truthy, Expression::compile('!a')->search($data));
        $this->assertSame($truthy ? $value : 'x', Expression::compile('a || b')->search($data));
        $this->assertSame($truthy ? 'x' : $value, Expression::compile('a && b')->search($data));
        $this->assertSame($truthy ? [$value] : [], Expression::compile('[?a].a')->search([$data]));
    }

    /**
     * Return values beyond the compliance suite's and whether they are truthy.
     *
     * @return list<array{mixed, bool}>
     */
    public static function truthinessProvider(): array
    {
        return [
            [0.0, true],
            [-0.0, true],
            ['0', true],
            ['0.0', true],
            [[0], true],
            [(object) ['a' => 1], true],
            [new stdClass, false],
        ];
    }

    #[DataProvider('equalityProvider')]
    public function testComparesValuesAsJson(mixed $left, mixed $right, bool $equal, bool $associative = false): void
    {
        $data = ['left' => $left, 'right' => $right];

        $this->assertSame($equal, Expression::compile('left == right', associative: $associative)->search($data));
        $this->assertSame(! $equal, Expression::compile('left != right', associative: $associative)->search($data));
    }

    /**
     * Return pairs of values and whether they are equal as JSON.
     *
     * @return iterable<string, array{0: mixed, 1: mixed, 2: bool, 3?: bool}>
     */
    public static function equalityProvider(): iterable
    {
        yield 'integer and float' => [1, 1.0, true];
        yield 'map and object' => [['a' => 1], (object) ['a' => 1.0], true];
        yield 'nested objects' => [(object) ['a' => (object) ['b' => 1]], (object) ['a' => (object) ['b' => 1]], true];
        yield 'maps in different orders' => [['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1], true];
        yield 'empty array and object' => [[], new stdClass, false];
        yield 'empty array and object in associative mode' => [[], new stdClass, true, true];
        yield 'different members' => [['a' => 1], ['a' => 2], false];
        yield 'different lengths' => [[1], [1, 1], false];
        yield 'string and number' => ['1', 1, false];
        yield 'number and boolean' => [1, true, false];
        yield 'zero and null' => [0, null, false];
    }

    public function testKeepsJsonObjectsInObjectMode(): void
    {
        $data = json_decode('{"m": {}, "n": {"0": "z", "1": "y"}, "list": [true]}');
        $expression = Expression::compile('{m: m, n: n, zero: n."0", keys: keys(n), field: list."0"}');

        $this->assertSame(
            '{"m":{},"n":{"0":"z","1":"y"},"zero":"z","keys":["0","1"],"field":null}',
            json_encode($expression->search($data)),
        );
    }

    public function testMergesObjectsWithoutChangingThem(): void
    {
        $data = json_decode('{"a": {"x": 1, "y": 2}, "b": {"y": 3, "0": 4}}');

        $this->assertSame('{"x":1,"y":3,"0":4}', json_encode(Expression::compile('merge(a, b)')->search($data)));
        $this->assertSame('{"x":1,"y":2}', json_encode($data->a));
        $this->assertSame('{"y":3,"0":4}', json_encode($data->b));
        $merge = Expression::compile('merge(a, b)', associative: true);
        $this->assertSame(['a' => 1, 'b' => 2], $merge->search(['a' => (object) ['a' => 1], 'b' => ['b' => 2]]));
        $this->assertSame(['a' => 2], $merge->search(['a' => ['a' => 1], 'b' => (object) ['a' => 2]]));
        $this->assertSame(['x' => 1, 'y' => 3], Expression::compile('merge(a, b)', associative: true)->search([
            'a' => ['x' => 1, 'y' => 2],
            'b' => ['y' => 3],
        ]));
    }

    public function testSortByEvaluatesEachKeyOnceAndKeepsEqualKeysInOrder(): void
    {
        $data = array_map(static fn (int $index): array => ['key' => $index % 3, 'index' => $index], range(0, 511));
        $expected = array_merge(...array_map(
            static fn (int $key): array => array_values(array_filter(range(0, 511), static fn (int $index): bool => $index % 3 === $key)),
            [0, 1, 2],
        ));

        // About 15 units per key: re-evaluating keys for each comparison would need far more than this budget.
        $sorted = Expression::compile("sort_by(@, &join('', [to_string(key), to_string(key), to_string(key)]))[*].index")
            ->search($data, workUnits: 30_000);

        $this->assertSame($expected, $sorted);
    }

    public function testFlattensAndJoinsLargeListsWithinTheDefaultBudget(): void
    {
        $lists = array_map(static fn (int $index): array => [$index], range(1, 100_000));
        $strings = array_map(strval(...), range(1, 100_000));

        $this->assertSame(range(1, 100_000), Expression::compile('@[]')->search($lists));
        $this->assertSame(implode(',', $strings), Expression::compile("join(',', @)")->search($strings));
    }
}
