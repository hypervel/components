<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Schema;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\MergeTag;
use InvalidArgumentException;

class MergeTagTest extends TestCase
{
    public function testImplicitRecognitionIsLimitedToMappingKeys(): void
    {
        $tag = new MergeTag;
        $schema = Schema::custom([])->withMergeKeys();

        $this->assertFalse($tag->isImplicit());
        $this->assertTrue($tag->isImplicit(atKey: true));
        $this->assertTrue($tag->matches('<<'));
        $this->assertFalse($tag->matches('other'));
        $this->assertFalse($tag->identifies('<<'));
        $this->assertNull($schema->matchScalar('<<'));
        $this->assertInstanceOf(MergeTag::class, $schema->matchScalar('<<', atKey: true));
        $this->assertNull($schema->withMergeKeys(false)->matchScalar('<<', atKey: true));
        $this->assertInstanceOf(MergeTag::class, $schema->withMergeKeys(false)->scalar('!!merge'));
    }

    public function testExplicitResolutionDoesNotDependOnTheSourceSpelling(): void
    {
        $tag = new MergeTag;
        $context = new ParseContext(Schema::custom([$tag]));

        $this->assertSame('<<', $tag->resolve('other', $context));
        $this->assertFalse($context->failed);
        $tag->validate('<<');
        $this->expectException(InvalidArgumentException::class);

        $tag->validate('other');
    }
}
