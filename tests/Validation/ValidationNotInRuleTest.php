<?php

declare(strict_types=1);

namespace Hypervel\Tests\Validation;

use Hypervel\Tests\TestCase;
use Hypervel\Tests\Validation\Fixtures\IntegerStatus;
use Hypervel\Tests\Validation\Fixtures\PureEnum;
use Hypervel\Tests\Validation\Fixtures\StringStatus;
use Hypervel\Tests\Validation\Fixtures\Values;
use Hypervel\Translation\ArrayLoader;
use Hypervel\Translation\Translator;
use Hypervel\Validation\Rule;
use Hypervel\Validation\Rules\In;
use Hypervel\Validation\Rules\NotIn;
use Hypervel\Validation\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

use function strtolower;

class ValidationNotInRuleTest extends TestCase
{
    public function testConstructorUsesTheSameInputTypeAsTheInRule(): void
    {
        $inType = (new ReflectionMethod(In::class, '__construct'))->getParameters()[0]->getType();
        $notInType = (new ReflectionMethod(NotIn::class, '__construct'))->getParameters()[0]->getType();

        $this->assertSame((string) $inType, (string) $notInType);
    }

    public function testItCorrectlyFormatsAStringVersionOfTheRule(): void
    {
        $rule = new NotIn(['Laravel', 'Framework', 'PHP']);

        $this->assertSame('not_in:"Laravel","Framework","PHP"', (string) $rule);

        $rule = new NotIn(collect(['Taylor', 'Michael', 'Tim']));

        $this->assertSame('not_in:"Taylor","Michael","Tim"', (string) $rule);

        $rule = Rule::notIn(collect([1, 2, 3, 4]));

        $this->assertSame('not_in:"1","2","3","4"', (string) $rule);

        $rule = Rule::notIn(collect([1, 2, 3, 4]));

        $this->assertSame('not_in:"1","2","3","4"', (string) $rule);

        $rule = Rule::notIn([1, 2, 3, 4]);

        $this->assertSame('not_in:"1","2","3","4"', (string) $rule);

        $rule = Rule::notIn(collect([1, 2, 3, 4]));

        $this->assertSame('not_in:"1","2","3","4"', (string) $rule);

        $rule = Rule::notIn(new Values);

        $this->assertSame('not_in:"1","2","3","4"', (string) $rule);

        $rule = new NotIn(new Values);

        $this->assertSame('not_in:"1","2","3","4"', (string) $rule);

        $rule = Rule::notIn('1', '2', '3', '4');

        $this->assertSame('not_in:"1","2","3","4"', (string) $rule);

        $rule = new NotIn('1', '2', '3', '4');

        $this->assertSame('not_in:"1","2","3","4"', (string) $rule);

        $rule = Rule::notIn([StringStatus::Done]);

        $this->assertSame('not_in:"done"', (string) $rule);

        $rule = Rule::notIn([IntegerStatus::Done]);

        $this->assertSame('not_in:"2"', (string) $rule);

        $rule = Rule::notIn([PureEnum::one]);

        $this->assertSame('not_in:"one"', (string) $rule);
    }

    public function testNotInRuleValidation(): void
    {
        $trans = new Translator(new ArrayLoader, 'en');

        $v = new Validator($trans, ['x' => 'foo'], ['x' => Rule::notIn('bar', 'baz')]);
        $this->assertTrue($v->passes());

        $v = new Validator($trans, ['x' => 'foo'], ['x' => (string) Rule::notIn('bar', 'baz')]);
        $this->assertTrue($v->passes());

        $v = new Validator($trans, ['x' => 'foo'], ['x' => [Rule::notIn('foo', 'bar')]]);
        $this->assertFalse($v->passes());

        $v = new Validator($trans, ['x' => 'foo'], ['x' => ['required', Rule::notIn('bar', 'baz')]]);
        $this->assertTrue($v->passes());

        $number = 1.234567890123456;
        $v = new Validator($trans, ['x' => $number], ['x' => Rule::notIn([$number])]);
        $this->assertFalse($v->passes());
    }

    #[DataProvider('numericallyEqualValuesProvider')]
    public function testNotInRuleRejectsNumericallyEqualValues(array|string $rule, mixed $value): void
    {
        $trans = new Translator(new ArrayLoader, 'en');

        $v = new Validator($trans, ['x' => $value], ['x' => $rule]);

        $this->assertFalse($v->passes());
    }

    /**
     * Provide equivalent numeric spellings and input types.
     */
    public static function numericallyEqualValuesProvider(): array
    {
        return [
            ['not_in:1', '1'],
            ['not_in:1', 1],
            ['not_in:1', 1.0],
            ['not_in:1', true],
            ['not_in:1', '+1'],
            ['not_in:1', '01'],
            ['not_in:1', '1.0'],
            ['not_in:1', '1e0'],
            ['not_in:1', ' 1'],
            ['not_in:1', "1\n"],
            ['integer|not_in:1', '+1'],
            ['numeric|not_in:1', '01'],
            ['numeric|not_in:1', '1.0'],
            ['integer|not_in:0', '-0'],
            ['numeric|not_in:1.5', '1.50'],
            [[Rule::notIn([1, 2])], '+2'],
        ];
    }

    #[DataProvider('differentValuesProvider')]
    public function testNotInRuleAcceptsValuesThatAreNotListed(array|string $rule, mixed $value): void
    {
        $trans = new Translator(new ArrayLoader, 'en');

        $v = new Validator($trans, ['x' => $value], ['x' => $rule]);

        $this->assertTrue($v->passes());
    }

    /**
     * Provide values that remain distinct.
     */
    public static function differentValuesProvider(): array
    {
        return [
            ['not_in:1', '2'],
            ['not_in:1', '11'],
            ['not_in:1', '1a'],
            ['not_in:1', '0x1'],
            ['not_in:1', '1.01'],
            ['not_in:1', ''],
            ['not_in:abc', 'ABC'],
            ['not_in:0', 'abc'],
            ['not_in:0', ''],
            ['not_in:0e1', '0e2-'],
            ['integer|not_in:9007199254740992', '9007199254740993'],
        ];
    }

    public function testNotInRuleRejectsArraysContainingAListedValue(): void
    {
        $trans = new Translator(new ArrayLoader, 'en');

        $v = new Validator($trans, ['x' => ['user', 'admin']], ['x' => 'array|not_in:admin']);
        $this->assertFalse($v->passes());

        $v = new Validator($trans, ['x' => ['admin']], ['x' => 'array|not_in:admin']);
        $this->assertFalse($v->passes());

        $v = new Validator($trans, ['x' => ['admin']], ['x' => 'not_in:admin']);
        $this->assertFalse($v->passes());

        $v = new Validator($trans, ['x' => ['2', '+1']], ['x' => 'array|not_in:1']);
        $this->assertFalse($v->passes());

        $v = new Validator($trans, ['x' => ['user', 'guest']], ['x' => 'array|not_in:admin']);
        $this->assertTrue($v->passes());

        $v = new Validator($trans, ['x' => []], ['x' => 'array|not_in:admin']);
        $this->assertTrue($v->passes());

        $v = new Validator($trans, ['x' => [['admin']]], ['x' => 'array|not_in:admin']);
        $this->assertTrue($v->passes());
    }

    public function testInRuleRemainsStrict(): void
    {
        $trans = new Translator(new ArrayLoader, 'en');

        $v = new Validator($trans, ['x' => '+1'], ['x' => 'in:1']);
        $this->assertFalse($v->passes());

        $v = new Validator($trans, ['x' => '1'], ['x' => 'in:1']);
        $this->assertTrue($v->passes());
    }

    public function testNotInUsesTheSubclassComparisonForArrayElements(): void
    {
        $validator = new class(new Translator(new ArrayLoader, 'en'), ['x' => ['green', 'RED']], ['x' => 'not_in:red,blue']) extends Validator {
            /**
             * Compare the listed colors without regard to case.
             */
            protected function valueMatchesAnyParameter(mixed $value, array $parameters): bool
            {
                return parent::valueMatchesAnyParameter(strtolower($value), $parameters);
            }
        };

        $this->assertTrue($validator->fails());
    }
}
