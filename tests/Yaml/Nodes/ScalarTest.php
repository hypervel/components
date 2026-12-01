<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Nodes;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\BinaryTag;
use Hypervel\Yaml\Schema\Tags\IntegerTag;
use Hypervel\Yaml\Schema\Tags\StringTag;
use InvalidArgumentException;

class ScalarTest extends TestCase
{
    public function testReplacementRetainsMeaningAndPresentationWithoutMutatingTheOriginal(): void
    {
        $definition = new IntegerTag;
        $schema = Schema::custom([$definition]);
        $node = Scalar::fromResolved(12, $definition, $schema, '+012', 'tag:yaml.org,2002:int');
        $node->comment = 'A shared scalar';
        $node->anchor = 'number';
        $node->style = ScalarStyle::Plain;
        $node->minFractionDigits = 2;
        $node->range = [0, 4, 5];
        $replacement = $node->withValue(13);

        $this->assertNotSame($node, $replacement);
        $this->assertSame(12, $node->value);
        $this->assertSame('+012', $node->source);
        $this->assertSame(2, $node->minFractionDigits);
        $this->assertSame(13, $replacement->value);
        $this->assertSame($definition, $replacement->definition);
        $this->assertSame($schema, $replacement->schema);
        $this->assertSame('tag:yaml.org,2002:int', $replacement->tag);
        $this->assertSame('A shared scalar', $replacement->comment);
        $this->assertSame('number', $replacement->anchor);
        $this->assertSame(ScalarStyle::Plain, $replacement->style);
        $this->assertSame([0, 4, 5], $replacement->range);
        $this->assertNull($replacement->source);
        $this->assertNull($replacement->minFractionDigits);
    }

    public function testReplacementRejectsAnIncompatiblePayloadWithoutChangingTheNode(): void
    {
        $definition = new IntegerTag;
        $node = new Scalar(12, $definition, Schema::custom([$definition]));

        try {
            $node->withValue('12');
            $this->fail('Expected integer replacement to reject a string.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Tag "tag:yaml.org,2002:int" does not accept string values.', $exception->getMessage());
        }

        $this->assertSame(12, $node->value);
    }

    public function testReplacementDropsOnlyAnIncompatibleNumericFormat(): void
    {
        $decimal = new IntegerTag;
        $hexadecimal = new IntegerTag('HEX');
        $schema = Schema::custom([$decimal, $hexadecimal]);
        $node = new Scalar(16, $hexadecimal, $schema);

        $this->assertSame($hexadecimal, $node->withValue(32)->definition);
        $this->assertSame($decimal, $node->withValue(-1)->definition);
        $this->assertSame($hexadecimal, $node->definition);
    }

    public function testExplicitTagReplacementDoesNotCoerceTheValue(): void
    {
        $string = new StringTag;
        $binary = new BinaryTag;
        $schema = Schema::custom([$string, $binary]);
        $node = Scalar::fromResolved('text', $string, $schema, 'text');
        $replacement = $node->withTag('!!binary');

        $this->assertSame('text', $replacement->value);
        $this->assertSame($binary, $replacement->definition);
        $this->assertSame('tag:yaml.org,2002:binary', $replacement->tag);
        $this->assertNull($replacement->source);
        $this->assertNull($node->tag);
        $this->assertSame('next', $replacement->withValue('next')->value);
        $this->assertSame($binary, $replacement->withValue('next')->definition);

        $untyped = $replacement->withTag('!');
        $this->assertSame('!', $untyped->tag);
        $this->assertSame($string, $untyped->definition);
    }

    public function testFinalizationRetainsAResolverReturnedSubclassAndItsSelectedDefinition(): void
    {
        $definition = new StringTag;
        $schema = Schema::custom([$definition]);
        $node = new ResolvedTextScalar('value', $definition, $schema);
        $node->comment = 'Resolver-owned presentation';
        $callerSchema = Schema::custom([]);

        $result = Scalar::fromResolved($node, new BinaryTag, $callerSchema, 'source', '!text');

        $this->assertSame($node, $result);
        $this->assertSame($definition, $result->definition);
        $this->assertSame($schema, $result->schema);
        $this->assertSame('Resolver-owned presentation', $result->comment);
        $this->assertSame('source', $result->source);
        $this->assertSame('!text', $result->tag);
        $this->assertInstanceOf(ResolvedTextScalar::class, $result->withValue('replacement'));
    }
}

class ResolvedTextScalar extends Scalar
{
}
