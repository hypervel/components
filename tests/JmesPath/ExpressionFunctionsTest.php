<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Closure;
use Hypervel\JmesPath\Exceptions\EvaluationException;
use Hypervel\JmesPath\Exceptions\ExpressionBudgetExceededException;
use Hypervel\JmesPath\Exceptions\InvalidExpressionException;
use Hypervel\JmesPath\Expression;
use Hypervel\JmesPath\ExpressionFunction;
use Hypervel\JmesPath\ExpressionFunctions;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;

use function array_map;
use function array_sum;
use function implode;
use function is_array;
use function range;

class ExpressionFunctionsTest extends TestCase
{
    /**
     * @param Closure(): mixed $define
     */
    #[DataProvider('invalidDefinitionProvider')]
    public function testRejectsInvalidDefinitions(Closure $define, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $define();
    }

    /**
     * Return definitions that cannot be registered.
     *
     * @return iterable<string, array{Closure(): mixed, string}>
     */
    public static function invalidDefinitionProvider(): iterable
    {
        $callback = static fn (): null => null;

        yield 'a name that is not an identifier' => [
            static fn () => new ExpressionFunction('to-upper', ['string'], $callback),
            'The JMESPath function name [to-upper] must be an identifier.',
        ];
        yield 'a repeated argument before the last' => [
            static fn () => new ExpressionFunction('pad', ['string...', 'number'], $callback),
            'Only the last argument of the JMESPath function [pad] may repeat.',
        ];
        yield 'a trailing newline in the name' => [
            static fn () => new ExpressionFunction("label\n", [], $callback),
            "The JMESPath function name [label\n] must be an identifier.",
        ];
        yield 'an unknown type' => [
            static fn () => new ExpressionFunction('half', ['integer'], $callback),
            'The JMESPath function [half] has an unknown argument type [integer].',
        ];
        yield 'an array of expressions' => [
            static fn () => new ExpressionFunction('apply', ['array[expression]'], $callback),
            'The JMESPath function [apply] has an unknown argument type [array[expression]].',
        ];
        yield 'an extension without a callback' => [
            static fn () => new ExpressionFunctions(new ExpressionFunction('half', ['number'])),
            'The JMESPath function [half] needs a callback.',
        ];
        yield 'a standard function name' => [
            static fn () => new ExpressionFunctions(new ExpressionFunction('abs', ['number'], $callback)),
            'The JMESPath function [abs] is a standard function and cannot be replaced.',
        ];
    }

    public function testAddsExtensionsToACopy(): void
    {
        $standard = new ExpressionFunctions;
        $first = new ExpressionFunction('label', ['string'], static fn (string $value): string => "first {$value}");
        $second = new ExpressionFunction('label', ['string'], static fn (string $value): string => "second {$value}");
        $functions = $standard->with($first)->with($second);

        $this->assertNull($standard->find('label'));
        $this->assertSame($second, $functions->find('label'));
        $this->assertSame('second a', Expression::compile("label('a')", functions: $functions)->search(null));
    }

    #[DataProvider('arityProvider')]
    public function testChecksExtensionArityWhenCompiling(string $source, ?string $message): void
    {
        $functions = new ExpressionFunctions(
            new ExpressionFunction('pair', ['any', 'any'], static fn (mixed $left, mixed $right): array => [$left, $right]),
            new ExpressionFunction('concat', ['string', 'string...'], static fn (string ...$values): string => implode('', $values)),
        );
        $exception = null;

        try {
            Expression::compile($source, functions: $functions);
        } catch (InvalidExpressionException $exception) {
        }

        $this->assertSame($message === null ? null : [$message], $exception?->messages());
    }

    /**
     * Return extension calls and the arity message each produces, if any.
     *
     * @return iterable<string, array{string, ?string}>
     */
    public static function arityProvider(): iterable
    {
        yield 'exact' => ['pair(a, b)', null];
        yield 'too few' => ['pair(a)', 'The :attribute expression function [pair] requires exactly [2] arguments; [1] given.'];
        yield 'too many' => ['pair(a, b, c)', 'The :attribute expression function [pair] requires exactly [2] arguments; [3] given.'];
        yield 'variadic minimum' => ['concat(a, b)', null];
        yield 'variadic repeats' => ['concat(a, b, c, d)', null];
        yield 'below the variadic minimum' => ['concat(a)', 'The :attribute expression function [concat] requires at least [2] arguments; [1] given.'];
        yield 'unregistered' => ['missing(a)', 'The :attribute expression function [missing] is not supported.'];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('matchingSignatureProvider')]
    public function testAcceptsArgumentsMatchingTheSignature(array $arguments, string $source, mixed $data, bool $associative = false): void
    {
        $functions = new ExpressionFunctions(new ExpressionFunction('check', $arguments, static fn (mixed ...$values): array => $values));

        $this->assertSame([$data], Expression::compile($source, associative: $associative, functions: $functions)->search($data));
    }

    /**
     * Return signatures with an argument each accepts.
     *
     * @return iterable<string, array{0: list<string>, 1: string, 2: mixed, 3?: bool}>
     */
    public static function matchingSignatureProvider(): iterable
    {
        yield 'a number' => [['number'], 'check(@)', 1.5];
        yield 'a union' => [['number|string'], 'check(@)', 'a'];
        yield 'null' => [['null'], 'check(@)', null];
        yield 'any' => [['any'], 'check(@)', true];
        yield 'a typed array' => [['array[number]'], 'check(@)', [1, 2.5]];
        yield 'an empty typed array' => [['array[number]'], 'check(@)', []];
        yield 'a map as an object' => [['object'], 'check(@)', ['a' => 1]];
        yield 'a stdClass as an object' => [['object'], 'check(@)', (object) ['a' => 1]];
        yield 'an empty array as an object in associative mode' => [['object'], 'check(@)', [], true];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('mismatchedSignatureProvider')]
    public function testRejectsArgumentsNotMatchingTheSignature(array $arguments, string $source, mixed $data, string $message): void
    {
        $functions = new ExpressionFunctions(new ExpressionFunction('check', $arguments, static fn (mixed ...$values): null => null));
        $expression = Expression::compile($source, functions: $functions);

        $this->expectException(EvaluationException::class);
        $this->expectExceptionMessage($message);

        $expression->search($data);
    }

    /**
     * Return signatures with an argument each rejects, and the message.
     *
     * @return iterable<string, array{list<string>, string, mixed, string}>
     */
    public static function mismatchedSignatureProvider(): iterable
    {
        yield 'a string for a number' => [['number'], 'check(@)', '1', 'Argument 1 of check() must be of type number; string given.'];
        yield 'a mismatched element' => [['array[number]'], 'check(@)', [1, 'a'], 'Argument 1 of check() must be of type array[number]; array given.'];
        yield 'elements split between typed arrays' => [['array[number]|array[string]'], 'check(@)', [1, 'a'], 'Argument 1 of check() must be of type array[number]|array[string]; array given.'];
        yield 'an empty array for an object' => [['object'], 'check(@)', [], 'Argument 1 of check() must be of type object; array given.'];
        yield 'a mismatched repeated argument' => [['string', 'string...'], 'check(a, b, c)', ['a' => 'x', 'b' => 'y', 'c' => 1], 'Argument 3 of check() must be of type string; number given.'];
        yield 'an expression for a value' => [['number'], 'check(&a)', null, 'Argument 1 of check() must be of type number; expression given.'];
    }

    public function testPassesEveryRepeatedArgument(): void
    {
        $functions = new ExpressionFunctions(new ExpressionFunction('concat', ['string', 'string...'], static fn (string ...$values): string => implode('', $values)));

        $this->assertSame('xyz', Expression::compile('concat(a, b, c)', functions: $functions)->search(['a' => 'x', 'b' => 'y', 'c' => 'z']));
    }

    public function testChecksWhatExpressionReferencesReturn(): void
    {
        $functions = new ExpressionFunctions(new ExpressionFunction(
            'apply',
            ['expression->number', 'array'],
            static fn (Closure $expression, array $values): array => array_map($expression, $values),
        ));
        $expression = Expression::compile('apply(&a, @)', functions: $functions);

        $this->assertSame([1, 2.5], $expression->search([['a' => 1], ['a' => 2.5]]));

        $this->expectException(EvaluationException::class);
        $this->expectExceptionMessage('The expression in argument 1 of apply() must return number; string returned.');

        $expression->search([['a' => 1], ['a' => 'b']]);
    }

    public function testChargesTypedArrayElements(): void
    {
        $functions = new ExpressionFunctions(new ExpressionFunction('total', ['array[number]'], static fn (array $values): int|float => array_sum($values)));
        $expression = Expression::compile('total(@)', functions: $functions);

        $this->assertSame(500_500, $expression->search(range(1, 1_000)));

        $this->expectException(ExpressionBudgetExceededException::class);

        $expression->search(range(1, 1_000), workUnits: 500);
    }

    public function testPassesCallbackExceptionsThrough(): void
    {
        $exception = new RuntimeException('The callback failed.');
        $functions = new ExpressionFunctions(new ExpressionFunction('fail', [], static fn () => throw $exception));
        $thrown = null;

        try {
            Expression::compile('fail()', functions: $functions)->search(null);
        } catch (RuntimeException $thrown) {
        }

        $this->assertSame($exception, $thrown);
    }

    public function testExtremeByFunctionsEvaluateEachKeyOnce(): void
    {
        $calls = 0;
        $functions = new ExpressionFunctions(new ExpressionFunction('counted', ['object'], static function (array|stdClass $item) use (&$calls): int {
            ++$calls;

            return is_array($item) ? $item['k'] : $item->k;
        }));
        $data = [['k' => 3], ['k' => 1], ['k' => 2], ['k' => 5], ['k' => 4]];

        $this->assertSame(['k' => 5], Expression::compile('max_by(@, &counted(@))', functions: $functions)->search($data));
        $this->assertSame(5, $calls);

        $calls = 0;

        $this->assertSame(['k' => 1], Expression::compile('min_by(@, &counted(@))', functions: $functions)->search($data));
        $this->assertSame(5, $calls);
    }
}
