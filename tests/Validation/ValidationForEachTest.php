<?php

declare(strict_types=1);

namespace Hypervel\Tests\Validation;

use Hypervel\Context\CoroutineContext;
use Hypervel\Tests\TestCase;
use Hypervel\Translation\ArrayLoader;
use Hypervel\Translation\Translator;
use Hypervel\Validation\Rule;
use Hypervel\Validation\Validator;
use RuntimeException;

use function array_keys;

class ValidationForEachTest extends TestCase
{
    public function testForEachCallbacksCanProperlySegmentRules(): void
    {
        $data = [
            'items' => [
                // Contains duplicate ID.
                ['discounts' => [['id' => 1], ['id' => 1], ['id' => 2]]],
                ['discounts' => [['id' => 1], ['id' => 2]]],
            ],
        ];

        $rules = [
            'items.*' => Rule::forEach(function () {
                return ['discounts.*.id' => 'distinct'];
            }),
        ];

        $trans = $this->getArrayTranslator();

        $v = new Validator($trans, $data, $rules);

        $this->assertFalse($v->passes());

        $this->assertEquals([
            'items.0.discounts.0.id' => ['validation.distinct'],
            'items.0.discounts.1.id' => ['validation.distinct'],
        ], $v->getMessageBag()->toArray());
    }

    public function testForEachCallbacksCanBeRecursivelyNested(): void
    {
        $data = [
            'items' => [
                // Contains duplicate ID.
                ['discounts' => [['id' => 1], ['id' => 1], ['id' => 2]]],
                ['discounts' => [['id' => 1], ['id' => 2]]],
            ],
        ];

        $rules = [
            'items.*' => Rule::forEach(function () {
                return [
                    'discounts.*.id' => Rule::forEach(function () {
                        return 'distinct';
                    }),
                ];
            }),
        ];

        $trans = $this->getArrayTranslator();

        $v = new Validator($trans, $data, $rules);

        $this->assertFalse($v->passes());

        $this->assertEquals([
            'items.0.discounts.0.id' => ['validation.distinct'],
            'items.0.discounts.1.id' => ['validation.distinct'],
        ], $v->getMessageBag()->toArray());
    }

    public function testForEachCallbacksCanReturnMultipleValidationRules(): void
    {
        $data = [
            'items' => [
                [
                    'discounts' => [
                        ['id' => 1, 'percent' => 30, 'discount' => 1400],
                        ['id' => 1, 'percent' => -1, 'discount' => 12300],
                        ['id' => 2, 'percent' => 120, 'discount' => 1200],
                    ],
                ],
                [
                    'discounts' => [
                        ['id' => 1, 'percent' => 30, 'discount' => 'invalid'],
                        ['id' => 2, 'percent' => 'invalid', 'discount' => 1250],
                        ['id' => 3, 'percent' => 'invalid', 'discount' => 'invalid'],
                    ],
                ],
            ],
        ];
        $rules = [
            'items.*' => Rule::forEach(function () {
                return [
                    'discounts.*.id' => 'distinct',
                    'discounts.*' => Rule::forEach(function () {
                        return [
                            'id' => 'distinct',
                            'percent' => 'numeric|min:0|max:100',
                            'discount' => 'numeric',
                        ];
                    }),
                ];
            }),
        ];

        $trans = $this->getArrayTranslator();

        $v = new Validator($trans, $data, $rules);

        $this->assertFalse($v->passes());

        $this->assertEquals([
            'items.0.discounts.0.id' => ['validation.distinct'],
            'items.0.discounts.1.id' => ['validation.distinct'],
            'items.0.discounts.1.percent' => ['validation.min.numeric'],
            'items.0.discounts.2.percent' => ['validation.max.numeric'],
            'items.1.discounts.0.discount' => ['validation.numeric'],
            'items.1.discounts.1.percent' => ['validation.numeric'],
            'items.1.discounts.2.percent' => ['validation.numeric'],
            'items.1.discounts.2.discount' => ['validation.numeric'],
        ], $v->getMessageBag()->toArray());
    }

    public function testForEachCallbacksCanReturnArraysOfValidationRules(): void
    {
        $data = [
            'items' => [
                // Contains duplicate ID.
                ['discounts' => [['id' => 1], ['id' => 1], ['id' => 2]]],
                ['discounts' => [['id' => 1], ['id' => 'invalid']]],
            ],
        ];

        $rules = [
            'items.*' => Rule::forEach(function () {
                return ['discounts.*.id' => ['distinct', 'numeric']];
            }),
        ];

        $trans = $this->getArrayTranslator();

        $v = new Validator($trans, $data, $rules);

        $this->assertFalse($v->passes());

        $this->assertEquals([
            'items.0.discounts.0.id' => ['validation.distinct'],
            'items.0.discounts.1.id' => ['validation.distinct'],
            'items.1.discounts.1.id' => ['validation.numeric'],
        ], $v->getMessageBag()->toArray());
    }

    public function testForEachCallbacksCanReturnDifferentRules(): void
    {
        $data = [
            'items' => [
                [
                    'discounts' => [
                        ['id' => 1, 'type' => 'percent', 'discount' => 120],
                        ['id' => 1, 'type' => 'absolute', 'discount' => 100],
                        ['id' => 2, 'type' => 'percent', 'discount' => 50],
                    ],
                ],
                [
                    'discounts' => [
                        ['id' => 2, 'type' => 'percent', 'discount' => 'invalid'],
                        ['id' => 3, 'type' => 'absolute', 'discount' => 2000],
                    ],
                ],
            ],
        ];

        $rules = [
            'items.*' => Rule::forEach(function () {
                return [
                    'discounts.*.id' => 'distinct',
                    'discounts.*.type' => 'in:percent,absolute',
                    'discounts.*' => Rule::forEach(function ($value) {
                        return $value['type'] === 'percent'
                            ? ['discount' => 'numeric|min:0|max:100']
                            : ['discount' => 'numeric'];
                    }),
                ];
            }),
        ];

        $trans = $this->getArrayTranslator();

        $v = new Validator($trans, $data, $rules);

        $this->assertFalse($v->passes());

        $this->assertEquals([
            'items.0.discounts.0.id' => ['validation.distinct'],
            'items.0.discounts.1.id' => ['validation.distinct'],
            'items.0.discounts.0.discount' => ['validation.max.numeric'],
            'items.1.discounts.0.discount' => ['validation.numeric'],
        ], $v->getMessageBag()->toArray());
    }

    public function testForEachCallbacksDoNotBreakRegexRules(): void
    {
        $data = [
            'items' => [
                ['users' => [['type' => 'super'], ['type' => 'invalid']]],
            ],
        ];

        $rules = [
            'items.*' => Rule::forEach(function () {
                return ['users.*.type' => 'regex:/^(super)$/i'];
            }),
        ];

        $trans = $this->getArrayTranslator();

        $v = new Validator($trans, $data, $rules);

        $this->assertFalse($v->passes());

        $this->assertEquals([
            'items.0.users.1.type' => ['validation.regex'],
        ], $v->getMessageBag()->toArray());
    }

    public function testForEachCallbacksCanContainMultipleRegexRules(): void
    {
        $data = [
            'items' => [
                ['users' => [['type' => 'super'], ['type' => 'invalid']]],
            ],
        ];

        $rules = [
            'items.*' => Rule::forEach(function () {
                return ['users.*.type' => [
                    'regex:/^(super)$/i',
                    'notregex:/^(invalid)$/i',
                ]];
            }),
        ];

        $trans = $this->getArrayTranslator();

        $v = new Validator($trans, $data, $rules);

        $this->assertFalse($v->passes());

        $this->assertEquals([
            'items.0.users.1.type' => [
                'validation.regex',
                'validation.notregex',
            ],
        ], $v->getMessageBag()->toArray());
    }

    public function testConditionalRulesCanBeAddedToForEachWithAssociativeArray(): void
    {
        $v = new Validator(
            $this->getArrayTranslator(),
            [
                'foo' => [
                    ['bar' => true],
                    ['bar' => false],
                ],
            ],
            [
                'foo.*' => Rule::forEach(fn (mixed $value, string $attribute) => [
                    'bar' => Rule::when(true, ['accepted'], ['declined']),
                ]),
            ]
        );

        $this->assertEquals([
            'foo.1.bar' => ['validation.accepted'],
        ], $v->getMessageBag()->toArray());
    }

    public function testConditionalRulesCanBeAddedToForEachWithList(): void
    {
        $v = new Validator(
            $this->getArrayTranslator(),
            [
                'foo' => [
                    ['bar' => true],
                    ['bar' => false],
                ],
            ],
            [
                'foo.*.bar' => Rule::forEach(fn (mixed $value, string $attribute) => [
                    Rule::when(true, ['accepted'], ['declined']),
                ]),
            ]
        );

        $this->assertEquals([
            'foo.1.bar' => ['validation.accepted'],
        ], $v->getMessageBag()->toArray());
    }

    public function testConditionalRulesCanBeAddedToForEachWithObject(): void
    {
        $v = new Validator(
            $this->getArrayTranslator(),
            [
                'foo' => [
                    ['bar' => true],
                    ['bar' => false],
                ],
            ],
            [
                'foo.*.bar' => Rule::forEach(
                    fn (mixed $value, string $attribute) => Rule::when(true, ['accepted'], ['declined']),
                ),
            ]
        );

        $this->assertEquals([
            'foo.1.bar' => ['validation.accepted'],
        ], $v->getMessageBag()->toArray());
    }

    public function testForEachWithEmptyAndNullValues(): void
    {
        $data = [
            'items' => [
                ['discounts' => null],
                ['discounts' => []],
                ['discounts' => [null]],
            ],
        ];

        $rules = [
            'items.*' => Rule::forEach(function () {
                return [
                    'discounts' => 'required|array',
                    'discounts.*' => 'required|array',
                ];
            }),
        ];

        $v = new Validator($this->getArrayTranslator(), $data, $rules);
        $this->assertFalse($v->passes());
        $this->assertEquals(
            [
                'items.0.discounts' => ['validation.required'],
                'items.1.discounts' => ['validation.required'],
                'items.2.discounts.0' => ['validation.required'],
            ],
            $v->getMessageBag()->toArray()
        );
    }

    public function testForEachRulesAreAppliedToEmptyKeys(): void
    {
        $v = new Validator(
            $this->getArrayTranslator(),
            ['items' => ['' => ['name' => 'Taylor']]],
            ['items.*' => Rule::forEach(fn (): array => ['name' => 'in:Abigail'])],
        );

        $this->assertFalse($v->passes());
        $this->assertEquals([
            'items..name' => ['validation.in'],
        ], $v->getMessageBag()->toArray());
    }

    public function testForEachLeavesObjectsInTheInputUnchanged(): void
    {
        $listed = (object) ['price' => 2];
        $keyed = (object) ['one' => (object) ['price' => 3]];

        $v = new Validator($this->getArrayTranslator(), [
            'items' => [
                ['options' => [['price' => 1], $listed]],
                ['options' => $keyed],
            ],
        ], ['items.*.options.*.price' => Rule::forEach(fn (): array => ['integer'])]);

        $this->assertSame(['items.0.options.0.price', 'items.0.options.1.price'], array_keys($v->getRules()));
        $this->assertSame(2, $listed->price);
        $this->assertSame(3, $keyed->one->price);
    }

    public function getArrayTranslator()
    {
        return new Translator(
            new ArrayLoader,
            'en'
        );
    }

    public function testForEachCompilesConditionalRulesWithoutInputData(): void
    {
        $rule = Rule::forEach(static fn () => [Rule::when(true, 'required|string')]);

        $this->assertSame(['name' => ['required', 'string']], $rule->compile('name', 'Taylor')->rules);
    }

    public function testAnEarlierExclusionRunsBeforeTheRulesReturnedByForEach(): void
    {
        $validator = new Validator(
            $this->getArrayTranslator(),
            ['items' => ['text']],
            ['items.*' => ['exclude', Rule::forEach(static fn () => ['integer'])]],
        );

        $this->assertSame([], $validator->validated());
    }

    public function testForEachMixedWithNormalRulesInArray(): void
    {
        $v = new Validator(
            $this->getArrayTranslator(),
            ['items' => [['name' => 'Taylor', 'email' => 'taylor@example.com']]],
            ['items.*' => ['nullable', Rule::forEach(function () {
                return ['name' => 'required|string', 'email' => 'required|email'];
            })]],
        );

        $this->assertTrue($v->passes());
    }

    public function testForEachMixedWithNormalRulesInArrayFails(): void
    {
        $v = new Validator(
            $this->getArrayTranslator(),
            ['items' => [['name' => '', 'email' => 'not-email']]],
            ['items.*' => ['nullable', Rule::forEach(function () {
                return ['name' => 'required|string', 'email' => 'required|email'];
            })]],
        );

        $this->assertFalse($v->passes());
    }

    public function testForEachMixedWithArrayFormRule(): void
    {
        $v = new Validator(
            $this->getArrayTranslator(),
            ['items' => [['meta' => ['foo' => 42]]]],
            ['items.*.meta' => [['required_array_keys', 'foo'], Rule::forEach(function () {
                return ['foo' => 'numeric'];
            })]],
        );

        $this->assertTrue($v->passes());
    }

    public function testForEachMixedWithArrayFormRuleFails(): void
    {
        $v = new Validator(
            $this->getArrayTranslator(),
            ['items' => [['meta' => ['bar' => 42]]]],
            ['items.*.meta' => [['required_array_keys', 'foo'], Rule::forEach(function () {
                return ['foo' => 'numeric'];
            })]],
        );

        $this->assertFalse($v->passes());
    }

    // --- Undot cache tests (CoroutineContext) ---

    public function testForEachWithLargeArrayProducesCorrectResults(): void
    {
        $items = [];
        for ($i = 0; $i < 100; ++$i) {
            $items[] = ['name' => 'Item ' . $i];
        }

        $v = new Validator(
            $this->getArrayTranslator(),
            ['items' => $items],
            ['items.*' => Rule::forEach(function () {
                return ['name' => 'required|string'];
            })],
        );

        $this->assertTrue($v->passes());
    }

    public function testForEachWithDifferentDataDoesNotReturnStaleResults(): void
    {
        $v1 = new Validator(
            $this->getArrayTranslator(),
            ['items' => [['name' => 'valid']]],
            ['items.*' => Rule::forEach(function () {
                return ['name' => 'required|string'];
            })],
        );

        $this->assertTrue($v1->passes());

        $v2 = new Validator(
            $this->getArrayTranslator(),
            ['items' => [['name' => 123]]],
            ['items.*' => Rule::forEach(function () {
                return ['name' => 'required|string'];
            })],
        );

        $this->assertFalse($v2->passes());
    }

    public function testForEachCacheCleanedUpAfterValidation(): void
    {
        $v = new Validator(
            $this->getArrayTranslator(),
            ['items' => [['name' => 'test']]],
            ['items.*' => Rule::forEach(function () {
                return ['name' => 'required|string'];
            })],
        );

        $v->passes();

        $this->assertFalse(CoroutineContext::has(Rule::UNDOTTED_DATA_CONTEXT_KEY));
    }

    public function testForEachExceptionCleansUpCacheContext(): void
    {
        try {
            new Validator(
                $this->getArrayTranslator(),
                ['items' => [['name' => 'test']]],
                ['items.*' => Rule::forEach(function () {
                    throw new RuntimeException('compile failed');
                })],
            );

            $this->fail('Expected RuntimeException to be thrown during validator construction.');
        } catch (RuntimeException $e) {
            $this->assertSame('compile failed', $e->getMessage());
            $this->assertFalse(CoroutineContext::has(Rule::UNDOTTED_DATA_CONTEXT_KEY));
        }
    }

    public function testNestedForEachRestoresOuterCache(): void
    {
        $data = [
            'items' => [
                ['discounts' => [['id' => 1], ['id' => 2]]],
                ['discounts' => [['id' => 3], ['id' => 4]]],
            ],
        ];

        $rules = [
            'items.*' => Rule::forEach(function () {
                return [
                    'discounts.*.id' => Rule::forEach(function () {
                        return 'required|integer';
                    }),
                ];
            }),
        ];

        $v = new Validator($this->getArrayTranslator(), $data, $rules);

        $this->assertTrue($v->passes());
        $this->assertFalse(CoroutineContext::has(Rule::UNDOTTED_DATA_CONTEXT_KEY));
    }

    public function testNestedForEachExceptionRestoresPreviousCacheContext(): void
    {
        $previous = [
            'input' => ['existing' => 'flattened'],
            'result' => ['existing' => 'undotted'],
        ];

        CoroutineContext::set(Rule::UNDOTTED_DATA_CONTEXT_KEY, $previous);

        $data = [
            'items' => [
                ['discounts' => [['id' => 1]]],
            ],
        ];

        $rules = [
            'items.*' => Rule::forEach(function () {
                return [
                    'discounts.*.id' => Rule::forEach(function () {
                        throw new RuntimeException('nested compile failed');
                    }),
                ];
            }),
        ];

        try {
            new Validator($this->getArrayTranslator(), $data, $rules);

            $this->fail('Expected RuntimeException to be thrown during validator construction.');
        } catch (RuntimeException $e) {
            $this->assertSame('nested compile failed', $e->getMessage());
            $this->assertTrue(CoroutineContext::has(Rule::UNDOTTED_DATA_CONTEXT_KEY));
            $this->assertSame($previous, CoroutineContext::get(Rule::UNDOTTED_DATA_CONTEXT_KEY));
        }
    }
}
