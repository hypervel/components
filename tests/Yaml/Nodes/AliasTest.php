<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Nodes;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;

class AliasTest extends TestCase
{
    public function testResolutionUsesCurrentOccurrenceOrderWithoutRetainingBindings(): void
    {
        $document = Yaml::parseDocument("first: &shared {name: first}\ncopy: *shared\nlast: &shared {name: last}\n");
        $alias = $document->get('copy');
        $this->assertSame($document->get('first'), $alias->resolve($document));
        $alias->resolve($document)->set('name', 'edited');
        $this->assertSame('edited', $document->get('first.name')->value);

        $document->forget('copy')->set('copy', $alias);
        $this->assertSame($document->get('last'), $alias->resolve($document));
        $this->assertNull((new Alias('shared'))->resolve($document));
    }

    public function testChangingTheAliasNameRebuildsItsTarget(): void
    {
        $document = Yaml::parseDocument("first: &one first\nsecond: &two second\ncopy: *one\n");
        $alias = $document->get('copy');
        $alias->name = 'two';
        $this->assertSame($document->get('second'), $alias->resolve($document));
        $document->forget('second');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('has no preceding anchor');
        $alias->resolve($document);
    }

    public function testResolutionUsesAnExplicitDepthLimit(): void
    {
        $document = Yaml::parseDocument('root: &root {child: value, self: *root}');
        $alias = $document->get('root.self');
        $this->assertSame($document->get('root'), $alias->resolve($document, 3));
        $this->expectException(DepthLimitException::class);

        $alias->resolve($document, 2);
    }
}
