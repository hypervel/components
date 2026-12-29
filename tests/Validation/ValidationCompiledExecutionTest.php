<?php

declare(strict_types=1);

namespace Hypervel\Tests\Validation\ValidationCompiledExecutionTest;

use Closure;
use DateTimeImmutable;
use Hypervel\Contracts\Validation\CompilableRules;
use Hypervel\Contracts\Validation\ImplicitRule;
use Hypervel\Contracts\Validation\ParameterizedRule;
use Hypervel\Contracts\Validation\Rule as RuleContract;
use Hypervel\Http\UploadedFile;
use Hypervel\Tests\TestCase;
use Hypervel\Translation\ArrayLoader;
use Hypervel\Translation\Translator;
use Hypervel\Validation\DatabaseCondition;
use Hypervel\Validation\DatabaseConditionOperator;
use Hypervel\Validation\DatabaseConditions;
use Hypervel\Validation\Factory;
use Hypervel\Validation\PresenceQuery;
use Hypervel\Validation\PresenceVerifierInterface;
use Hypervel\Validation\Rule;
use Hypervel\Validation\Rules\Concerns\FormatsParameters;
use Hypervel\Validation\Rules\Exists;
use Hypervel\Validation\Rules\In;
use Hypervel\Validation\Validator;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use stdClass;
use Stringable;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile as SymfonyUploadedFile;

use function array_keys;
use function count;
use function get_object_vars;
use function reset;
use function str_repeat;

class ValidationCompiledExecutionTest extends TestCase
{
    use VerifiesDoubles;

    public function testBasicPassFail(): void
    {
        $v = $this->makeValidator(['name' => 'John'], ['name' => 'required|string|max:255']);
        $this->assertTrue($v->passes());

        $v = $this->makeValidator(['name' => ''], ['name' => 'required|string']);
        $this->assertFalse($v->passes());
    }

    public function testSparseCompiledRulesAreReindexedBeforeExecution(): void
    {
        $rule = new class implements CompilableRules {
            /**
             * Supply a rule list with nonconsecutive keys.
             */
            public function compile(string $attribute, mixed $value, mixed $data = null, mixed $context = null): stdClass
            {
                return (object) ['rules' => [$attribute => [2 => 'required', 4 => 'integer']], 'implicitAttributes' => []];
            }
        };

        $validator = $this->makeValidator(['id' => 'text'], ['id' => $rule]);
        $this->assertSame(['id' => ['required', 'integer']], $validator->getRules());
        $this->assertFalse($validator->passes());
        $this->assertSame(['id' => ['Integer' => []]], $validator->failed());
    }

    public function testValidatedOutput(): void
    {
        $v = $this->makeValidator(
            ['name' => 'John', 'age' => 30, 'extra' => 'ignored'],
            ['name' => 'required|string', 'age' => 'required|integer'],
        );

        $this->assertSame(['name' => 'John', 'age' => 30], $v->validate());
    }

    public function testDependentChecksAndValidatedLeavesDoNotRenderSharedBuilders(): void
    {
        $rule = new class(['active']) extends In {
            public int $exports = 0;

            /**
             * Count canonical declaration reads.
             */
            public function toArray(): array
            {
                ++$this->exports;

                return parent::toArray();
            }
        };
        $factory = new Factory(new Translator(new ArrayLoader, 'en'));
        $validator = $factory->make([
            'items' => [
                ['type' => 'active', 'detail' => 'first', 'unvalidated' => 'discard'],
                ['type' => 'active', 'detail' => 'second', 'unvalidated' => 'discard'],
            ],
        ], [
            'items' => 'array',
            'items.*' => 'array',
            'items.*.type' => [$rule],
            'items.*.detail' => 'required_if:items.*.type,active',
        ]);

        $this->assertSame(['items' => [
            ['type' => 'active', 'detail' => 'first'],
            ['type' => 'active', 'detail' => 'second'],
        ]], $validator->validate());
        $this->assertSame(1, $rule->exports);
    }

    #[TestWith(['boolean'])]
    #[TestWith(['bool'])]
    public function testDependentChecksUseCapturedBooleanDeclarations(string $name): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $rule = new class($name) implements ParameterizedRule {
                use FormatsParameters;

                public int $exports = 0;

                /**
                 * Set the declared rule name.
                 */
                public function __construct(private string $name)
                {
                }

                /**
                 * Export a Boolean declaration without string transport.
                 */
                public function toArray(): array
                {
                    ++$this->exports;

                    return [$this->name];
                }
            };
            $validator = $this->makeValidator(
                ['flag' => 0],
                ['flag' => [$rule], 'detail' => 'required_if:flag,false'],
                validatorClass: $validatorClass,
            );

            $this->assertFalse($validator->passes());
            $this->assertArrayHasKey('RequiredIf', $validator->failed()['detail']);
            $this->assertSame(1, $rule->exports);
        }
    }

    public function testDependentMetadataReadsCurrentRulesBetweenRuns(): void
    {
        $validator = $this->makeValidator(['flag' => 0], ['flag' => 'boolean']);
        $this->assertTrue($validator->passes());
        $this->assertSame([[false], 0], $validator->parseDependentRuleParameters(['flag', 'false']));
        $validator->setRules(['flag' => 'integer']);

        $this->assertSame([['false'], 0], $validator->parseDependentRuleParameters(['flag', 'false']));
    }

    public function testFailedOutput(): void
    {
        $v = $this->makeValidator(['name' => 123], ['name' => 'required|string']);
        $v->passes();

        $failed = $v->failed();
        $this->assertArrayHasKey('name', $failed);
        $this->assertArrayHasKey('String', $failed['name']);
    }

    public function testErrorMessagesWithReplacements(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $translator->addLines([
            'validation.max.string' => ':attribute must not be greater than :max characters.',
        ], 'en');

        $v = new Validator($translator, ['name' => 'toolong'], ['name' => 'string|max:3']);
        $v->passes();

        $this->assertStringContainsString('3', $v->errors()->first('name'));
    }

    public function testRuntimeDispatchedSizeRulesMatchCompiledAndDelegatedExecution(): void
    {
        $cases = [
            [['value' => '100'], ['value' => 'max:3'], true],
            [['value' => '100'], ['value' => 'numeric|max:3'], false],
            [['value' => PHP_INT_MAX], ['value' => 'integer|size:' . PHP_INT_MAX], true],
            [['value' => PHP_INT_MIN], ['value' => 'integer|between:' . PHP_INT_MIN . ',-1'], true],
            [['value' => PHP_INT_MAX], ['value' => 'integer|max:' . (PHP_INT_MAX - 1)], false],
            [['value' => '2.00'], ['value' => 'max:3|decimal:2'], true],
            [['value' => '2.00'], ['value' => 'string|numeric|max:3'], true],
            [['value' => [1, 2, 3]], ['value' => 'between:2,3'], true],
            [['value' => new File(__FILE__)], ['value' => 'file|min:0|max:1000'], true],
            [['value' => 'abc'], ['value' => 'size:3.0000000000000000001'], false],
        ];

        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            foreach ($cases as [$data, $rules, $expected]) {
                $validator = $this->makeValidator($data, $rules, validatorClass: $validatorClass);

                $this->assertSame($expected, $validator->passes(), $validatorClass . ' failed for ' . reset($rules));
            }
        }
    }

    public function testDateFormatRequiresAnExactRoundTripInCompiledAndDelegatedExecution(): void
    {
        $cases = [
            ['1', 'date_format:m', false],
            ['01', 'date_format:m', true],
            ['24', 'date_format:Y', false],
            ['0024', 'date_format:Y', true],
            ['20250101', 'date_format:Ymd', true],
            [0, 'date_format:U', true],
            ['value', [['date_format', "\0"]], false],
        ];

        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            foreach ($cases as [$value, $rules, $expected]) {
                $validator = $this->makeValidator(
                    ['value' => $value],
                    ['value' => $rules],
                    validatorClass: $validatorClass,
                );

                $this->assertSame($expected, $validator->passes(), $validatorClass . ' failed for ' . (string) $value);
            }
        }
    }

    public function testNonNumericValueWithNumericSiblingUsesItsRuntimeShapeBeforeTypeFailure(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $validator = $this->makeValidator(
                ['value' => 'abc'],
                ['value' => 'min:3|numeric'],
                validatorClass: $validatorClass,
            );

            $this->assertFalse($validator->passes());
            $this->assertArrayNotHasKey('Min', $validator->failed()['value']);
            $this->assertArrayHasKey('Numeric', $validator->failed()['value']);
        }
    }

    public function testNumericComparisonStateDoesNotLeakIntoInlineSizeMessages(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $translator->addLines([
            'validation.max.numeric' => 'numeric max',
            'validation.max.string' => 'string max',
        ], 'en');

        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $validator = new $validatorClass(
                $translator,
                ['field' => '123456', 'other' => 2],
                ['field' => 'string|gt:other|max:5'],
            );

            $this->assertFalse($validator->passes());
            $this->assertSame('string max', $validator->errors()->first('field'));
        }
    }

    #[DataProvider('preciseNumericRules')]
    public function testNumericPrecisionMatchesCompiledAndDelegatedExecution(mixed $value, array $rules, bool $expected, array $other = []): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $validator = $this->makeValidator(['value' => $value, ...$other], ['value' => $rules], validatorClass: $validatorClass);

            $this->assertSame($expected, $validator->passes(), $validatorClass);
        }
    }

    /**
     * Provide numeric inputs and operands whose significant digits must survive conversion.
     */
    public static function preciseNumericRules(): iterable
    {
        $number = 1.234567890123456;

        yield 'fluent maximum' => ['1.23456789012348', [Rule::numeric()->max($number)], false];
        yield 'native maximum' => ['1.23456789012348', ['numeric', ['max', $number]], false];
        yield 'native minimum' => ['1.23456789012347', ['numeric', ['min', $number]], true];
        yield 'native range' => ['1.234567890123456', ['numeric', ['between', $number, $number]], true];
        yield 'native size' => ['1.234567890123456', ['numeric', ['size', $number]], true];
        yield 'native divisor' => ['1.234567890123456', ['numeric', ['multiple_of', $number]], true];
        yield 'float input maximum' => [$number, ['numeric', 'max:1.23456789012347'], true];
        yield 'float input minimum' => [$number, ['numeric', 'min:1.23456789012347'], false];
        yield 'float input range' => [$number, ['numeric', 'between:1.234567890123455,1.234567890123457'], true];
        yield 'float input size' => [$number, ['numeric', 'size:1.234567890123456'], true];
        yield 'float input multiple' => [$number, ['numeric', 'multiple_of:1.234567890123456'], true];
        yield 'largest finite float fits default exponent policy' => [PHP_FLOAT_MAX, ['numeric', 'min:0'], true];
        yield 'smallest positive float fits default exponent policy' => [PHP_FLOAT_MIN * PHP_FLOAT_EPSILON, ['numeric', 'between:0,1'], true];
        yield 'explicit decimal arithmetic' => [0.1 + 0.2, ['numeric', 'multiple_of:0.1'], false];
        yield 'decimal places retained' => [$number, ['decimal:15'], true];
        yield 'decimal places not rounded' => [$number, ['decimal:13'], false];
        yield 'NAN is not an integer' => [NAN, ['integer'], false];
        yield 'vertical tab padded integer cannot pass a size bound' => ["\v999", ['integer', 'max:10'], false];
        yield 'infinite digits rejected' => [INF, ['digits:3'], false];
        yield 'NAN decimal rejected' => [NAN, ['decimal:0'], false];
        yield 'digit input is not trimmed' => ["123\0", ['digits:3'], false];
        yield 'regex input is not trimmed' => [' 123', ['regex:/^\d+$/'], false];
        yield 'fraction rejected by integer pattern' => [1.0000000000000002, ['regex:/^\d+$/'], false];
        yield 'fraction passes not integer pattern' => [1.0000000000000002, ['not_regex:/^\d+$/'], true];
        yield 'numeric text length retained' => [1.2345678901234567, ['max:15'], false];
        yield 'microsecond date format' => [1700000000.123456, ['date_format:U.u'], true];
        yield 'rounded date spelling is not used' => [9.514857900400147, ['date'], false];
        yield 'microsecond date comparison literal' => [1700000000.123457, ['date_format:U.u', ['after', 1700000000.123456]], true];
        yield 'microsecond date comparison field' => [1700000000.123457, ['date_format:U.u', 'after:other'], true, ['other' => 1700000000.123456]];

        foreach (['integer', 'digits:3', 'digits_between:3,3', 'min_digits:3', 'max_digits:3'] as $rule) {
            yield "fraction rejected by {$rule}" => [123.00000000000001, [$rule], false];
            yield "integral float accepted by {$rule}" => [123.0, [$rule], true];
        }

        foreach (['alpha_num', 'alpha_num:ascii', 'alpha_dash', 'alpha_dash:ascii'] as $rule) {
            yield "fraction rejected by {$rule}" => [1.0000000000000002, [$rule], false];
        }

        foreach (['starts_with:1.234567890123456' => true, 'ends_with:456' => true, 'doesnt_start_with:1.234567890123456' => false, 'doesnt_end_with:456' => false] as $rule => $expected) {
            yield "precise {$rule}" => [$number, [$rule], $expected];
        }

        yield 'string membership retains float' => [$number, ['in:1.234567890123456'], true];
        yield 'string membership rejects rounded arithmetic' => [0.1 + 0.2, ['in:0.3'], false];
        yield 'fluent membership distinguishes floats' => [0.1 + 0.2, [Rule::in([0.3])], false];
        yield 'negative fluent membership distinguishes floats' => [0.1 + 0.2, [Rule::notIn([0.3])], true];
        yield 'contains retains float' => [[$number], [Rule::contains([$number])], true];
        yield 'contains distinguishes floats' => [[0.1 + 0.2], [Rule::contains([0.3])], false];
        yield 'doesnt contain distinguishes floats' => [[0.1 + 0.2], [Rule::doesntContain([0.3])], true];

        foreach (['gt' => true, 'gte' => true, 'lt' => false, 'lte' => false] as $rule => $expected) {
            yield "native {$rule} operand" => ['1.23456789012347', ['numeric', [$rule, $number]], $expected];
            yield "float {$rule} fields" => [1.23456789012347, ['numeric', "{$rule}:other"], $expected, ['other' => $number]];
        }
    }

    public function testNumericFailureMessagesPreserveOperandPrecision(): void
    {
        $number = 1.234567890123456;

        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            foreach ([
                [2, ['max', $number], ':max', '1.234567890123456'],
                [0, ['min', $number], ':min', '1.234567890123456'],
                [0, ['size', $number], ':size', '1.234567890123456'],
                [1, ['multiple_of', $number], ':value', '1.234567890123456'],
                [0, ['between', $number, $number], ':min/:max', '1.234567890123456/1.234567890123456'],
                [$number, ['min', 2], ':input', '1.234567890123456'],
            ] as [$value, $rule, $message, $expected]) {
                $validator = new $validatorClass(
                    new Translator(new ArrayLoader, 'en'),
                    ['value' => $value],
                    ['value' => ['numeric', $rule]],
                    ['value.' . $rule[0] => $message],
                );

                $this->assertFalse($validator->passes());
                $this->assertSame($expected, $validator->errors()->first('value'));
            }
        }
    }

    public function testNativeDateFailureParametersRetainPrecision(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $validator = new $validatorClass(
                new Translator(new ArrayLoader, 'en'),
                ['value' => 1700000000.123455],
                ['value' => ['date_format:U.u', ['after', 1700000000.123456]]],
                ['value.after' => 'After :date'],
            );

            $this->assertFalse($validator->passes());
            $this->assertSame('After 1700000000.123456', $validator->errors()->first('value'));
            $this->assertSame(['After' => ['1700000000.123456']], $validator->failed()['value']);
        }
    }

    public function testNativeConditionalFloatLiteralsRetainPrecision(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $validator = $this->makeValidator(
                ['other' => '1.234567890123456'],
                ['value' => [['required_if', 'other', 1.234567890123456]]],
                validatorClass: $validatorClass,
            );

            $this->assertFalse($validator->passes());
            $this->assertArrayHasKey('RequiredIf', $validator->failed()['value']);
        }
    }

    public function testInlineChecksReadChangesMadeByValidationCallbacks(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $validator = $this->makeValidator(['value' => '1e2'], ['value' => 'numeric|min:1|max:200'], validatorClass: $validatorClass);
            $validator->ensureExponentWithinAllowedRangeUsing(static function () use ($validator): bool {
                $validator->setValue('value', 500);

                return true;
            });

            $this->assertFalse($validator->passes());
            $this->assertSame(['Max'], array_keys($validator->failed()['value']));

            $validator = $this->makeValidator(['value' => 'bad'], ['value' => 'integer|numeric'], validatorClass: $validatorClass);
            $validator->addReplacer('integer', static function (string $message) use ($validator): string {
                $validator->setValue('value', 5);

                return $message;
            });

            $this->assertFalse($validator->passes());
            $this->assertSame(['Integer'], array_keys($validator->failed()['value']));
        }
    }

    public function testNumericExponentCallbackReceivesOriginalFloat(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $validator = $this->makeValidator(['value' => 1.25e20], ['value' => 'numeric|max:2e20'], validatorClass: $validatorClass);
            $received = [];
            $validator->ensureExponentWithinAllowedRangeUsing(
                static function (int $scale, string $attribute, float $value) use (&$received): bool {
                    $received[] = [$scale, $attribute, $value];

                    return true;
                },
            );

            $this->assertTrue($validator->passes());
            $this->assertSame([[20, 'value', 1.25e20]], $received);
        }
    }

    public function testNumericSizeChecksEnforceExponentPolicyExactlyOnce(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            foreach ([true, false] as $allowed) {
                $calls = 0;
                $arguments = null;
                $validator = $this->makeValidator(
                    ['value' => '1e2'],
                    ['value' => 'max:200|numeric'],
                    validatorClass: $validatorClass,
                );
                $validator->ensureExponentWithinAllowedRangeUsing(
                    function (int $scale, string $attribute, string $value) use (&$calls, &$arguments, $allowed): bool {
                        ++$calls;
                        $arguments = [$scale, $attribute, $value];

                        return $allowed;
                    },
                );

                $this->assertSame($allowed, $validator->passes());
                $this->assertSame(1, $calls);
                $this->assertSame([2, 'value', '1e2'], $arguments);
            }
        }
    }

    public function testFieldComparisonsEnforceEachOperandsExponentPolicy(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            foreach (['gt', 'gte', 'lt', 'lte'] as $rule) {
                foreach (['value', 'other'] as $attribute) {
                    $data = ['value' => '1e1001', 'other' => '1E-1001'];
                    $validator = $this->makeValidator($data, ['value' => $rule . ':other'], validatorClass: $validatorClass);
                    $seen = [];
                    $validator->ensureExponentWithinAllowedRangeUsing(
                        function (int $scale, string $field, mixed $input) use (&$seen, $attribute): bool {
                            $seen[] = [$field, $input];

                            return $field !== $attribute;
                        },
                    );

                    $this->assertFalse($validator->passes());
                    $this->assertContains([$attribute, $data[$attribute]], $seen);
                }
            }
        }
    }

    public function testRejectedComparisonExponentsRemainPrintableInValidationMessages(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $translator->addLines(['validation.gt.numeric' => ':attribute must be greater than :value.'], 'en');

        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $validator = new $validatorClass($translator, ['value' => 5, 'other' => '1e1001'], ['value' => 'gt:other']);

            $this->assertFalse($validator->passes());
            $this->assertSame('value must be greater than 1e1001.', $validator->messages()->first('value'));
        }
    }

    public function testNumericInputBeyondTheDefaultExponentRangeFailsValidation(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            foreach ([
                [['value' => '1e1001', 'other' => 1], 'gt:other'],
                [['value' => '1e1001', 'other' => 1], 'gte:other'],
                [['value' => '1e-1001', 'other' => 1], 'lt:other'],
                [['value' => '1e-1001', 'other' => 1], 'lte:other'],
                [['value' => 1, 'other' => '1e-1001'], 'gt:other'],
                [['value' => 1, 'other' => '1e-1001'], 'gte:other'],
                [['value' => 1, 'other' => '1e1001'], 'lt:other'],
                [['value' => 1, 'other' => '1e1001'], 'lte:other'],
                [['value' => '1e1001'], 'multiple_of:1'],
                [['value' => '1e-1001'], 'multiple_of:1e-1001'],
                [['value' => "5\x0C"], 'multiple_of:1'],
                [['value' => "\0" . '5'], 'multiple_of:1'],
                [['value' => NAN], 'multiple_of:1'],
            ] as [$data, $rule]) {
                $this->assertFalse($this->makeValidator($data, ['value' => $rule], validatorClass: $validatorClass)->passes());
            }
        }
    }

    public function testNumericArithmeticLimitsTheWrittenLengthOfEitherInput(): void
    {
        $withinLimit = '+' . str_repeat('0', 4094) . '1';
        $oversized = '+' . str_repeat('0', 4095) . '1';

        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $passes = fn (array $data, array $rules): bool => $this->makeValidator($data, ['value' => $rules], validatorClass: $validatorClass)->passes();

            $this->assertTrue($passes(['value' => $oversized], ['numeric']));

            foreach (['size:1', 'min:1', 'max:1', 'between:1,1', 'multiple_of:1', 'gt:lower', 'gte:lower', 'lt:upper', 'lte:upper'] as $rule) {
                $this->assertTrue($passes(['value' => " {$withinLimit} ", 'lower' => 0, 'upper' => 2], ['numeric', $rule]), $rule);
                $this->assertFalse($passes(['value' => " {$oversized} ", 'lower' => 0, 'upper' => 2], ['numeric', $rule]), $rule);
            }

            foreach (['gt' => 2, 'gte' => 1, 'lt' => 0, 'lte' => 1] as $rule => $value) {
                $this->assertTrue($passes(['value' => $value, 'other' => " {$withinLimit} "], ['numeric', $rule . ':other']), $rule);
                $this->assertFalse($passes(['value' => $value, 'other' => " {$oversized} "], ['numeric', $rule . ':other']), $rule);
            }
        }
    }

    public function testMultipleOfHonorsExponentOverridesWithoutRestrictingRuleLiterals(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $validator = $this->makeValidator(['value' => '1e5000'], ['value' => 'multiple_of:1'], validatorClass: $validatorClass);
            $arguments = [];
            $validator->ensureExponentWithinAllowedRangeUsing(function (...$values) use (&$arguments): bool {
                $arguments[] = $values;

                return true;
            });

            $this->assertTrue($validator->passes());
            $this->assertSame([[5000, 'value', '1e5000']], $arguments);
            $this->assertTrue($this->makeValidator(['value' => 0], ['value' => 'multiple_of:1e1001'], validatorClass: $validatorClass)->passes());
        }
    }

    public function testMalformedAndNonFiniteNumericSizesFailWithoutWarnings(): void
    {
        $literalCases = [
            [NAN, 'numeric|max:5'],
            [INF, 'numeric|max:5'],
            [-INF, 'numeric|max:5'],
        ];

        foreach (["\x0C5", "5\x0C"] as $value) {
            foreach (['min:3', 'max:3', 'size:3', 'between:1,5', 'gt:0', 'lt:10', 'gte:0', 'lte:10'] as $rule) {
                $literalCases[] = [$value, 'numeric|' . $rule];
            }
        }

        $fieldCases = [];

        foreach (['gt:other', 'lt:other', 'gte:other', 'lte:other'] as $rule) {
            foreach (["\x0C5", "5\x0C"] as $value) {
                $fieldCases[] = [['value' => $value, 'other' => 5], ['value' => ['numeric', $rule]]];
                $fieldCases[] = [['value' => 5, 'other' => $value], ['value' => ['numeric', $rule]]];
            }
        }

        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            foreach ($literalCases as [$value, $rule]) {
                $this->assertFalse($this->makeValidator(
                    ['value' => $value],
                    ['value' => $rule],
                    validatorClass: $validatorClass,
                )->passes(), $validatorClass . ' accepted ' . $rule);
            }

            foreach ($fieldCases as [$data, $rules]) {
                $this->assertFalse($this->makeValidator(
                    $data,
                    $rules,
                    validatorClass: $validatorClass,
                )->passes(), $validatorClass . ' accepted ' . $rules['value'][1]);
            }
        }
    }

    public function testBailStopsOnFirstFailure(): void
    {
        $v = $this->makeValidator(['name' => 123], ['name' => 'bail|string|max:255']);
        $v->passes();

        $this->assertCount(1, $v->errors()->get('name'));
    }

    public function testBailUsesPlaceholderCleanedAttributeKeys(): void
    {
        $validator = $this->makeValidator(
            ['literal.dot' => []],
            ['literal\.dot' => 'bail|string|integer'],
        );

        $this->assertFalse($validator->passes());
        $this->assertSame(['String'], array_keys($validator->failed()['literal.dot']));
    }

    public function testImplicitFailureStopsUsingPlaceholderCleanedAttributeKeys(): void
    {
        $validator = $this->makeValidator(
            ['literal.dot' => 'no'],
            ['literal\.dot' => 'accepted|integer'],
        );

        $this->assertFalse($validator->passes());
        $this->assertSame(['Accepted'], array_keys($validator->failed()['literal.dot']));
    }

    public function testStopOnFirstFailure(): void
    {
        $v = $this->makeValidator(
            ['a' => 123, 'b' => 456],
            ['a' => 'string', 'b' => 'string'],
        );
        $v->stopOnFirstFailure();
        $v->passes();

        $this->assertTrue($v->errors()->has('a'));
        $this->assertFalse($v->errors()->has('b'));
    }

    #[DataProvider('requiredCases')]
    public function testRequiredMatchesInCompiledAndDelegatedExecution(array $data, string $rules, array $failed): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $validator = $this->makeValidator($data, ['name' => $rules], validatorClass: $validatorClass);

            $this->assertSame($failed === [], $validator->passes(), $validatorClass);
            $this->assertSame($failed, array_keys($validator->failed()['name'] ?? []), $validatorClass);
        }
    }

    public static function requiredCases(): iterable
    {
        yield 'missing' => [[], 'required|string', ['Required']];
        yield 'null' => [['name' => null], 'required|string', ['Required']];
        yield 'blank string' => [['name' => '  '], 'required|string', ['Required']];
        yield 'empty array' => [['name' => []], 'required|array', ['Required']];
        yield 'zero' => [['name' => 0], 'required|integer', []];
        yield 'present value failing a later rule' => [['name' => 5], 'required|string', ['String']];
        yield 'required after a failing rule' => [['name' => ''], 'bail|string|required', ['Required']];
        yield 'null with nullable' => [['name' => null], 'nullable|required|string', ['Required']];
        yield 'missing with sometimes' => [[], 'sometimes|required|string', []];
        yield 'blank string with sometimes' => [['name' => ''], 'required|sometimes|string', ['Required']];
    }

    public function testInlineChecksReadAValueChangedByAnEarlierRule(): void
    {
        $validator = null;
        $validator = $this->makeValidator(['count' => 'five'], ['count' => [
            'string',
            function (string $attribute) use (&$validator): void {
                $validator->setValue($attribute, 5);
            },
            'integer',
        ]]);

        $this->assertTrue($validator->passes());
    }

    public function testNullableWithRequired(): void
    {
        $v = $this->makeValidator(['name' => null], ['name' => 'nullable|required']);
        $this->assertFalse($v->passes());

        $v = $this->makeValidator(['name' => null], ['name' => 'nullable|string']);
        $this->assertTrue($v->passes());
    }

    public function testCustomMessages(): void
    {
        $v = $this->makeValidator(
            ['name' => ''],
            ['name' => 'required'],
            ['name.required' => 'The name field is mandatory.'],
        );
        $v->passes();

        $this->assertSame('The name field is mandatory.', $v->errors()->first('name'));
    }

    public function testCustomAttributeNames(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $translator->addLines(['validation.required' => ':attribute is required.'], 'en');

        $v = new Validator($translator, ['name' => ''], ['name' => 'required']);
        $v->setAttributeNames(['name' => 'Full Name']);
        $v->passes();

        $this->assertSame('Full Name is required.', $v->errors()->first('name'));
    }

    public function testClosureRule(): void
    {
        $v = $this->makeValidator(
            ['code' => 'invalid'],
            ['code' => [function (string $attribute, mixed $value, Closure $fail) {
                if ($value !== 'valid') {
                    $fail('The code is invalid.');
                }
            }]],
        );

        $this->assertFalse($v->passes());
        $this->assertSame('The code is invalid.', $v->errors()->first('code'));
    }

    public function testRuleContractObject(): void
    {
        $rule = new class implements RuleContract {
            public function passes(string $attribute, mixed $value): bool
            {
                return $value === 'valid';
            }

            public function message(): array|string
            {
                return 'The :attribute is invalid.';
            }
        };

        $v = $this->makeValidator(['code' => 'invalid'], ['code' => [$rule]]);
        $this->assertFalse($v->passes());
    }

    public function testImplicitRuleRunsOnAbsentAttribute(): void
    {
        $rule = new class implements RuleContract, ImplicitRule {
            public function passes(string $attribute, mixed $value): bool
            {
                return $value !== null;
            }

            public function message(): array|string
            {
                return 'The :attribute is required.';
            }
        };

        $v = $this->makeValidator([], ['name' => [$rule]]);
        $this->assertFalse($v->passes());
    }

    public function testCustomExtension(): void
    {
        $v = $this->makeValidator(['code' => 'abc'], ['code' => 'custom_check']);
        $v->addExtension('custom_check', function ($attribute, $value) {
            return $value === 'valid';
        });

        $this->assertFalse($v->passes());
    }

    public function testDependentRulesResolveCorrectly(): void
    {
        $v = $this->makeValidator(
            ['password' => 'secret', 'password_confirmation' => 'secret'],
            ['password' => 'confirmed'],
        );
        $this->assertTrue($v->passes());

        $v = $this->makeValidator(
            ['password' => 'secret', 'password_confirmation' => 'different'],
            ['password' => 'confirmed'],
        );
        $this->assertFalse($v->passes());
    }

    public function testExcludeRulesProduceCorrectValidatedOutput(): void
    {
        $v = $this->makeValidator(
            ['type' => 'draft', 'title' => 'My Post', 'publish_date' => '2025-01-01'],
            [
                'type' => 'required|string',
                'title' => 'required|string',
                'publish_date' => 'exclude_if:type,draft|required|date',
            ],
        );

        $validated = $v->validate();
        $this->assertArrayNotHasKey('publish_date', $validated);
        $this->assertArrayHasKey('title', $validated);
    }

    public function testDependentRulesWithWildcardParameters(): void
    {
        $v = $this->makeValidator(
            ['items' => [
                ['start' => '2025-01-01', 'end' => '2025-12-31'],
                ['start' => '2025-06-01', 'end' => '2025-03-01'],
            ]],
            [
                'items.*.start' => 'required|date',
                'items.*.end' => 'required|date|after:items.*.start',
            ],
        );

        $this->assertFalse($v->passes());
        $this->assertTrue($v->errors()->has('items.1.end'));
        $this->assertFalse($v->errors()->has('items.0.end'));
    }

    public function testParameterizedRuleWildcardDateTargetsWorkOnBaseAndDelegatedValidators(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            foreach ([['before', []], ['before_or_equal', ['date_format:Y-m-d']]] as [$name, $prefixRules]) {
                $rule = new class($name) implements ParameterizedRule {
                    use FormatsParameters;

                    public int $exports = 0;

                    /**
                     * Set the date comparison rule name.
                     */
                    public function __construct(private string $name)
                    {
                    }

                    /**
                     * Export a wildcard date comparison declaration.
                     */
                    public function toArray(): array
                    {
                        ++$this->exports;

                        return [$this->name, '*.end'];
                    }
                };

                $validator = $this->makeValidator(
                    [
                        'customer:42' => ['start' => '2026-01-01', 'end' => '2026-01-02'],
                        'customer:99' => ['start' => '2026-01-03', 'end' => '2026-01-02'],
                    ],
                    ['*.start' => [...$prefixRules, $rule]],
                    validatorClass: $validatorClass,
                );

                $this->assertFalse($validator->passes());
                $this->assertFalse($validator->errors()->has('customer:42.start'));
                $this->assertTrue($validator->errors()->has('customer:99.start'));
                $this->assertSame(1, $rule->exports);
            }
        }
    }

    #[DataProvider('literalConditionalRules')]
    public function testConditionalComparisonValuesRemainLiteral(
        string|ParameterizedRule $rule,
        string $literal,
        array $field,
        bool $passesWhenMatching,
    ): void {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            foreach ([$literal, 'different'] as $other) {
                $validator = $this->makeValidator(
                    ['items' => [['other' => $other, ...$field]]],
                    ['items.*.value' => $rule],
                    validatorClass: $validatorClass,
                );

                $this->assertSame($other === $literal ? $passesWhenMatching : ! $passesWhenMatching, $validator->passes());
            }
        }
    }

    /**
     * Provide conditional rules whose comparison values are not field references.
     */
    public static function literalConditionalRules(): iterable
    {
        yield 'accepted if' => ['accepted_if:items.*.other,*', '*', ['value' => false], false];
        yield 'declined if' => ['declined_if:items.*.other,*', '*', ['value' => true], false];
        yield 'missing if' => ['missing_if:items.*.other,*', '*', ['value' => 'present'], false];
        yield 'missing unless' => ['missing_unless:items.*.other,*', '*', ['value' => 'present'], true];
        yield 'present if' => ['present_if:items.*.other,*', '*', [], false];
        yield 'present unless' => ['present_unless:items.*.other,*', '*', [], true];
        yield 'required if' => ['required_if:items.*.other,*', '*', [], false];
        yield 'required unless' => ['required_unless:items.*.other,*', '*', [], true];
        yield 'prohibited if' => ['prohibited_if:items.*.other,*', '*', ['value' => 'present'], false];
        yield 'prohibited unless' => ['prohibited_unless:items.*.other,*', '*', ['value' => 'present'], true];
        yield 'exclude if' => ['exclude_if:items.*.other,*|integer', '*', ['value' => 'invalid'], true];
        yield 'exclude unless' => ['exclude_unless:items.*.other,*|integer', '*', ['value' => 'invalid'], false];
        yield 'builder multiple asterisks' => [Rule::acceptedIf('items.*.other', '**'), '**', ['value' => false], false];
        yield 'builder escaped dot' => [Rule::acceptedIf('items.*.other', 'a\.b'), 'a\.b', ['value' => false], false];
        yield 'builder percent' => [Rule::acceptedIf('items.*.other', '100%'), '100%', ['value' => false], false];
    }

    public function testArrayFormConditionalValuesKeepTheirStringComparisonSemantics(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            foreach ([[true, 'x'], [null, 0]] as [$comparison, $other]) {
                $validator = $this->makeValidator(
                    ['other' => $other, 'value' => false],
                    ['value' => [['accepted_if', 'other', $comparison]]],
                    validatorClass: $validatorClass,
                );

                $this->assertTrue($validator->passes());
            }
        }
    }

    public function testDependentFieldsPreservePercentSigns(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $validator = $this->makeValidator(
                ['items' => ['50%' => ['discount%' => 10]]],
                ['items.*.value' => [Rule::requiredWith('items.*.discount%')]],
                validatorClass: $validatorClass,
            );

            $this->assertFalse($validator->passes());
            $this->assertSame(['items.50%.value' => ['RequiredWith' => ['items.50%.discount%']]], $validator->failed());
        }
    }

    public function testUniqueWhereValuesRemainLiteralWhileIgnoreFieldsResolve(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $verifier = Double::for(PresenceVerifierInterface::class)->strict();
            $verifier->expects('getCount')->with(
                Argument::satisfies(static function (PresenceQuery $query): bool {
                    $actual = get_object_vars($query);
                    $actual['conditions'] = $query->conditions->toArray();
                    return $actual === [
                        'connection' => null,
                        'collection' => 'users',
                        'column' => 'email',
                        'conditions' => [
                            ['scope', '=', '*'],
                            ['path', '=', 'a\.b'],
                            ['discount', '=', '100%'],
                        ],
                        'excludeId' => '42',
                        'idColumn' => 'id',
                    ];
                }),
                'user@example.com',
            )->returns(0);
            $validator = $this->makeValidator(
                ['items' => [['id' => 42, 'email' => 'user@example.com']]],
                ['items.*.email' => [Rule::unique('users', 'email')->ignore('[items.*.id]')
                    ->where('scope', '*')->where('path', 'a\.b')->where('discount', '100%')]],
                validatorClass: $validatorClass,
            );
            $validator->setPresenceVerifier($verifier);

            $this->assertTrue($validator->passes());
        }
    }

    public function testFloatUniqueExclusionsRetainTheirValue(): void
    {
        $identifier = 123.00000000000001;

        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            foreach ([
                Rule::unique('users', 'email')->ignore($identifier),
                ['unique', 'users', 'email', $identifier],
                Rule::unique('users', 'email')->ignore('[identifier]'),
                ['unique', 'users', 'email', '[identifier]'],
            ] as $rule) {
                $verifier = Double::for(PresenceVerifierInterface::class)->strict();
                $verifier->expects('getCount')->with(
                    Argument::satisfies(static fn (PresenceQuery $query): bool => $query->excludeId === '123.00000000000001'),
                    'user@example.com',
                )->returns(0);
                $validator = $this->makeValidator(
                    ['identifier' => $identifier, 'email' => 'user@example.com'],
                    ['email' => [$rule]],
                    validatorClass: $validatorClass,
                );
                $validator->setPresenceVerifier($verifier);

                $this->assertTrue($validator->passes());
            }
        }
    }

    public function testBooleanStrictDelegated(): void
    {
        $v = $this->makeValidator(['flag' => true], ['flag' => 'boolean:strict']);
        $this->assertTrue($v->passes());

        $v = $this->makeValidator(['flag' => 1], ['flag' => 'boolean:strict']);
        $this->assertFalse($v->passes());
    }

    public function testNumericStrictDelegated(): void
    {
        $v = $this->makeValidator(['age' => 30], ['age' => 'numeric:strict']);
        $this->assertTrue($v->passes());

        $v = $this->makeValidator(['age' => '30'], ['age' => 'numeric:strict']);
        $this->assertFalse($v->passes());
    }

    public function testInWithSiblingArrayUsesArrayDiffBranch(): void
    {
        $v = $this->makeValidator(
            ['tags' => ['php', 'js']],
            ['tags' => 'array', 'tags.*' => 'in:php,js,go'],
        );
        $this->assertTrue($v->passes());

        $v = $this->makeValidator(
            ['tags' => ['php', 'python']],
            ['tags' => 'array', 'tags.*' => 'in:php,js,go'],
        );
        $this->assertFalse($v->passes());
    }

    public function testWildcardValidationWithCorrectIndices(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $translator->addLines(['validation.string' => ':attribute must be a string.'], 'en');

        $v = new Validator(
            $translator,
            ['items' => [['name' => 'valid'], ['name' => 123]]],
            ['items.*.name' => 'required|string'],
        );

        $this->assertFalse($v->passes());
        $this->assertTrue($v->errors()->has('items.1.name'));
        $this->assertFalse($v->errors()->has('items.0.name'));
    }

    public function testSubclassWithOverriddenValidateStringIsNotBypassed(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $v = new AlwaysFailStringValidator($translator, ['name' => 'hello'], ['name' => 'string']);

        $this->assertFalse($v->passes());
    }

    public function testSubclassMetaRulesAndStopHookRemainDelegated(): void
    {
        $validator = $this->makeValidator(
            ['name' => 'value'],
            ['name' => 'nullable|bail|sometimes|string'],
            validatorClass: ValidationHookTrackingValidator::class,
        );

        $this->assertTrue($validator->passes());
        $this->assertSame(1, $validator->nullableCalls);
        $this->assertSame(1, $validator->bailCalls);
        $this->assertSame(1, $validator->sometimesCalls);
        $this->assertGreaterThan(0, $validator->optionalCheckCalls);
        $this->assertSame(4, $validator->stopCalls);
    }

    public function testSubclassStopHookCanStopAfterItsFirstFailure(): void
    {
        $validator = $this->makeValidator(
            ['name' => 'invalid'],
            ['name' => 'integer|string'],
            validatorClass: ValidationHookTrackingValidator::class,
        );
        $validator->alwaysStop = true;

        $this->assertFalse($validator->passes());
        $this->assertSame(1, $validator->stopCalls);
        $this->assertSame(['Integer'], array_keys($validator->failed()['name']));
    }

    public function testSubclassOptionalHookControlsAbsentSometimesAttribute(): void
    {
        $validator = $this->makeValidator(
            [],
            ['name' => 'sometimes|required'],
            validatorClass: ValidationHookTrackingValidator::class,
        );
        $validator->forceOptional = true;

        $this->assertFalse($validator->passes());
        $this->assertGreaterThan(0, $validator->optionalCheckCalls);
        $this->assertArrayHasKey('Required', $validator->failed()['name']);
    }

    public function testNonScalarParametersAreNotEvaluatedAfterBailStopsTheAttribute(): void
    {
        $casts = 0;
        $parameter = new class($casts) implements Stringable {
            public function __construct(private int &$casts)
            {
            }

            public function __toString(): string
            {
                ++$this->casts;

                return 'allowed';
            }
        };
        $validator = $this->makeValidator(
            ['value' => 'invalid'],
            ['value' => ['bail', 'integer', ['in', $parameter]]],
        );

        $this->assertFalse($validator->passes());
        $this->assertSame(0, $casts);
        $this->assertSame(['Integer'], array_keys($validator->failed()['value']));
    }

    public function testReachedNonScalarDateFormatParameterIsCastOnce(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $casts = 0;
            $parameter = new class($casts) implements Stringable {
                public function __construct(private int &$casts)
                {
                }

                public function __toString(): string
                {
                    ++$this->casts;

                    return 'Ymd';
                }
            };
            $validator = $this->makeValidator(
                ['value' => '20250101'],
                ['value' => [['date_format', $parameter]]],
                validatorClass: $validatorClass,
            );

            $this->assertTrue($validator->passes(), $validatorClass);
            $this->assertSame(1, $casts, $validatorClass);
        }
    }

    public function testEscapedDotPresenceRulesSkipAfterAnEarlierFailure(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            foreach (['exists:users,email', 'unique:users,email'] as $presenceRule) {
                $calls = 0;
                $presenceVerifier = new class($calls) implements PresenceVerifierInterface {
                    public function __construct(private int &$calls)
                    {
                    }

                    /**
                     * Count matching values in the requested store.
                     */
                    public function getCount(PresenceQuery $query, mixed $value): int
                    {
                        ++$this->calls;

                        return 0;
                    }

                    /**
                     * Count matching distinct values in the requested store.
                     */
                    public function getMultiCount(PresenceQuery $query, array $values): int
                    {
                        ++$this->calls;

                        return 0;
                    }
                };
                $validator = $this->makeValidator(
                    ['items' => [['literal.dot' => 'invalid']]],
                    ['items.*.literal\.dot' => "integer|{$presenceRule}"],
                    validatorClass: $validatorClass,
                );
                $validator->setPresenceVerifier($presenceVerifier);

                $this->assertFalse($validator->passes());
                $this->assertSame(0, $calls);
                $this->assertTrue($validator->errors()->has('items.0.literal.dot'));
            }
        }
    }

    public function testStringablePresenceCandidateIsNotCastWhenAnEarlierRuleFails(): void
    {
        $casts = 0;
        $value = new class($casts) implements Stringable {
            public function __construct(private int &$casts)
            {
            }

            public function __toString(): string
            {
                ++$this->casts;

                return 'user1@example.com';
            }
        };
        $presenceCalls = 0;
        $presenceVerifier = new class($presenceCalls) implements PresenceVerifierInterface {
            public function __construct(private int &$presenceCalls)
            {
            }

            /**
             * Count matching values in the requested store.
             */
            public function getCount(PresenceQuery $query, mixed $value): int
            {
                ++$this->presenceCalls;

                return 1;
            }

            /**
             * Count matching distinct values in the requested store.
             */
            public function getMultiCount(PresenceQuery $query, array $values): int
            {
                ++$this->presenceCalls;

                return 1;
            }
        };
        $validator = $this->makeValidator(
            ['items' => [['email' => $value]]],
            ['items.*.email' => 'array|exists:users,email'],
        );
        $validator->setPresenceVerifier($presenceVerifier);

        $this->assertFalse($validator->passes());
        $this->assertSame(0, $casts);
        $this->assertSame(0, $presenceCalls);
    }

    public function testUnusedCustomExtensionPreservesExclusionBehavior(): void
    {
        $v = $this->makeValidator(
            ['type' => 'section', 'details' => 'test'],
            ['type' => 'required|string', 'details' => 'exclude_unless:type,chapter|required|string'],
        );
        $v->addExtension('my_ext', function () {
            return true;
        });

        $this->assertTrue($v->passes());
        $this->assertArrayNotHasKey('details', $v->validated());
    }

    public function testCustomPresenceVerifierDisablesBatching(): void
    {
        $customVerifier = new class implements PresenceVerifierInterface {
            /**
             * Count matching values in the requested store.
             */
            public function getCount(PresenceQuery $query, mixed $value): int
            {
                return $value === 'exists@example.com' ? 1 : 0;
            }

            /**
             * Count matching distinct values in the requested store.
             */
            public function getMultiCount(PresenceQuery $query, array $values): int
            {
                return 0;
            }
        };

        $v = $this->makeValidator(
            ['items' => [['email' => 'exists@example.com']]],
            ['items.*.email' => 'required|exists:users,email'],
        );
        $v->setPresenceVerifier($customVerifier);

        $this->assertTrue($v->passes());
    }

    #[TestWith([UploadedFile::class, UPLOAD_ERR_INI_SIZE, ''])]
    #[TestWith([SymfonyUploadedFile::class, UPLOAD_ERR_INI_SIZE, ''])]
    #[TestWith([UploadedFile::class, UPLOAD_ERR_PARTIAL, __DIR__ . '/Fixtures/image.png'])]
    #[TestWith([SymfonyUploadedFile::class, UPLOAD_ERR_PARTIAL, __DIR__ . '/Fixtures/image.png'])]
    public function testInvalidUploadedFileProducesUploadedError(string $fileClass, int $error, string $path): void
    {
        $file = new $fileClass(
            path: $path,
            originalName: 'test.jpg',
            mimeType: 'image/jpeg',
            error: $error,
            test: true,
        );

        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            foreach (['required|image', 'max:1000'] as $rules) {
                $v = $this->makeValidator(['file' => $file], ['file' => $rules], validatorClass: $validatorClass);

                $this->assertFalse($v->passes());
                $this->assertSame(['validation.uploaded'], $v->errors()->get('file'));
            }
        }
    }

    public function testExcludeAttributesResetAcrossValidatorReuse(): void
    {
        $v = $this->makeValidator(
            ['type' => 'draft', 'details' => 'some details'],
            ['type' => 'required|string', 'details' => 'exclude_if:type,draft|required|string'],
        );

        $v->passes();
        $this->assertArrayNotHasKey('details', $v->validated());

        // Reuse the same validator with different data
        $v->setData(['type' => 'published', 'details' => 'some details']);
        $v->passes();

        // details should now be INCLUDED (type is no longer draft)
        $this->assertArrayHasKey('details', $v->validated());
    }

    public function testPresenceVerifierRestoredAfterException(): void
    {
        $translator = new Translator(new ArrayLoader, 'en');
        $v = new Validator($translator, ['name' => 'test'], ['name' => 'required|string']);

        $originalVerifier = new class implements PresenceVerifierInterface {
            /**
             * Count matching values in the requested store.
             */
            public function getCount(PresenceQuery $query, mixed $value): int
            {
                return 0;
            }

            /**
             * Count matching distinct values in the requested store.
             */
            public function getMultiCount(PresenceQuery $query, array $values): int
            {
                return 0;
            }
        };

        $v->setPresenceVerifier($originalVerifier);

        // First passes() should work normally
        $this->assertTrue($v->passes());

        // The presence verifier should still be the original after passes()
        $this->assertSame($originalVerifier, $v->getPresenceVerifier());
    }

    public function testRulePlanCacheCannotCollideAcrossValidatorsWithRegexPipes(): void
    {
        $first = $this->makeValidator([], [
            'value' => ['regex:/^foo|bar$/', 'string'],
        ]);
        $second = $this->makeValidator([], [
            'value' => ['regex:/^foo', 'bar$/', 'string'],
        ]);

        $this->assertTrue($first->passes());
        $this->assertTrue($second->passes());

        $compiledPlans = new ReflectionProperty(Validator::class, 'compiledPlans');
        $firstPlan = $compiledPlans->getValue($first)['value'];
        $secondPlan = $compiledPlans->getValue($second)['value'];

        $this->assertNotSame($firstPlan, $secondPlan);
        $this->assertNotCount(count($firstPlan->checks), $secondPlan->checks);
    }

    public function testCachedBuilderPlansPreserveStructuredParametersAfterBuilderMutation(): void
    {
        $compiledPlans = new ReflectionProperty(Validator::class, 'compiledPlans');
        $firstPlan = null;

        foreach (['secret', 'secret', 'different'] as $confirmation) {
            $rule = Rule::confirmed()->customField('repeat,field|value');
            $validator = $this->makeValidator(
                ['value' => 'secret', 'repeat,field|value' => $confirmation],
                ['value' => [$rule]],
            );

            $this->assertSame($confirmation === 'secret', $validator->passes());

            $plan = $compiledPlans->getValue($validator)['value'];
            $firstPlan ??= $plan;
            $this->assertSame($firstPlan, $plan);

            $rule->customField('another_field');
        }
    }

    public function testDatabaseDeclarationsAreCapturedOncePerRunAndCachedByValue(): void
    {
        $rule = new class('users', 'email') extends Exists {
            public int $parameterReads = 0;

            public int $conditionReads = 0;

            public string $status = 'construction';

            /**
             * Export the subclass's canonical query header.
             */
            public function queryParameters(): array
            {
                ++$this->parameterReads;

                return ['users', 'custom_email'];
            }

            /**
             * Export the current declarative condition.
             */
            public function queryConditions(): DatabaseConditions
            {
                ++$this->conditionReads;

                return new DatabaseConditions(new DatabaseCondition('status', DatabaseConditionOperator::Equals, $this->status));
            }
        };
        $validator = $this->makeValidator(
            ['trigger' => 'present', 'emails' => ['user@example.com', 'user@example.com']],
            ['trigger' => 'mutate', 'emails.*' => ['nullable', $rule]],
        );
        $validator->addExtension('mutate', static function () use ($rule): bool {
            $rule->status = 'during validation';

            return true;
        });
        $conditions = [];
        $verifier = Double::for(PresenceVerifierInterface::class)->strict();
        $verifier->expects('getCount')->times(6)->resolves(function (PresenceQuery $query, mixed $value) use (&$conditions): int {
            $this->assertSame('users', $query->collection);
            $this->assertSame('custom_email', $query->column);
            $this->assertSame('user@example.com', $value);
            $conditions[] = $query->conditions->toArray();

            return $query->conditions->all()[0]->value === 'active' ? 1 : 0;
        });
        $validator->setPresenceVerifier($verifier);
        $compiledPlans = new ReflectionProperty(Validator::class, 'compiledPlans');
        $plans = [];

        foreach (['active', 'active', 'inactive'] as $status) {
            $rule->status = $status;
            $this->assertSame($status === 'active', $validator->passes());
            $currentPlans = $compiledPlans->getValue($validator);
            $plans[] = $currentPlans['emails.0'];
            $this->assertSame($currentPlans['emails.0'], $currentPlans['emails.1']);
        }

        $this->assertSame(3, $rule->parameterReads);
        $this->assertSame(3, $rule->conditionReads);
        $this->assertSame([
            [['status', '=', 'active']],
            [['status', '=', 'active']],
            [['status', '=', 'active']],
            [['status', '=', 'active']],
            [['status', '=', 'inactive']],
            [['status', '=', 'inactive']],
        ], $conditions);
        $this->assertSame($plans[0], $plans[1]);
        $this->assertNotSame($plans[0], $plans[2]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testWildcardDeclarationsAreExportedOncePerRunAndDetachedFromReferences(bool $delegated): void
    {
        $rule = new class([]) extends In {
            public int $exports = 0;

            public string $allowed = 'before';

            /**
             * Export a referenced parameter to exercise run-start capture.
             */
            public function toArray(): array
            {
                ++$this->exports;

                return ['in', &$this->allowed];
            }
        };
        $arguments = [
            new Translator(new ArrayLoader, 'en'),
            ['trigger' => 'present', 'values' => ['before', 'before']],
            ['trigger' => 'mutate', 'values.*' => [$rule]],
        ];
        $validator = $delegated ? new class(...$arguments) extends Validator {
            public array $seenRules = [];

            /**
             * Inspect the original rule while executing its captured parameters.
             */
            public function validateIn(string $attribute, mixed $value, mixed $parameters): bool
            {
                $this->seenRules[] = $this->currentRule;

                return parent::validateIn($attribute, $value, $parameters);
            }
        } : new Validator(...$arguments);
        $validator->addExtension('mutate', static function () use ($rule): bool {
            $rule->allowed = 'after';

            return true;
        });

        $this->assertTrue($validator->passes());
        $this->assertSame(1, $rule->exports);
        $this->assertFalse($validator->passes());
        $this->assertSame(2, $rule->exports);
        $this->assertSame(['values.0', 'values.1'], array_keys($validator->failed()));
        $plans = new ReflectionProperty(Validator::class, 'compiledPlans')->getValue($validator);
        $this->assertSame($plans['values.0'], $plans['values.1']);

        if ($delegated) {
            $this->assertSame([$rule, $rule, $rule, $rule], $validator->seenRules);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCustomValidatorsReceiveOriginalDatabaseRules(bool $wildcard): void
    {
        $rule = new Exists('users', 'email');
        $data = $wildcard ? ['items' => [['email' => 'first'], ['email' => 'second']]] : ['email' => 'first'];
        $rules = [$wildcard ? 'items.*.email' : 'email' => $rule];
        $validator = new class(new Translator(new ArrayLoader, 'en'), $data, $rules) extends Validator {
            public array $seenRules = [];

            /**
             * Inspect the caller's rule through the normal extension hook.
             */
            public function validateExists(string $attribute, mixed $value, mixed $parameters): bool
            {
                $this->seenRules[] = $this->currentRule;

                return parent::validateExists($attribute, $value, $parameters);
            }
        };
        $verifier = Double::for(PresenceVerifierInterface::class)->strict();
        $verifier->expects('getCount')->times($wildcard ? 2 : 1)->returns(1);
        $validator->setPresenceVerifier($verifier);

        $this->assertTrue($validator->passes());
        $this->assertSame($wildcard ? [$rule, $rule] : [$rule], $validator->seenRules);
    }

    #[DataProvider('guardedRuleCases')]
    public function testGuardedRuleDomainsMatchInCompiledAndDelegatedExecution(
        string $rule,
        mixed $value,
        bool $expected,
    ): void {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $validator = $this->makeValidator(
                ['value' => $value],
                ['value' => $rule],
                validatorClass: $validatorClass,
            );

            $this->assertSame($expected, $validator->passes(), $validatorClass . ' failed for ' . $rule);
        }
    }

    public static function guardedRuleCases(): iterable
    {
        yield 'ascii accepts string' => ['ascii', 'plain text', true];
        yield 'ascii rejects integer' => ['ascii', 123, false];
        yield 'lowercase accepts string' => ['lowercase', 'lowercase', true];
        yield 'lowercase rejects Stringable' => ['lowercase', new ValidationStringableValue('lowercase'), false];
        yield 'uppercase accepts string' => ['uppercase', 'UPPERCASE', true];
        yield 'uppercase rejects boolean' => ['uppercase', true, false];
        yield 'hex color accepts string' => ['hex_color', '#aabbcc', true];
        yield 'hex color rejects array' => ['hex_color', ['#aabbcc'], false];
        yield 'digits accepts numeric string' => ['digits:3', '123', true];
        yield 'digits accepts integer' => ['digits:3', 123, true];
        yield 'digits rejects float with decimal point' => ['digits:3', 12.3, false];
        yield 'digits rejects null' => ['digits:3', null, false];
        yield 'digits between rejects array' => ['digits_between:1,3', ['123'], false];
        yield 'minimum digits rejects object' => ['min_digits:2', new stdClass, false];
        yield 'maximum digits rejects Stringable' => ['max_digits:2', new ValidationStringableValue('12'), false];
        yield 'starts with accepts integer' => ['starts_with:12', 123, true];
        yield 'starts with accepts float' => ['starts_with:12', 12.3, true];
        yield 'starts with rejects array' => ['starts_with:12', [123], false];
        yield 'ends with rejects boolean' => ['ends_with:1', true, false];
        yield 'does not start with rejects null' => ['doesnt_start_with:12', null, false];
        yield 'does not end with rejects object' => ['doesnt_end_with:3', new stdClass, false];
        yield 'in accepts Stringable' => ['in:active', new ValidationStringableValue('active'), true];
        yield 'in accepts boolean scalar' => ['in:1', true, true];
        yield 'in rejects object' => ['in:active', new stdClass, false];
        yield 'not in accepts object' => ['not_in:active', new stdClass, true];
        yield 'in rejects backed enum value' => ['in:active', MembershipStatus::Active, false];
        yield 'not in accepts backed enum value' => ['not_in:active', MembershipStatus::Active, true];
    }

    public function testJsonRejectsResourcesInCompiledAndDelegatedExecution(): void
    {
        $resource = fopen('php://memory', 'r');

        try {
            foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
                $validator = $this->makeValidator(
                    ['value' => $resource],
                    ['value' => 'json'],
                    validatorClass: $validatorClass,
                );

                $this->assertFalse($validator->passes());
            }
        } finally {
            fclose($resource);
        }
    }

    public function testMembershipRulesMatchInCompiledAndDelegatedExecution(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $this->assertFalse($this->makeValidator(
                ['value' => '0e456'],
                ['value' => 'in:0e123'],
                validatorClass: $validatorClass,
            )->passes());
            $this->assertFalse($this->makeValidator(
                ['value' => '0e456'],
                ['value' => 'not_in:0e123'],
                validatorClass: $validatorClass,
            )->passes());
            $this->assertTrue($this->makeValidator(
                ['value' => 1],
                ['value' => [['in', 1, 2]]],
                validatorClass: $validatorClass,
            )->passes());
            $this->assertFalse($this->makeValidator(
                ['value' => 1],
                ['value' => [['not_in', 1, 2]]],
                validatorClass: $validatorClass,
            )->passes());
            $this->assertFalse($this->makeValidator(
                ['value' => ['blocked']],
                ['value' => 'not_in:blocked'],
                validatorClass: $validatorClass,
            )->passes());
            $this->assertTrue($this->makeValidator(
                ['value' => ['9007199254740993', '2e400']],
                ['value' => 'not_in:9007199254740992,1e400'],
                validatorClass: $validatorClass,
            )->passes());
            $this->assertFalse($this->makeValidator(
                ['value' => ['9007199254740992.0', 'unlisted']],
                ['value' => 'not_in:9007199254740993,1e400'],
                validatorClass: $validatorClass,
            )->passes());

            $in = $this->makeValidator(
                ['value' => 'other'],
                ['value' => [Rule::in([MembershipStatus::Active])]],
                ['value.in' => 'The selected :attribute is invalid. Allowed: :values'],
                $validatorClass,
            );
            $this->assertFalse($in->passes());
            $this->assertSame('The selected value is invalid. Allowed: active', $in->errors()->first('value'));

            $notIn = $this->makeValidator(
                ['value' => 'active'],
                ['value' => [Rule::notIn([MembershipStatus::Active])]],
                ['value.not_in' => 'The selected :attribute is invalid. Not allowed: :values'],
                $validatorClass,
            );
            $this->assertFalse($notIn->passes());
            $this->assertSame('The selected value is invalid. Not allowed: active', $notIn->errors()->first('value'));

            $rawIn = $this->makeValidator(
                ['value' => 3],
                ['value' => [['in', 1, 2]]],
                ['value.in' => 'Allowed: :values'],
                $validatorClass,
            );
            $this->assertFalse($rawIn->passes());
            $this->assertSame('Allowed: 1, 2', $rawIn->errors()->first('value'));

            $rawNotIn = $this->makeValidator(
                ['value' => 1],
                ['value' => [['not_in', 1, 2]]],
                ['value.not_in' => 'Not allowed: :values'],
                $validatorClass,
            );
            $this->assertFalse($rawNotIn->passes());
            $this->assertSame('Not allowed: 1, 2', $rawNotIn->errors()->first('value'));
        }
    }

    #[DataProvider('dateComparisonCases')]
    public function testDateComparisonPolicyMatchesInCompiledAndDelegatedExecution(
        array $data,
        array $rules,
        bool $expected,
    ): void {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $validator = $this->makeValidator($data, $rules, validatorClass: $validatorClass);

            $this->assertSame($expected, $validator->passes(), $validatorClass);
        }
    }

    public static function dateComparisonCases(): iterable
    {
        yield 'before literal' => [
            ['value' => '2025-01-01'],
            ['value' => 'before:2025-01-02'],
            true,
        ];
        yield 'before or equal literal' => [
            ['value' => '2025-01-01'],
            ['value' => 'before_or_equal:2025-01-01'],
            true,
        ];
        yield 'after literal' => [
            ['value' => '2025-01-02'],
            ['value' => 'after:2025-01-01'],
            true,
        ];
        yield 'after or equal literal' => [
            ['value' => '2025-01-01'],
            ['value' => 'after_or_equal:2025-01-01'],
            true,
        ];
        yield 'date equals literal' => [
            ['value' => '2025-01-01'],
            ['value' => 'date_equals:2025-01-01'],
            true,
        ];
        yield 'field reference' => [
            ['value' => '2025-01-02', 'target' => '2025-01-01'],
            ['value' => 'after:target'],
            true,
        ];
        yield 'hyphenated field reference passes in the correct direction' => [
            ['value' => '2025-01-02', 'target-date' => '2025-01-01'],
            ['value' => 'after:target-date'],
            true,
        ];
        yield 'hyphenated field reference fails in the wrong direction' => [
            ['value' => '2025-01-01', 'target-date' => '2025-01-02'],
            ['value' => 'after:target-date'],
            false,
        ];
        yield 'formatted hyphenated field reference passes in the correct direction' => [
            ['value' => '02/01/2025', 'target-date' => '01/01/2025'],
            ['value' => 'date_format:d/m/Y|after:target-date', 'target-date' => 'date_format:d/m/Y'],
            true,
        ];
        yield 'formatted hyphenated field reference fails in the wrong direction' => [
            ['value' => '01/01/2025', 'target-date' => '02/01/2025'],
            ['value' => 'date_format:d/m/Y|after:target-date', 'target-date' => 'date_format:d/m/Y'],
            false,
        ];
        yield 'digit-leading field reference passes in the correct direction' => [
            ['value' => '2025-01-02', '2fa-expiry' => '2025-01-01'],
            ['value' => 'after:2fa-expiry'],
            true,
        ];
        yield 'digit-leading field reference fails in the wrong direction' => [
            ['value' => '2025-01-01', '2fa-expiry' => '2025-01-02'],
            ['value' => 'after:2fa-expiry'],
            false,
        ];
        yield 'nested hyphenated field reference passes in the correct direction' => [
            ['items' => [['start-date' => '2025-01-01', 'end-date' => '2025-01-02']]],
            ['items.*.end-date' => 'after:items.*.start-date'],
            true,
        ];
        yield 'nested hyphenated field reference fails in the wrong direction' => [
            ['items' => [['start-date' => '2025-01-02', 'end-date' => '2025-01-01']]],
            ['items.*.end-date' => 'after:items.*.start-date'],
            false,
        ];
        yield 'absent field passes' => [
            ['value' => '2025-01-02'],
            ['value' => 'after:target'],
            true,
        ];
        yield 'null field passes' => [
            ['value' => '2025-01-02', 'target' => null],
            ['value' => 'after:target'],
            true,
        ];
        yield 'empty field fails' => [
            ['value' => '2025-01-02', 'target' => ''],
            ['value' => 'after:target'],
            false,
        ];
        yield 'invalid field fails' => [
            ['value' => '2025-01-02', 'target' => '!!!'],
            ['value' => 'after:target'],
            false,
        ];
        yield 'array field fails' => [
            ['value' => '2025-01-02', 'target' => []],
            ['value' => 'after:target'],
            false,
        ];
        yield 'formatted array field fails' => [
            ['value' => '2025-01-02', 'target' => []],
            ['value' => 'date_format:Y-m-d|after:target', 'target' => 'date_format:Y-m-d'],
            false,
        ];
        yield 'invalid literal fails' => [
            ['value' => '2025-01-02'],
            ['value' => 'after:!!!'],
            false,
        ];
        yield 'invalid current value fails before absent-field handling' => [
            ['value' => []],
            ['value' => 'after:target'],
            false,
        ];
        yield 'escaped dot field reference' => [
            ['value' => '2025-01-02', 'target.date' => '2025-01-01'],
            ['value' => 'after:target\.date'],
            true,
        ];
        yield 'date equals wildcard field reference' => [
            ['items' => [['start' => '2025-01-01', 'end' => '2025-01-01']]],
            ['items.*.end' => 'date_equals:items.*.start'],
            true,
        ];
        yield 'DateTime value' => [
            ['value' => new DateTimeImmutable('2025-01-01')],
            ['value' => 'before:2025-01-02'],
            true,
        ];
        yield 'epoch field equality' => [
            ['value' => 0, 'target' => 0],
            ['value' => 'date_equals:target'],
            true,
        ];
        yield 'formatted integer values' => [
            ['value' => 20250101],
            ['value' => 'date_format:Ymd|before:20250102'],
            true,
        ];
        yield 'Stringable array-form date format' => [
            ['value' => 20250101],
            ['value' => [['date_format', new ValidationStringableValue('Ymd')], ['before', '20250102']]],
            true,
        ];
        yield 'integer array-form date format' => [
            ['value' => 2025],
            ['value' => [['date_format', 2025], ['date_equals', 2025]]],
            true,
        ];
        yield 'malformed date format on absent attribute remains optional' => [
            [],
            ['value' => [['date_format', new stdClass]]],
            true,
        ];
    }

    public function testDateFieldFailureMessagesDecodeResolvedReferences(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $escapedDot = $this->makeValidator(
                ['value' => '2025-01-01', 'target.date' => '2025-01-02'],
                ['value' => 'after:target\.date'],
                ['value.after' => 'The :attribute must be after :date.'],
                $validatorClass,
            );

            $this->assertFalse($escapedDot->passes());
            $this->assertSame('The value must be after target.date.', $escapedDot->errors()->first('value'));

            $wildcard = $this->makeValidator(
                ['items' => [['start' => '2025-01-01', 'end' => '2025-01-02']]],
                ['items.*.end' => 'date_equals:items.*.start'],
                ['items.*.end.date_equals' => 'The :attribute must equal :date.'],
                $validatorClass,
            );

            $this->assertFalse($wildcard->passes());
            $this->assertSame(
                'The items.0.end must equal items.0.start.',
                $wildcard->errors()->first('items.0.end'),
            );
        }
    }

    public function testIntegerDateFormatRendersInFailureMessage(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $validator = $this->makeValidator(
                ['value' => 'invalid'],
                ['value' => [['date_format', 2025]]],
                ['value.date_format' => 'The :attribute must match :format.'],
                $validatorClass,
            );

            $this->assertFalse($validator->passes());
            $this->assertSame('The value must match 2025.', $validator->errors()->first('value'));
        }
    }

    #[DataProvider('malformedDigitParameterCases')]
    public function testMalformedDigitParametersDelegateWithoutTruncation(string $rule, bool $expected): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            $validator = $this->makeValidator(
                ['value' => '12'],
                ['value' => $rule],
                validatorClass: $validatorClass,
            );

            $this->assertSame($expected, $validator->passes(), $validatorClass . ' failed for ' . $rule);
        }
    }

    public static function malformedDigitParameterCases(): iterable
    {
        yield 'suffix' => ['digits:2abc', false];
        yield 'fraction' => ['digits:2.9', false];
        yield 'decimal integer' => ['digits:2.0', true];
        yield 'non-numeric' => ['digits:abc', false];
    }

    public function testEmailRejectsLeadingWhitespaceAndLineBreaksInCompiledAndDelegatedExecution(): void
    {
        foreach ([Validator::class, DelegatedValidationValidator::class] as $validatorClass) {
            foreach (['email', 'email:rfc'] as $rule) {
                foreach ([' foo@bar.com', "\tfoo@bar.com", "user@example.com\r", "user@example.com\n"] as $value) {
                    $validator = $this->makeValidator(
                        ['value' => $value],
                        ['value' => $rule],
                        validatorClass: $validatorClass,
                    );

                    $this->assertFalse($validator->passes(), $validatorClass . ' failed for ' . $rule);
                }
            }
        }
    }

    public function testShouldStopValidatingStillStopsAfterImplicitFailure(): void
    {
        $v = $this->makeValidator(['name' => ''], ['name' => 'required|string']);
        $v->passes();

        $errors = $v->errors()->get('name');
        $this->assertCount(1, $errors);
        $this->assertTrue($v->errors()->has('name'));
    }

    public function testSometimesWithAbsentAttributeSkipsDelegatedRulesInCompiledPath(): void
    {
        $v = $this->makeValidator(
            ['items' => [['name' => 'valid']]],
            [
                'items.*.name' => 'sometimes|required|string',
                'items.*.code' => 'sometimes|required|string',
            ],
        );

        $this->assertTrue($v->passes());

        $validated = $v->validated();
        $this->assertArrayHasKey('name', $validated['items'][0]);
        $this->assertArrayNotHasKey('code', $validated['items'][0]);
    }

    public function testImplicitAttributeMapInvalidatedAfterSometimes(): void
    {
        $v = $this->makeValidator(
            [
                'items' => [['name' => 'a']],
                'extra' => [['code' => 'x']],
            ],
            ['items.*.name' => 'required|string'],
        );

        $v->sometimes('extra.*.code', 'required|string', fn () => true);

        $this->assertTrue($v->passes());

        $validated = $v->validated();
        $this->assertSame('a', $validated['items'][0]['name']);
        $this->assertSame('x', $validated['extra'][0]['code']);
    }

    /**
     * Create a validator for the requested execution path.
     *
     * @param class-string<Validator> $validatorClass
     */
    private function makeValidator(
        array $data,
        array $rules,
        array $messages = [],
        string $validatorClass = Validator::class,
    ): Validator {
        return new $validatorClass(
            new Translator(new ArrayLoader, 'en'),
            $data,
            $rules,
            $messages,
        );
    }
}

/**
 * Test validator subclass that overrides validateString to always fail.
 *
 * Used to verify that subclass validate*() overrides are not bypassed
 * by inlining — subclasses must use compileAllDelegated().
 */
class AlwaysFailStringValidator extends Validator
{
    public function validateString(string $attribute, mixed $value): bool
    {
        return false;
    }
}

class DelegatedValidationValidator extends Validator
{
}

class ValidationHookTrackingValidator extends Validator
{
    public int $nullableCalls = 0;

    public int $bailCalls = 0;

    public int $sometimesCalls = 0;

    public int $optionalCheckCalls = 0;

    public int $stopCalls = 0;

    public bool $alwaysStop = false;

    public bool $forceOptional = false;

    public function validateNullable(): bool
    {
        ++$this->nullableCalls;

        return true;
    }

    public function validateBail(): bool
    {
        ++$this->bailCalls;

        return true;
    }

    public function validateSometimes(): bool
    {
        ++$this->sometimesCalls;

        return true;
    }

    protected function passesOptionalCheck(string $attribute): bool
    {
        ++$this->optionalCheckCalls;

        return $this->forceOptional || parent::passesOptionalCheck($attribute);
    }

    protected function shouldStopValidating(string $attribute): bool
    {
        ++$this->stopCalls;

        return $this->alwaysStop || parent::shouldStopValidating($attribute);
    }
}

class ValidationStringableValue implements Stringable
{
    public function __construct(private readonly string $value)
    {
    }

    public function __toString(): string
    {
        return $this->value;
    }
}

enum MembershipStatus: string
{
    case Active = 'active';
}
