<?php

declare(strict_types=1);

namespace Hypervel\Tests\Validation;

use Hypervel\Tests\TestCase;
use Hypervel\Translation\ArrayLoader;
use Hypervel\Translation\Translator;
use Hypervel\Validation\Rule;
use Hypervel\Validation\Validator;
use PHPUnit\Framework\Attributes\TestWith;
use stdClass;

use const INF;
use const NAN;

class ValidationInArrayRuleTest extends TestCase
{
    #[TestWith(['0e123456789', '0', false])]
    #[TestWith(['1e0', '1', false])]
    #[TestWith([1, '1', false])]
    #[TestWith(['1', 1, false])]
    #[TestWith([true, 1, false])]
    #[TestWith([null, false, false])]
    #[TestWith([9007199254740993, 9007199254740992, false])]
    #[TestWith([1, 1, true])]
    #[TestWith(['1', '1', true])]
    #[TestWith([0.0, -0.0, true])]
    #[TestWith([INF, INF, true])]
    #[TestWith([INF, -INF, false])]
    #[TestWith([NAN, NAN, false])]
    #[TestWith([[], [], true])]
    public function testInArrayRuleUsesStrictComparison(mixed $value, mixed $otherValue, bool $expectation): void
    {
        $trans = new Translator(new ArrayLoader, 'en');

        $v = new Validator($trans, ['value' => $value, 'other' => [$otherValue]], ['value' => 'in_array:other.*']);

        $this->assertSame($expectation, $v->passes());
    }

    public function testInArrayCachedLookupPreservesObjectIdentityAndInvalidatesOnDataChanges(): void
    {
        $trans = new Translator(new ArrayLoader, 'en');
        $shared = new stdClass;
        $other = new stdClass;

        $validator = new Validator(
            $trans,
            ['values' => [$shared, $other], 'allowed' => [$shared]],
            ['values.*' => 'in_array:allowed.*'],
        );

        $this->assertFalse($validator->passes());
        $this->assertSame(['values.1'], $validator->errors()->keys());

        $validator->setValue('allowed.1', $other);
        $this->assertTrue($validator->validateInArray('values.1', $other, ['allowed.*']));

        $validator->setData(['values' => ['a'], 'allowed' => ['b']]);
        $this->assertFalse($validator->passes());

        $midPassExclusion = new Validator(
            $trans,
            ['values' => ['a', 'b'], 'allowed' => ['a', 'b']],
            [
                'values.0' => 'in_array:allowed.*',
                'allowed' => [Rule::excludeIf(fn (): bool => true)],
                'allowed.1' => 'string',
                'values.1' => 'in_array:allowed.*',
            ],
        );

        $this->assertFalse($midPassExclusion->passes());
        $this->assertSame(['values.1'], $midPassExclusion->errors()->keys());

        $conditional = new Validator($trans, ['allowed' => ['a'], 'target' => 'x'], []);
        $conditional->setRules([
            'target' => [Rule::when(fn (): bool => $conditional->validateInArray('target', 'a', ['allowed.*']), ['required', 'integer'])],
        ]);
        $this->assertSame(['required', 'integer'], $conditional->getRules()['target']);

        $conditional->setData(['allowed' => ['b'], 'target' => 'x']);
        $this->assertSame([], $conditional->getRules()['target'] ?? []);
        $this->assertTrue($conditional->passes());
    }
}
