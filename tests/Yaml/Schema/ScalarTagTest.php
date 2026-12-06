<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Schema;

use DateTimeImmutable;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\ScalarTag;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function array_map;
use function array_unique;
use function count;

class ScalarTagTest extends TestCase
{
    public function testExplicitOnlyTagsDoNotRequireNativeValueIdentification(): void
    {
        $tag = new ExplicitTextTag;

        $this->assertFalse($tag->identifies('hello'));
        $tag->validate('hello');
        $this->assertSame('hello', $tag->resolve('hello', new ParseContext(Schema::custom([$tag]))));
    }

    #[DataProvider('equalKeys')]
    public function testCanonicalKeysIgnoreEquivalentNativeRepresentations(mixed $left, mixed $right): void
    {
        $tag = new ExplicitTextTag;

        $this->assertSame($tag->canonicalKey($left), $tag->canonicalKey($right));
    }

    /**
     * Provide equivalent numbers and timestamps without changing their YAML type.
     */
    public static function equalKeys(): iterable
    {
        yield 'exact integer representations' => [1, BigInteger::fromString('1')];
        yield 'signed floating zero' => [0.0, -0.0];
        yield 'NaN representations' => [NAN, -NAN];
        yield 'timestamp offsets' => [
            new DateTimeImmutable('2001-12-15T02:59:43.123456Z'),
            new DateTimeImmutable('2001-12-14T21:59:43.123456-05:00'),
        ];
    }

    public function testCanonicalKeysDistinguishNativeTypesAndNumericValues(): void
    {
        $tag = new ExplicitTextTag;
        $values = [null, false, true, 0, 1, 0.0, 1.0, 1.5, '', '0', '1', INF, -INF, NAN];
        $keys = array_map($tag->canonicalKey(...), $values);

        $this->assertCount(count($values), array_unique($keys));
    }

    public function testCustomObjectsNeedExplicitKeySemanticsButRemainValidValues(): void
    {
        $tag = new ExplicitTextTag;
        $value = new stdClass;
        $tag->validate($value);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must define canonicalKey()');

        $tag->canonicalKey($value);
    }
}

class ExplicitTextTag extends ScalarTag
{
    /**
     * Identify this explicit-only application tag.
     */
    public function name(): string
    {
        return '!text';
    }

    /**
     * Resolve tagged text without selecting it for ordinary native strings.
     */
    public function resolve(string $value, ParseContext $context): string
    {
        return $value;
    }
}
