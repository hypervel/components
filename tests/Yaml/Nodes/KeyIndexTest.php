<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Nodes;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Nodes\KeyComparator;
use Hypervel\Yaml\Nodes\KeyIndex;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\BooleanTag;
use Hypervel\Yaml\Schema\Tags\FloatTag;
use Hypervel\Yaml\Schema\Tags\IntegerTag;
use Hypervel\Yaml\Schema\Tags\NullTag;
use Hypervel\Yaml\Schema\Tags\StringTag;
use InvalidArgumentException;
use stdClass;

use function is_string;

class KeyIndexTest extends TestCase
{
    public function testScalarKeysKeepYamlTypesAndCanonicalIntegerIdentity(): void
    {
        $integer = new IntegerTag;
        $float = new FloatTag;
        $string = new StringTag;
        $boolean = new BooleanTag;
        $null = new NullTag;
        $schema = Schema::custom([$integer, $float, $string, $boolean, $null]);
        $index = new KeyIndex;
        $comparator = new KeyComparator;
        $keys = [
            new Scalar(16, $integer, $schema),
            new Scalar(16.0, $float, $schema),
            new Scalar('16', $string, $schema),
            new Scalar(true, $boolean, $schema),
            new Scalar('true', $string, $schema),
            new Scalar(null, $null, $schema),
            new Scalar('null', $string, $schema),
        ];

        foreach ($keys as $position => $key) {
            $this->assertNull($index->add($key, $position, $comparator));
            $this->assertSame($position, $index->find($key->copy(), $comparator));
        }

        $hexadecimal = new Scalar(16, new IntegerTag('HEX'), $schema);
        $this->assertSame(0, $index->add($hexadecimal, 99, $comparator));
        $this->assertSame(0, $index->find(new Scalar(BigInteger::fromString('16'), $integer, $schema), $comparator));

        $index->forget($keys[0], 0, $comparator);
        $this->assertNull($index->find($hexadecimal, $comparator));
        $this->assertSame(1, $index->find($keys[1], $comparator));
        $this->assertNull($index->add($hexadecimal, 8, $comparator));
        $this->assertSame(8, $index->find($keys[0], $comparator));
    }

    public function testFloatingZeroAndNanUseYamlEquality(): void
    {
        $definition = new FloatTag;
        $schema = Schema::custom([$definition]);
        $index = new KeyIndex;
        $comparator = new KeyComparator;

        $this->assertNull($index->add(new Scalar(-0.0, $definition, $schema), 0, $comparator));
        $this->assertSame(0, $index->add(new Scalar(0.0, $definition, $schema), 1, $comparator));
        $this->assertNull($index->add(new Scalar(NAN, $definition, $schema), 2, $comparator));
        $this->assertSame(2, $index->find(new Scalar(NAN, $definition, $schema), $comparator));
        $this->assertNull($index->find(new Scalar(INF, $definition, $schema), $comparator));
    }

    public function testMutablePayloadsAreComparedAgainAfterExternalChanges(): void
    {
        $definition = new MutableIndexKeyTag;
        $schema = Schema::custom([$definition]);
        $payload = (object) ['name' => 'first'];
        $key = new Scalar($payload, $definition, $schema);
        $index = new KeyIndex;
        $comparator = new KeyComparator;

        $this->assertNull($index->add($key, 3, $comparator));
        $this->assertSame(3, $index->find(new Scalar('first', $definition, $schema), $comparator));

        $payload->name = 'second';
        $this->assertNull($index->find(new Scalar('first', $definition, $schema), $comparator));
        $this->assertSame(3, $index->add(new Scalar('second', $definition, $schema), 4, $comparator));
        $index->forget($key, 3, $comparator);
        $this->assertNull($index->find(new Scalar('second', $definition, $schema), $comparator));
    }

    public function testMutableAndStableKeysShareTheSameCanonicalComparison(): void
    {
        $definition = new MutableIndexKeyTag;
        $schema = Schema::custom([$definition]);
        $index = new KeyIndex;
        $comparator = new KeyComparator;

        $this->assertNull($index->add(new Scalar('same', $definition, $schema), 0, $comparator));
        $this->assertSame(0, $index->add(new Scalar((object) ['name' => 'same'], $definition, $schema), 1, $comparator));
        $this->assertSame(0, $index->find(new Scalar((object) ['name' => 'same'], $definition, $schema), $comparator));
    }

    public function testObjectKeysRequireAnExplicitCanonicalRepresentation(): void
    {
        $definition = new StringTag;
        $key = new Scalar(new stdClass, $definition, Schema::custom([$definition]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must define canonicalKey()');

        (new KeyIndex)->add($key, 0, new KeyComparator);
    }
}

class MutableIndexKeyTag extends StringTag
{
    /**
     * Give native strings and mutable name objects the same domain identity.
     */
    public function canonicalKey(mixed $value): string
    {
        return is_string($value) ? $value : $value->name;
    }
}
