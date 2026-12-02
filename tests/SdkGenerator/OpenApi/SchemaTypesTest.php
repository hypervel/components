<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\OpenApi\SchemaTypes;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class SchemaTypesTest extends TestCase
{
    #[DataProvider('typeSets')]
    public function testKindCombinationsPreserveUnknownImpossibleAndNumericSubsets(?array $left, ?array $right, ?array $intersection, ?array $union): void
    {
        $this->assertSame($intersection, SchemaTypes::intersect($left, $right));
        $this->assertSame($intersection, SchemaTypes::intersect($right, $left));
        $this->assertSame($union, SchemaTypes::union($left, $right));
        $this->assertSame($union, SchemaTypes::union($right, $left));
    }

    /**
     * Provide kind sets used by source inspection and policy-aware composition.
     */
    public static function typeSets(): iterable
    {
        yield 'unknown' => [null, null, null, null];
        yield 'unknown and known' => [null, ['string'], ['string'], null];
        yield 'impossible and known' => [[], ['string'], [], ['string']];
        yield 'incompatible primitives' => [['integer', 'string'], ['boolean'], [], ['boolean', 'integer', 'string']];
        yield 'number includes integer' => [['number'], ['integer'], ['integer'], ['number']];
        yield 'shared number' => [['integer', 'number'], ['number'], ['number'], ['number']];
        yield 'nullable narrowing' => [['object', 'null'], ['object'], ['object'], ['null', 'object']];
        yield 'stable unique order' => [['string', 'boolean', 'string'], ['boolean', 'string'], ['boolean', 'string'], ['boolean', 'string']];
    }
}
