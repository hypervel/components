<?php

declare(strict_types=1);

namespace Hypervel\Tests\Validation;

use Hypervel\Contracts\Validation\ParameterizedRule;
use Hypervel\Contracts\Validation\Rule as RuleContract;
use Hypervel\Support\Fluent;
use Hypervel\Tests\TestCase;
use Hypervel\Validation\NestedRules;
use Hypervel\Validation\Rule;
use Hypervel\Validation\ValidationRuleParser;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function array_merge;

class ValidationRuleParserTest extends TestCase
{
    public function testCustomRuleParsingDoesNotReadOrChangeTheDefaultCache(): void
    {
        $parser = new class([]) extends ValidationRuleParser {
            /**
             * Use the custom rule name for every input.
             */
            protected static function normalizeRule(string $rule): string
            {
                return 'Custom';
            }
        };

        $this->assertSame(['Integer', []], ValidationRuleParser::parse('int'));
        $this->assertSame(['Custom', []], $parser::parse('int'));
        $this->assertSame(['Custom', []], $parser::parse('bool'));
        $this->assertSame(['Boolean', []], ValidationRuleParser::parse('bool'));
    }

    public function testParameterizedRulesAreNotStringified(): void
    {
        $rule = new class implements ParameterizedRule {
            /**
             * Get the rule name followed by its parameters.
             */
            public function toArray(): array
            {
                return ['accepted_if', 'other', 'foo\",bar'];
            }

            /**
             * Reject serialization to verify the structured parsing path.
             */
            public function __toString(): string
            {
                throw new LogicException('This rule must not be stringified.');
            }
        };

        $parser = new ValidationRuleParser([]);

        $this->assertSame(['field' => [$rule]], $parser->explode(['field' => $rule])->rules);
        $this->assertSame(['field' => [$rule]], $parser->explode(['field' => [$rule]])->rules);
        $this->assertSame(['AcceptedIf', ['other', 'foo\",bar']], ValidationRuleParser::parse($rule));
    }

    /**
     * @param non-empty-list<string> $expected
     */
    #[DataProvider('membershipRulesWithAssociativeKeys')]
    public function testMembershipRuleDeclarationsDropAssociativeKeys(ParameterizedRule $rule, array $expected): void
    {
        $this->assertSame($expected, $rule->toArray());
    }

    /**
     * Provide membership rules built from associative arrays.
     *
     * @return iterable<string, array{ParameterizedRule, non-empty-list<string>}>
     */
    public static function membershipRulesWithAssociativeKeys(): iterable
    {
        $values = ['first' => 'alpha', 'second' => 'beta'];

        yield 'in' => [Rule::in($values), ['in', 'alpha', 'beta']];
        yield 'not_in' => [Rule::notIn($values), ['not_in', 'alpha', 'beta']];
        yield 'contains' => [Rule::contains($values), ['contains', 'alpha', 'beta']];
        yield 'doesnt_contain' => [Rule::doesntContain($values), ['doesnt_contain', 'alpha', 'beta']];
        yield 'array_keys' => [Rule::arrayKeys($values), ['array_keys', 'alpha', 'beta']];
    }

    public function testConditionalRulesAreProperlyExpandedAndFiltered(): void
    {
        $isAdmin = true;

        $rules = ValidationRuleParser::filterConditionalRules([
            'name' => Rule::when($isAdmin, ['required', 'min:2']),
            'email' => Rule::unless($isAdmin, ['required', 'min:2']),
            'password' => Rule::when($isAdmin, 'required|min:2'),
            'username' => ['required', Rule::when($isAdmin, ['min:2'])],
            'address' => ['required', Rule::unless($isAdmin, ['min:2'])],
            'city' => ['required', Rule::when(function (Fluent $input) {
                return true;
            }, ['min:2'])],
            'state' => ['required', Rule::when($isAdmin, function (Fluent $input) {
                return 'min:2';
            })],
            'zip' => ['required', Rule::when($isAdmin, function (Fluent $input) {
                return ['min:2'];
            })],
            'when_cb_true' => Rule::when(fn () => true, ['required'], ['nullable']),
            'when_cb_false' => Rule::when(fn () => false, ['required'], ['nullable']),
            'unless_cb_true' => Rule::unless(fn () => true, ['required'], ['nullable']),
            'unless_cb_false' => Rule::unless(fn () => false, ['required'], ['nullable']),
        ]);

        $this->assertEquals([
            'name' => ['required', 'min:2'],
            'email' => [],
            'password' => ['required', 'min:2'],
            'username' => ['required', 'min:2'],
            'address' => ['required'],
            'city' => ['required', 'min:2'],
            'state' => ['required', 'min:2'],
            'zip' => ['required', 'min:2'],
            'when_cb_true' => ['required'],
            'when_cb_false' => ['nullable'],
            'unless_cb_true' => ['nullable'],
            'unless_cb_false' => ['required'],
        ], $rules);
    }

    public function testEmptyRulesArePreserved(): void
    {
        $isAdmin = true;

        $rules = ValidationRuleParser::filterConditionalRules([
            'name' => [],
            'email' => '',
            'password' => Rule::when($isAdmin, 'required|min:2'),
            'gender' => Rule::unless($isAdmin, 'required'),
        ]);

        $this->assertEquals([
            'name' => [],
            'email' => '',
            'password' => ['required', 'min:2'],
            'gender' => [],
        ], $rules);
    }

    public function testEmptyRulesCanBeExploded(): void
    {
        $parser = new ValidationRuleParser(['foo' => 'bar']);

        $this->assertIsObject($parser->explode(['foo' => []]));
    }

    public function testConditionalRulesWithDefault(): void
    {
        $isAdmin = true;

        $rules = ValidationRuleParser::filterConditionalRules([
            'name' => Rule::when($isAdmin, ['required', 'min:2'], ['string', 'max:10']),
            'email' => Rule::unless($isAdmin, ['required', 'min:2'], ['string', 'max:10']),
            'password' => Rule::unless($isAdmin, 'required|min:2', 'string|max:10'),
            'username' => ['required', Rule::when($isAdmin, ['min:2'], ['string', 'max:10'])],
            'address' => ['required', Rule::unless($isAdmin, ['min:2'], ['string', 'max:10'])],
        ]);

        $this->assertEquals([
            'name' => ['required', 'min:2'],
            'email' => ['string', 'max:10'],
            'password' => ['string', 'max:10'],
            'username' => ['required', 'min:2'],
            'address' => ['required', 'string', 'max:10'],
        ], $rules);
    }

    public function testConditionalRulesAcceptNonClosureCallableConditions(): void
    {
        $rules = ValidationRuleParser::filterConditionalRules([
            'name' => Rule::when([$this, 'conditionIsMet'], ['required'], ['nullable']),
            'email' => Rule::unless([$this, 'conditionIsMet'], ['required'], ['nullable']),
        ]);

        $this->assertSame([
            'name' => ['required'],
            'email' => ['nullable'],
        ], $rules);
    }

    #[TestWith(['when', true, 'in:"allowed"'])]
    #[TestWith(['when', false, 'in:"fallback"'])]
    #[TestWith(['unless', true, 'in:"fallback"'])]
    #[TestWith(['unless', false, 'in:"allowed"'])]
    public function testConditionalRulesAcceptStringableRules(string $method, bool $condition, string $expected): void
    {
        $rule = Rule::{$method}($condition, Rule::in(['allowed']), Rule::in(['fallback']));

        $rules = ValidationRuleParser::filterConditionalRules([
            'direct' => $rule,
            'nested' => [$rule],
        ]);

        $this->assertSame($expected, (string) $rules['direct'][0]);
        $this->assertSame($expected, (string) $rules['nested'][0]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testConditionalRuleCallbacksReturnRuleLists(bool $condition): void
    {
        $rule = Rule::when($condition, fn () => 'required|min:2', fn () => 'nullable|max:10');

        $this->assertSame([
            'name' => $condition ? ['required', 'min:2'] : ['nullable', 'max:10'],
        ], ValidationRuleParser::filterConditionalRules(['name' => $rule]));
    }

    public function testRulesHeldByReferenceAreLeftInPlace(): void
    {
        $string = 'required|min:2';
        $list = ['required', Rule::when(true, ['min:2'])];
        $conditional = Rule::when(true, ['required']);
        $rules = ['name' => &$string, 'email' => &$list, 'age' => &$conditional];
        $given = [$string, $list, $conditional];

        (new ValidationRuleParser([]))->explode(ValidationRuleParser::filterConditionalRules($rules));

        $this->assertSame($given, [$string, $list, $conditional]);
    }

    /**
     * Determine if the conditional test rules apply.
     */
    public function conditionIsMet(Fluent $input): bool
    {
        return true;
    }

    public function testEmptyConditionalRulesArePreserved(): void
    {
        $isAdmin = true;

        $rules = ValidationRuleParser::filterConditionalRules([
            'name' => Rule::when($isAdmin, '', ['string', 'max:10']),
            'email' => Rule::unless($isAdmin, ['required', 'min:2']),
            'password' => Rule::unless($isAdmin, 'required|min:2', 'string|max:10'),
        ]);

        $this->assertEquals([
            'name' => [],
            'email' => [],
            'password' => ['string', 'max:10'],
        ], $rules);
    }

    public function testExplodedClosureRulesExposeTheirCallback(): void
    {
        $callback = static function (): void {};

        $exploded = (new ValidationRuleParser([]))->explode(['name' => [$callback]]);

        $this->assertSame($callback, $exploded->rules['name'][0]->callback);
    }

    public function testExplodeFailsParsingSingleRegexRuleContainingPipe(): void
    {
        $data = ['items' => [['type' => 'foo']]];

        $exploded = (new ValidationRuleParser($data))->explode(
            ['items.*.type' => 'regex:/^(foo|bar)$/i']
        );

        $this->assertSame('regex:/^(foo', $exploded->rules['items.0.type'][0]);
        $this->assertSame('bar)$/i', $exploded->rules['items.0.type'][1]);
    }

    public function testExplodeProperlyParsesSingleRegexRuleNotContainingPipe(): void
    {
        $data = ['items' => [['type' => 'foo']]];

        $exploded = (new ValidationRuleParser($data))->explode(
            ['items.*.type' => 'regex:/^[\d\-]*$/|max:20']
        );

        $this->assertSame('regex:/^[\d\-]*$/', $exploded->rules['items.0.type'][0]);
        $this->assertSame('max:20', $exploded->rules['items.0.type'][1]);
    }

    public function testExplodeProperlyParsesRegexWithArrayOfRules(): void
    {
        $data = ['items' => [['type' => 'foo']]];

        $exploded = (new ValidationRuleParser($data))->explode(
            ['items.*.type' => ['in:foo', 'regex:/^(foo|bar)$/i']]
        );

        $this->assertSame('in:foo', $exploded->rules['items.0.type'][0]);
        $this->assertSame('regex:/^(foo|bar)$/i', $exploded->rules['items.0.type'][1]);
    }

    public function testExplodeProperlyParsesRegexThatDoesNotContainPipe(): void
    {
        $data = ['items' => [['type' => 'foo']]];

        $exploded = (new ValidationRuleParser($data))->explode(
            ['items.*.type' => 'in:foo|regex:/^(bar)$/i']
        );

        $this->assertSame('in:foo', $exploded->rules['items.0.type'][0]);
        $this->assertSame('regex:/^(bar)$/i', $exploded->rules['items.0.type'][1]);
    }

    public function testExplodeFailsParsingRegexWithOtherRulesInSingleString(): void
    {
        $data = ['items' => [['type' => 'foo']]];

        $exploded = (new ValidationRuleParser($data))->explode(
            ['items.*.type' => 'in:foo|regex:/^(foo|bar)$/i']
        );

        $this->assertSame('in:foo', $exploded->rules['items.0.type'][0]);
        $this->assertSame('regex:/^(foo', $exploded->rules['items.0.type'][1]);
        $this->assertSame('bar)$/i', $exploded->rules['items.0.type'][2]);
    }

    public function testExplodeGeneratesNestedRules(): void
    {
        $parser = (new ValidationRuleParser([
            'users' => [
                ['name' => 'Taylor Otwell', 'email' => 'taylor@laravel.com'],
            ],
        ]));

        $results = $parser->explode([
            'users.*.name' => Rule::forEach(function ($value, $attribute, $data, $context) {
                $this->assertSame('Taylor Otwell', $value);
                $this->assertSame('users.0.name', $attribute);
                $this->assertSame('Taylor Otwell', $data['users.0.name']);
                $this->assertEquals(['name' => 'Taylor Otwell', 'email' => 'taylor@laravel.com'], $context);

                return [Rule::requiredIf(true)];
            }),
        ]);

        $this->assertEquals(['users.0.name' => ['required']], $results->rules);
        $this->assertEquals(['users.*.name' => ['users.0.name']], $results->implicitAttributes);
    }

    public function testExplodeGeneratesNestedRulesForNonNestedData(): void
    {
        $parser = (new ValidationRuleParser([
            'name' => 'Taylor Otwell',
            'email' => 'taylor@laravel.com',
        ]));

        $results = $parser->explode([
            'name' => Rule::forEach(function (string $value, string $attribute, array $data, array $context): string {
                $this->assertSame('Taylor Otwell', $value);
                $this->assertSame('name', $attribute);
                $this->assertEquals(['name' => 'Taylor Otwell', 'email' => 'taylor@laravel.com'], $data);
                $this->assertEquals(['name' => 'Taylor Otwell', 'email' => 'taylor@laravel.com'], $context);

                return 'required';
            }),
        ]);

        $this->assertEquals(['name' => ['required']], $results->rules);
        $this->assertSame([], $results->implicitAttributes);

        $parser = new ValidationRuleParser(['user' => ['tags' => ['a', 'b']]]);
        $results = $parser->explode([
            'user.tags' => Rule::forEach(function (mixed $value, string $attribute, array $data, array $context): string {
                $this->assertSame(['a', 'b'], $value);
                $this->assertSame('user.tags', $attribute);
                $this->assertSame(['user.tags.0' => 'a', 'user.tags.1' => 'b'], $data);
                $this->assertSame(['user' => ['tags' => ['a', 'b']]], $context);

                return 'array';
            }),
        ]);

        $this->assertSame(['user.tags' => ['array']], $results->rules);
        $this->assertSame([], $results->implicitAttributes);
    }

    public function testExplodeHandlesForwardSlashesInWildcardRule(): void
    {
        $parser = (new ValidationRuleParser([
            'redirects' => [
                'directory/subdirectory/file' => [
                    'directory/subdirectory/redirectedfile',
                ],
            ],
        ]));

        $results = $parser->explode([
            'redirects.directory/subdirectory/file.*' => 'string',
        ]);

        $this->assertEquals([
            'redirects.directory/subdirectory/file.0' => ['string'],
        ], $results->rules);
        $this->assertEquals([
            'redirects.directory/subdirectory/file.*' => ['redirects.directory/subdirectory/file.0'],
        ], $results->implicitAttributes);
    }

    public function testExplodeHandlesArraysOfNestedRules(): void
    {
        $parser = (new ValidationRuleParser([
            'users' => [
                ['name' => 'Taylor Otwell'],
                ['name' => 'Abigail Otwell'],
            ],
        ]));

        $results = $parser->explode([
            'users.*.name' => Rule::forEach(function ($value, $attribute, $data) {
                $this->assertEquals([
                    'users.0.name' => 'Taylor Otwell',
                    'users.1.name' => 'Abigail Otwell',
                ], $data);

                return [
                    Rule::requiredIf(true),
                    $value === 'Taylor Otwell'
                        ? Rule::in('taylor')
                        : Rule::in('abigail'),
                ];
            }),
        ]);

        $this->assertEquals([
            'users.0.name' => ['required', 'in:"taylor"'],
            'users.1.name' => ['required', 'in:"abigail"'],
        ], $results->rules);

        $this->assertEquals([
            'users.*.name' => [
                'users.0.name',
                'users.1.name',
            ],
        ], $results->implicitAttributes);
    }

    public function testExplodeHandlesRecursivelyNestedRules(): void
    {
        $parser = (new ValidationRuleParser([
            'users' => [['name' => 'Taylor Otwell']],
        ]));

        $results = $parser->explode([
            'users.*.name' => Rule::forEach(function (string $value, string $attribute, array $data): NestedRules {
                $this->assertSame('Taylor Otwell', $value);
                $this->assertSame('users.0.name', $attribute);
                $this->assertEquals(['users.0.name' => 'Taylor Otwell'], $data);

                return Rule::forEach(function (mixed $value, string $attribute, array $data): NestedRules {
                    $this->assertSame('Taylor Otwell', $value);
                    $this->assertSame('users.0.name', $attribute);
                    $this->assertEquals(['users.0.name' => 'Taylor Otwell'], $data);

                    return Rule::forEach(function (mixed $value, string $attribute, array $data): array {
                        $this->assertSame('Taylor Otwell', $value);
                        $this->assertSame('users.0.name', $attribute);
                        $this->assertEquals(['users.0.name' => 'Taylor Otwell'], $data);

                        return [Rule::requiredIf(true)];
                    });
                });
            }),
        ]);

        $this->assertEquals(['users.0.name' => ['required']], $results->rules);
        $this->assertEquals(['users.*.name' => ['users.0.name']], $results->implicitAttributes);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCompiledRulesAcceptNumericAttributes(bool $mixed): void
    {
        $parser = new ValidationRuleParser([['name' => 'Taylor'], ['name' => 'Abigail']]);
        $rule = Rule::forEach(static fn (): array => ['array']);

        $results = $parser->explode(['*' => $mixed ? ['nullable', $rule] : $rule]);

        $expectedRules = $mixed ? ['nullable', 'array'] : ['array'];

        $this->assertSame([$expectedRules, $expectedRules], $results->rules);
        $this->assertSame(['*' => $mixed ? ['0', '0', '1', '1'] : ['0', '1']], $results->implicitAttributes);
        $this->assertSame(
            [array_merge($expectedRules, ['required']), $expectedRules],
            $parser->mergeRules($results->rules, [0 => ['required']]),
        );
    }

    public function testWildcardExpansionAcceptsDirectObjectsAndPipeSeparatedStrings(): void
    {
        $parser = new class(['items' => ['ab']]) extends ValidationRuleParser {
            /**
             * Expand the supplied rules for the items in this request.
             */
            public function expand(array|object|string $rules): array
            {
                return $this->explodeWildcardRules([], 'items.*', $rules);
            }
        };
        $rule = Rule::forEach(static fn () => ['max:4']);

        $this->assertSame(['items.0' => ['max:4']], $parser->expand($rule));
        $this->assertSame(
            ['items.0' => ['required', 'string', 'max:4', 'regex:/ab|cd/']],
            $parser->expand(['required|string', $rule, ['regex:/ab|cd/']]),
        );
    }

    public function testExplodeHandlesSegmentingNestedRules(): void
    {
        $parser = (new ValidationRuleParser([
            'items' => [
                ['discounts' => [['id' => 1], ['id' => 2]]],
                ['discounts' => [['id' => 1], ['id' => 2]]],
            ],
        ]));

        $rules = [
            'items.*' => Rule::forEach(function () {
                return ['discounts.*.id' => 'distinct'];
            }),
        ];

        $results = $parser->explode($rules);

        $this->assertEquals([
            'items.0.discounts.0.id' => ['distinct'],
            'items.0.discounts.1.id' => ['distinct'],
            'items.1.discounts.0.id' => ['distinct'],
            'items.1.discounts.1.id' => ['distinct'],
        ], $results->rules);

        $this->assertSame([
            'items.1.discounts.*.id' => [
                'items.1.discounts.0.id',
                'items.1.discounts.1.id',
            ],
            'items.0.discounts.*.id' => [
                'items.0.discounts.0.id',
                'items.0.discounts.1.id',
            ],
            'items.*' => [
                'items.0',
                'items.1',
            ],
        ], $results->implicitAttributes);
    }

    public function testExplodeHandlesStringDateRule(): void
    {
        $parser = (new ValidationRuleParser([
            'date' => '2021-01-01',
        ]));

        $rules = [
            'date' => 'date|date_format:Y-m-d',
        ];

        $results = $parser->explode($rules);

        $this->assertEquals([
            'date' => [
                'date',
                'date_format:Y-m-d',
            ],
        ], $results->rules);
    }

    public function testExplodeHandlesDateRule(): void
    {
        $parser = (new ValidationRuleParser([
            'date' => '2021-01-01',
        ]));

        $rules = [
            'date' => Rule::date(),
        ];

        $results = $parser->explode($rules);

        $this->assertEquals([
            'date' => [
                'date',
            ],
        ], $results->rules);
    }

    public function testExplodeHandlesDateRuleWithAdditionalRules(): void
    {
        $parser = (new ValidationRuleParser([
            'date' => '2021-01-01',
        ]));

        $rules = [
            'date' => Rule::date()->after('today'),
        ];

        $results = $parser->explode($rules);

        $this->assertEquals([
            'date' => [
                'date',
                'after:"today"',
            ],
        ], $results->rules);
    }

    public function testExplodeHandlesNumericStringRule(): void
    {
        $parser = (new ValidationRuleParser([
            'number' => 42,
        ]));

        $rules = [
            'number' => 'numeric|max:100',
        ];

        $results = $parser->explode($rules);

        $this->assertEquals([
            'number' => [
                'numeric',
                'max:100',
            ],
        ], $results->rules);
    }

    public function testExplodeHandlesNumericRule(): void
    {
        $parser = (new ValidationRuleParser([
            'number' => 42,
        ]));

        $rules = [
            'number' => Rule::numeric(),
        ];

        $results = $parser->explode($rules);

        $this->assertEquals([
            'number' => [
                'numeric',
            ],
        ], $results->rules);
    }

    public function testExplodeHandlesNumericRuleWithAdditionalRules(): void
    {
        $parser = (new ValidationRuleParser([
            'number' => 42,
        ]));

        $rules = [
            'number' => Rule::numeric()->max(100),
        ];

        $results = $parser->explode($rules);

        $this->assertEquals([
            'number' => [
                'numeric',
                'max:100',
            ],
        ], $results->rules);
    }

    public function testExplodeHandlesArrayRuleWithAdditionalRules(): void
    {
        $parser = (new ValidationRuleParser([
            'items' => ['foo'],
        ]));

        $rules = [
            'items' => Rule::array()->min(1)->max(5),
        ];

        $results = $parser->explode($rules);

        $this->assertEquals([
            'items' => [
                'array',
                'min:1',
                'max:5',
            ],
        ], $results->rules);
    }

    public function testExplodeHandlesArrayRuleWithAdditionalRulesInAnArray(): void
    {
        $parser = (new ValidationRuleParser([
            'items' => ['key_1' => 'foo'],
        ]));

        $rules = [
            'items' => ['required', Rule::array(['key_1', 'key_2'])->between(1, 2)],
        ];

        $results = $parser->explode($rules);

        $this->assertEquals([
            'items' => [
                'required',
                'array:"key_1","key_2"',
                'between:1,2',
            ],
        ], $results->rules);
    }

    public function testExplodeHandlesListRuleWithAdditionalRules(): void
    {
        $parser = (new ValidationRuleParser([
            'items' => ['foo'],
        ]));

        $rules = [
            'items' => Rule::list()->min(1)->max(5),
        ];

        $results = $parser->explode($rules);

        $this->assertEquals([
            'items' => [
                'list',
                'min:1',
                'max:5',
            ],
        ], $results->rules);
    }

    public function testExplodeHandlesListRuleWithAdditionalRulesInAnArray(): void
    {
        $parser = (new ValidationRuleParser([
            'items' => ['foo', 'bar'],
        ]));

        $rules = [
            'items' => ['required', Rule::list()->between(1, 2)],
        ];

        $results = $parser->explode($rules);

        $this->assertEquals([
            'items' => [
                'required',
                'list',
                'between:1,2',
            ],
        ], $results->rules);
    }

    public function testExplodeHandlesStringRule(): void
    {
        $parser = (new ValidationRuleParser([
            'name' => 'Taylor',
        ]));

        $rules = [
            'name' => Rule::string(),
        ];

        $results = $parser->explode($rules);

        $this->assertEquals([
            'name' => [
                'string',
            ],
        ], $results->rules);
    }

    public function testExplodeHandlesStringRuleWithAdditionalRules(): void
    {
        $parser = (new ValidationRuleParser([
            'name' => 'Taylor',
        ]));

        $rules = [
            'name' => Rule::string()->min(3),
        ];

        $results = $parser->explode($rules);

        $this->assertEquals([
            'name' => [
                'string',
                'min:3',
            ],
        ], $results->rules);
    }

    public function testExplodeHandlesStringRuleWithAdditionalRulesInsideArray(): void
    {
        $parser = (new ValidationRuleParser([
            'name' => 'Taylor',
        ]));

        $rules = [
            'name' => ['required', Rule::string()->min(3)],
        ];

        $results = $parser->explode($rules);

        $this->assertEquals([
            'name' => [
                'required',
                'string',
                'min:3',
            ],
        ], $results->rules);
    }

    public function testExplodeCanonicalizesStringableFluentRules(): void
    {
        $results = (new ValidationRuleParser(['value' => 'allowed']))->explode([
            'value' => [
                Rule::dimensions()->maxWidth(100),
            ],
        ]);

        $this->assertSame([
            'dimensions:max_width=100',
        ], $results->rules['value']);
    }

    #[TestWith(['a,b'])]
    #[TestWith(['a"b'])]
    #[TestWith(['directory\\'])]
    #[TestWith(['a\"b'])]
    public function testLiteralRuleParametersRoundTripThroughCsv(string $value): void
    {
        foreach ([Rule::in([$value]), Rule::notIn([$value]), Rule::contains([$value]), Rule::doesntContain([$value])] as $rule) {
            $this->assertSame([$value], ValidationRuleParser::parse((string) $rule)[1]);
        }
    }

    public function testStringifiedEnumValuesRoundTripThroughCsv(): void
    {
        $this->assertSame(
            ['In', [CsvRuleValue::Literal->value]],
            ValidationRuleParser::parse((string) Rule::enum(CsvRuleValue::class)),
        );
    }

    #[TestWith(['direct'])]
    #[TestWith(['array'])]
    #[TestWith(['wildcard'])]
    public function testCompositeRulesPreserveLiteralPipesDuringExpansion(string $form): void
    {
        $rules = [
            [Rule::date()->format('Y-m-d\|H:i:s'), ['date_format:"Y-m-d\|H:i:s"']],
            [Rule::numeric()->same('other|value'), ['numeric', 'same:"other|value"']],
            [Rule::string()->startsWith('INFO|'), ['string', 'starts_with:"INFO|"']],
        ];

        foreach ($rules as [$rule, $expected]) {
            $parser = new ValidationRuleParser(['items' => [['value' => 'value']]]);
            $attribute = $form === 'wildcard' ? 'items.*.value' : 'items.0.value';
            $result = $parser->explode([$attribute => $form === 'direct' ? $rule : [$rule]]);

            $this->assertSame($expected, $result->rules['items.0.value']);
        }
    }

    public function testCsvParsingDoesNotAlterRegexParameters(): void
    {
        $pattern = '/^[a,b"\\\|]+$/';

        $this->assertSame(['Regex', [$pattern]], ValidationRuleParser::parse('regex:' . $pattern));
        $this->assertSame(['NotRegex', [$pattern]], ValidationRuleParser::parse('not_regex:' . $pattern));
    }

    public function testExplodePreservesDatabaseRuleObjects(): void
    {
        $exists = Rule::exists('users', 'email');
        $unique = Rule::unique('users', 'email');

        $results = (new ValidationRuleParser(['email' => 'user@example.com']))->explode([
            'email' => [$exists, $unique],
        ]);

        $this->assertSame([$exists, $unique], $results->rules['email']);
    }

    public function testIdentifiesRulesReducedToStringsByTheParser(): void
    {
        $contractRule = new class implements RuleContract {
            public function passes(string $attribute, mixed $value): bool
            {
                return true;
            }

            public function message(): string
            {
                return 'Invalid value.';
            }
        };

        $this->assertFalse(ValidationRuleParser::ruleReducesToString(
            Rule::exists('users', 'email'),
        ));
        $this->assertFalse(ValidationRuleParser::ruleReducesToString(
            Rule::unique('users', 'email'),
        ));
        $this->assertTrue(ValidationRuleParser::ruleReducesToString(Rule::date()));
        $this->assertFalse(ValidationRuleParser::ruleReducesToString(
            Rule::forEach(static fn (): array => []),
        ));
        $this->assertFalse(ValidationRuleParser::ruleReducesToString(
            static function (): void {
            },
        ));
        $this->assertFalse(ValidationRuleParser::ruleReducesToString($contractRule));
    }

    public function testExplodeEvaluatesConditionalFluentRuleOnce(): void
    {
        $calls = 0;
        $rule = Rule::requiredIf(function () use (&$calls): bool {
            ++$calls;

            return true;
        });

        $results = (new ValidationRuleParser(['value' => 'present']))->explode([
            'value' => [$rule],
        ]);

        $this->assertSame(['required'], $results->rules['value']);
        $this->assertSame(1, $calls);
    }

    public function testExplodeExpandsWildcardStringRules(): void
    {
        $parser = new ValidationRuleParser([
            'items' => [
                ['name' => 'foo', 'price' => 10],
                ['name' => 'bar', 'price' => 20],
            ],
        ]);

        $results = $parser->explode([
            'items.*.name' => 'required|string',
            'items.*.price' => ['required', 'numeric'],
        ]);

        $this->assertEquals([
            'items.0.name' => ['required', 'string'],
            'items.1.name' => ['required', 'string'],
            'items.0.price' => ['required', 'numeric'],
            'items.1.price' => ['required', 'numeric'],
        ], $results->rules);

        $this->assertEquals([
            'items.*.name' => ['items.0.name', 'items.1.name'],
            'items.*.price' => ['items.0.price', 'items.1.price'],
        ], $results->implicitAttributes);
    }

    #[DataProvider('overlappingWildcardAndExactRuleProvider')]
    public function testExplodePreservesOverlappingWildcardAndExactRulePrecedence(
        array $rules,
        array $expectedRules,
    ): void {
        $results = (new ValidationRuleParser([
            'items' => [
                ['code' => 'A'],
                ['code' => 'B'],
            ],
        ]))->explode($rules);

        $this->assertSame($expectedRules, $results->rules);
        $this->assertSame([
            'items.*.code' => ['items.0.code', 'items.1.code'],
        ], $results->implicitAttributes);
    }

    public static function overlappingWildcardAndExactRuleProvider(): array
    {
        return [
            'wildcard then exact string' => [
                ['items.*.code' => 'string', 'items.0.code' => 'min:1'],
                ['items.0.code' => ['min:1'], 'items.1.code' => ['string']],
            ],
            'wildcard then exact array' => [
                ['items.*.code' => 'string', 'items.0.code' => ['min:1']],
                ['items.0.code' => ['min:1'], 'items.1.code' => ['string']],
            ],
            'exact string then wildcard' => [
                ['items.0.code' => 'min:1', 'items.*.code' => 'string'],
                ['items.0.code' => ['min:1', 'string'], 'items.1.code' => ['string']],
            ],
            'exact array then wildcard' => [
                ['items.0.code' => ['min:1'], 'items.*.code' => 'string'],
                ['items.0.code' => ['min:1', 'string'], 'items.1.code' => ['string']],
            ],
            'empty marker then exact string' => [
                ['items.*.code' => [], 'items.0.code' => 'min:1'],
                ['items.0.code' => ['min:1'], 'items.1.code' => []],
            ],
            'exact string then empty marker' => [
                ['items.0.code' => 'min:1', 'items.*.code' => []],
                ['items.0.code' => ['min:1'], 'items.1.code' => []],
            ],
        ];
    }

    public function testExplodeExpandsDeeplyNestedWildcardStringRules(): void
    {
        $parser = new ValidationRuleParser([
            'orders' => [
                ['items' => [['sku' => 'A'], ['sku' => 'B']]],
                ['items' => [['sku' => 'C']]],
            ],
        ]);

        $results = $parser->explode([
            'orders.*.items.*.sku' => 'required|string',
        ]);

        $this->assertEquals([
            'orders.0.items.0.sku' => ['required', 'string'],
            'orders.0.items.1.sku' => ['required', 'string'],
            'orders.1.items.0.sku' => ['required', 'string'],
        ], $results->rules);

        $this->assertEquals([
            'orders.*.items.*.sku' => [
                'orders.0.items.0.sku',
                'orders.0.items.1.sku',
                'orders.1.items.0.sku',
            ],
        ], $results->implicitAttributes);
    }

    public function testExplodeExpandsWildcardWithStringArrayKeys(): void
    {
        $parser = new ValidationRuleParser([
            'settings' => [
                'theme' => ['color' => 'blue'],
                'layout' => ['color' => 'red'],
            ],
        ]);

        $results = $parser->explode([
            'settings.*.color' => 'required|string',
        ]);

        $this->assertEquals([
            'settings.theme.color' => ['required', 'string'],
            'settings.layout.color' => ['required', 'string'],
        ], $results->rules);

        $this->assertEquals([
            'settings.*.color' => [
                'settings.theme.color',
                'settings.layout.color',
            ],
        ], $results->implicitAttributes);
    }

    #[DataProvider('dateFieldReferenceProvider')]
    public function testDateFieldReferencesAreClassifiedConservatively(mixed $argument, bool $expected): void
    {
        $this->assertSame($expected, ValidationRuleParser::looksLikeDateFieldReference($argument));
    }

    public static function dateFieldReferenceProvider(): array
    {
        return [
            'field' => ['other', true],
            'hyphenated field' => ['target-date', true],
            'digit-leading field' => ['2fa-expiry', true],
            'nested field' => ['items.*.start', true],
            'nested hyphenated field' => ['items.*.start-date', true],
            'leading wildcard' => ['*.end', true],
            'leading numeric wildcard' => ['*.0', true],
            'escaped dot' => ['a\.b', true],
            'multiple escaped dots' => ['a\.b\.c', true],
            'ambiguous timestamp delegates' => ['20250102T120000Z', true],
            'ambiguous identifier delegates' => ['march', true],
            'relative literal' => ['today', false],
            'date literal' => ['2020-01-01', false],
            'compact date literal' => ['20250102', false],
            'unix timestamp literal' => ['1735689600', false],
            'punctuation' => ['!!!', false],
            'non-string' => [123, false],
        ];
    }
}

enum CsvRuleValue: string
{
    case Literal = 'a,"b"\\';
}
