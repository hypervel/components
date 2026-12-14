<?php

declare(strict_types=1);

namespace Hypervel\Tests\Validation;

use Hypervel\Tests\TestCase;
use Hypervel\Translation\ArrayLoader;
use Hypervel\Translation\Translator;
use Hypervel\Validation\Validator;

use function rand;

class ValidationWildcardExpansionTest extends TestCase
{
    public function testLargeArrayWithSimpleRulesAllPass(): void
    {
        $items = [];
        for ($i = 0; $i < 500; ++$i) {
            $items[] = ['name' => 'Item ' . $i];
        }

        $v = $this->makeValidator(
            ['items' => $items],
            ['items.*.name' => 'required|string'],
        );

        $this->assertTrue($v->passes());
    }

    public function testLargeArrayReportsFailureOnCorrectIndex(): void
    {
        $items = [];
        for ($i = 0; $i < 500; ++$i) {
            $items[] = ['name' => $i === 250 ? 12345 : 'Item ' . $i];
        }

        $v = $this->makeValidator(
            ['items' => $items],
            ['items.*.name' => 'required|string'],
        );

        $this->assertFalse($v->passes());
        $this->assertTrue($v->errors()->has('items.250.name'));
        $this->assertFalse($v->errors()->has('items.249.name'));
        $this->assertFalse($v->errors()->has('items.251.name'));
    }

    public function testEmptyArrayValidatesSuccessfully(): void
    {
        $v = $this->makeValidator(
            ['items' => []],
            ['items.*.name' => 'required|string'],
        );

        $this->assertTrue($v->passes());
    }

    public function testDeeplyNestedWildcards(): void
    {
        $data = [
            'orders' => [
                ['items' => [['sku' => 'A'], ['sku' => 'B']]],
                ['items' => [['sku' => 'C']]],
            ],
        ];

        $v = $this->makeValidator($data, ['orders.*.items.*.sku' => 'required|string']);

        $this->assertTrue($v->passes());
    }

    public function testDeeplyNestedWildcardsReportCorrectPath(): void
    {
        $data = [
            'orders' => [
                ['items' => [['sku' => 'A'], ['sku' => '']]],
                ['items' => [['sku' => 'C']]],
            ],
        ];

        $v = $this->makeValidator($data, ['orders.*.items.*.sku' => 'required|string']);

        $this->assertFalse($v->passes());
        $this->assertTrue($v->errors()->has('orders.0.items.1.sku'));
    }

    public function testMixedStringAndNumericKeys(): void
    {
        $data = [
            'settings' => [
                'theme' => ['color' => 'blue'],
                'layout' => ['color' => 'red'],
            ],
        ];

        $v = $this->makeValidator($data, ['settings.*.color' => 'required|string']);

        $this->assertTrue($v->passes());
    }

    public function testMixedStringAndNumericKeysReportCorrectPath(): void
    {
        $data = [
            'settings' => [
                'theme' => ['color' => 123],
                'layout' => ['color' => 'red'],
            ],
        ];

        $v = $this->makeValidator($data, ['settings.*.color' => 'required|string']);

        $this->assertFalse($v->passes());
        $this->assertTrue($v->errors()->has('settings.theme.color'));
        $this->assertFalse($v->errors()->has('settings.layout.color'));
    }

    public function testPartialSegmentWildcardMatchesChildKeys(): void
    {
        $validator = $this->makeValidator(
            [
                'items' => [
                    'alpha' => ['value' => 'invalid'],
                    'beta' => ['value' => 'ignored'],
                ],
            ],
            ['items.a*.value' => 'integer'],
        );

        $this->assertFalse($validator->passes());
        $this->assertTrue($validator->errors()->has('items.alpha.value'));
        $this->assertFalse($validator->errors()->has('items.beta.value'));
    }

    public function testPartialSegmentWildcardDoesNotMatchOtherChildKeys(): void
    {
        $validator = $this->makeValidator(
            ['items' => ['beta' => ['value' => 'ignored']]],
            ['items.a*.value' => 'integer'],
        );

        $this->assertSame([], $validator->getRulesWithoutPlaceholders());
        $this->assertTrue($validator->passes());
    }

    public function testPartialSegmentWildcardSkipsAbsentParent(): void
    {
        $validator = $this->makeValidator(
            ['other' => 'value'],
            ['items.a*.value' => 'integer'],
        );

        $this->assertSame([], $validator->getRulesWithoutPlaceholders());
        $this->assertTrue($validator->passes());
    }

    public function testBareWildcardEmitsRequiredRuleForMissingNestedLeaf(): void
    {
        $validator = $this->makeValidator(
            ['items' => [[]]],
            ['items.*.value' => 'required'],
        );

        $this->assertArrayHasKey('items.0.value', $validator->getRulesWithoutPlaceholders());
        $this->assertFalse($validator->passes());
        $this->assertTrue($validator->errors()->has('items.0.value'));
    }

    public function testWildcardWithMultipleRuleTypes(): void
    {
        $items = [];
        for ($i = 0; $i < 100; ++$i) {
            $items[] = [
                'name' => 'Item ' . $i,
                'price' => rand(1, 100),
                'code' => 'ABC' . $i,
            ];
        }

        $v = $this->makeValidator(
            ['items' => $items],
            [
                'items.*.name' => 'required|string|max:255',
                'items.*.price' => 'required|numeric|min:0',
                'items.*.code' => 'required|string|alpha_num',
            ],
        );

        $this->assertTrue($v->passes());
    }

    public function testTopLevelWildcard(): void
    {
        $v = $this->makeValidator(
            ['foo', 'bar', 'baz'],
            ['*' => 'required|string'],
        );

        $this->assertTrue($v->passes());
    }

    public function testValidatedOutputIncludesWildcardExpandedAttributes(): void
    {
        $v = $this->makeValidator(
            ['items' => [['name' => 'A'], ['name' => 'B']]],
            ['items.*.name' => 'required|string'],
        );

        $validated = $v->validate();

        $this->assertSame(['items' => [['name' => 'A'], ['name' => 'B']]], $validated);
    }

    private function makeValidator(array $data, array $rules): Validator
    {
        return new Validator(
            new Translator(new ArrayLoader, 'en'),
            $data,
            $rules,
        );
    }
}
