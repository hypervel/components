<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\Data\Optional;
use Hypervel\SdkGenerator\Generation\PhpType;
use Hypervel\Tests\TestCase;
use Nette\PhpGenerator\PhpNamespace;

class PhpTypeTest extends TestCase
{
    public function testUnionsFlattenAlternativesWithoutSplittingNestedCollectionTypes(): void
    {
        $scalar = PhpType::union(new PhpType('string'), new PhpType('int'));
        $nullable = PhpType::union($scalar, new PhpType('null'), new PhpType('string'));
        $list = PhpType::listOf($nullable);
        $map = PhpType::mapOf(new PhpType('Example\Data'));
        $combined = PhpType::union($list, $map, $nullable, new PhpType(Optional::class));

        $this->assertSame('int|string|null', $nullable->native);
        $this->assertSame('int|string|null', $nullable->doc);
        $this->assertSame('array', $list->native);
        $this->assertSame('list<int|string|null>', $list->doc);
        $this->assertSame('array<array-key, \Example\Data>', $map->doc);
        $this->assertSame('array|int|string|Hypervel\Data\Optional|null', $combined->native);
        $this->assertSame('array<array-key, \Example\Data>|int|list<int|string|null>|string|\Hypervel\Data\Optional|null', $combined->doc);
        $this->assertSame($combined->doc, PhpType::union($nullable, $map, new PhpType(Optional::class), $list)->doc);
        $this->assertSame('mixed', PhpType::union($combined, new PhpType('mixed'))->doc);
        $namespace = new PhpNamespace('Example\Sdk');
        $this->assertSame('?string', (new PhpType('null|string'))->signature($namespace));
        $this->assertSame('string|Hypervel\Data\Optional|null', PhpType::union(new PhpType('string|null'), new PhpType(Optional::class))->signature($namespace));
        $this->assertSame('?Example\Data', (new PhpType('Example\Data|null'))->signature($namespace));
        $this->assertSame(['Data' => 'Example\Data', 'Optional' => Optional::class], $namespace->getUses());
    }

    public function testTuplesRetainOptionalPositionsAndTheTrailingValueType(): void
    {
        $prefix = [new PhpType('int'), PhpType::listOf(new PhpType('string'))];
        $closed = PhpType::tuple($prefix, null);
        $open = PhpType::tuple($prefix, PhpType::union(new PhpType('bool'), new PhpType('null')));

        $this->assertSame('array', $closed->native);
        $this->assertSame('list{0?: int, 1?: list<string>}', $closed->doc);
        $this->assertSame('list{0?: int, 1?: list<string>, ...<bool|null>}', $open->doc);
        $this->assertSame('array{}', PhpType::tuple([], null)->doc);
        $this->assertSame('list<string>', PhpType::tuple([], new PhpType('string'))->doc);
    }

    public function testDocumentedClassImportsPreserveGenericAndTupleSyntax(): void
    {
        $namespace = new PhpNamespace('Example');
        $namespace->addUse('Other\Value', 'ExternalValue');
        $type = PhpType::mapOf(PhpType::tuple([new PhpType('Other\Value')], new PhpType(Optional::class)));

        $this->assertSame('array<array-key, list{0?: ExternalValue, ...<Optional>}>', $type->document($namespace));
        $this->assertSame(Optional::class, $namespace->getUses()['Optional']);
    }
}
