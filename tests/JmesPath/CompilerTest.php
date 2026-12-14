<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Hypervel\JmesPath\Exceptions\EvaluationException;
use Hypervel\JmesPath\Expression;
use Hypervel\Tests\TestCase;

use function json_decode;

class CompilerTest extends TestCase
{
    public function testFlattenOfANonArrayIsNull(): void
    {
        $expression = Expression::fromAst('', [
            'type' => 'flatten',
            'children' => [
                ['type' => 'literal', 'value' => 1],
                ['type' => 'literal', 'value' => 1],
            ],
        ]);

        $this->assertNull($expression->search([]));
    }

    public function testProjectionsWithoutAnOriginProjectArraysAndObjects(): void
    {
        $expression = Expression::fromAst('', [
            'type' => 'projection',
            'children' => [
                ['type' => 'current'],
                ['type' => 'current'],
            ],
        ]);

        $this->assertNull($expression->search(1));
        $this->assertSame([1, 2, 3], $expression->search([1, 2, 3]));
        $this->assertSame([1], $expression->search((object) ['a' => 1]));
    }

    public function testReadsListFieldsOnlyInAssociativeMode(): void
    {
        $this->assertNull(Expression::compile('"0"')->search(json_decode('[true]')));
        $this->assertTrue(Expression::compile('"0"', associative: true)->search(json_decode('{"0": true}', true)));
    }

    public function testMultiSelectHashesStopProjections(): void
    {
        $data = [
            'people' => [
                ['age' => 20, 'name' => 'Bob'],
                ['age' => 25, 'name' => 'Fred'],
                ['age' => 30, 'name' => 'George'],
            ],
        ];

        $search = static fn (string $expression): mixed => Expression::compile($expression, associative: true)->search($data);

        $this->assertSame([['name' => 'Fred'], ['name' => 'George']], $search('people[?age >= `25`].{name: name}'));
        $this->assertSame(['name' => 'Fred'], $search('people[?age >= `25`].{name: name}[0]'));
        $this->assertSame('Fred', $search('people[?age >= `25`].{name: name}[0].name'));
        $this->assertNull($search('people[?age >= `25`].{name: name}.name'));
        $this->assertSame(['Bob'], $search('people[*].[name][0]'));
    }

    public function testResolvesFunctionNamesByLookupOnly(): void
    {
        $expression = Expression::fromAst('', [
            'type' => 'function',
            'value' => '" . $shouldNotBeCode . "',
            'children' => [],
        ]);

        $this->expectException(EvaluationException::class);
        $this->expectExceptionMessage('Call to undefined function " . $shouldNotBeCode . "().');

        $expression->search(null);
    }

    public function testResultsNeverShareALiteralsObjects(): void
    {
        $expression = Expression::compile('`{"a": {"b": [{"c": 1}]}}`');

        $first = $expression->search(null);
        $first->a->b[0]->c = 2;
        $first->a->d = true;

        $this->assertEquals((object) ['a' => (object) ['b' => [(object) ['c' => 1]]]], $expression->search(null));
    }
}
