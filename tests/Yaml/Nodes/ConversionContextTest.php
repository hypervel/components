<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Nodes;

use DateTimeImmutable;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Exceptions\ConversionException;
use Hypervel\Yaml\Nodes\ConversionContext;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Options\ConversionOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\ScalarTag;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;

use function is_string;
use function strtoupper;
use function substr;

class ConversionContextTest extends TestCase
{
    #[DataProvider('scalarKeys')]
    public function testProjectsPrimitivePayloadsWithoutEqualityPrefixes(mixed $value, int|string $expected): void
    {
        $document = Document::from($value);
        $context = new ConversionContext($document);
        $this->assertSame($expected, $context->nativeKey($document->value));

        $tag = new NativeKeyTag;
        $custom = new Scalar($value, $tag, Schema::custom([$tag]));
        $this->assertSame($expected, $context->nativeKey($custom));
    }

    /**
     * Supply native key spellings independently of scalar presentation or tag.
     */
    public static function scalarKeys(): iterable
    {
        yield 'integer' => [1, 1];
        yield 'native bound' => [PHP_INT_MAX, PHP_INT_MAX];
        yield 'text' => ['name', 'name'];
        yield 'numeric text' => ['1', '1'];
        yield 'empty text' => ['', ''];
        yield 'null' => [null, 'null'];
        yield 'true' => [true, 'true'];
        yield 'false' => [false, 'false'];
        yield 'integral float' => [1.0, '1.0'];
        yield 'positive zero' => [0.0, '0.0'];
        yield 'negative zero' => [-0.0, '0.0'];
        yield 'exponent' => [1e3, '1000.0'];
        yield 'NaN' => [NAN, '.nan'];
        yield 'infinity' => [INF, '.inf'];
        yield 'negative infinity' => [-INF, '-.inf'];
        yield 'large integer' => [BigInteger::fromString('18446744073709551615'), '18446744073709551615'];
        yield 'timestamp' => [new DateTimeImmutable('2001-12-14T19:00:00.123456-05:00'), '2001-12-14T19:00:00.123456-05:00'];
    }

    public function testBinaryKeysRemainBytesAndScalarValuesKeepTheirIdentity(): void
    {
        $document = Yaml::parseDocument('!!binary /wA=');
        $document->throwIfInvalid();
        $context = new ConversionContext($document);
        $this->assertSame("\xff\0", $context->scalar($document->value));
        $this->assertSame("\xff\0", $context->nativeKey($document->value));

        $integer = BigInteger::fromString('18446744073709551615');
        $document = Document::from($integer);
        $this->assertSame($integer, (new ConversionContext($document))->scalar($document->value));
    }

    public function testCustomObjectKeysUseTheirDefinedTextWithoutChangingTheirValues(): void
    {
        $document = Yaml::parseDocument('!native-key name', new ParseOptions(schema: Schema::core()->withTags([new NativeObjectKeyTag])));
        $document->throwIfInvalid();
        $context = new ConversionContext($document);

        $this->assertSame($document->value->value, $context->scalar($document->value));
        $this->assertSame('name', $context->nativeKey($document->value));
    }

    public function testObjectModeRevivesCustomStdClassPayloadsButKeepsOtherObjectsAsLeaves(): void
    {
        $parse = new ParseOptions(schema: Schema::core()->withTags([new NativeObjectKeyTag]));

        foreach ([true, false] as $associative) {
            $paths = [];
            $options = new ConversionOptions(
                reviver: function (mixed $key, mixed $value, array $path) use (&$paths): mixed {
                    $paths[] = $path;

                    return is_string($value) ? strtoupper($value) : $value;
                },
                associative: $associative,
            );
            $value = Yaml::parse('!native-key name', $parse, $options);
            $this->assertSame($associative ? 'name' : 'NAME', $value->name);
            $this->assertSame($associative ? [[]] : [['name'], []], $paths);

            $paths = [];
            $date = new DateTimeImmutable('2001-12-14T19:00:00Z');
            $document = Document::from($date);
            $this->assertSame($document->value->value, $document->toNative($options));
            $this->assertSame([[]], $paths);
        }
    }

    public function testRevivingAliasedScalarObjectsKeepsTheirOriginalValues(): void
    {
        $parse = new ParseOptions(schema: Schema::core()->withTags([new NativeObjectKeyTag]));
        $document = Yaml::parseDocument('[&name !native-key test, *name]', $parse);
        $original = $document->value->get(0)->value;
        $count = 1;
        $counter = new class extends stdClass {
            public int $count;
        };
        $counter->count = &$count;
        $original->nested = [$counter];

        [$first, $second] = $document->toNative(new ConversionOptions(
            reviver: fn ($key, $value, $path) => $key === 'count' ? $value + $path[0] + 1 : $value,
            associative: false,
        ));

        $this->assertInstanceOf($counter::class, $first->nested[0]);
        $this->assertSame(2, $first->nested[0]->count);
        $this->assertSame(3, $second->nested[0]->count);
        $this->assertSame(1, $original->nested[0]->count);
    }

    public function testRevivingReferencedArrayEntriesLeavesTheScalarAndItsSourceUnchanged(): void
    {
        $tag = new class extends NativeKeyTag {
            public int $count = 1;

            /**
             * Return a reference to the tag's original count.
             */
            public function resolve(string $value, ParseContext $context): array
            {
                return ['count' => &$this->count];
            }
        };
        $document = Yaml::parseDocument('[&entry !native-key value, *entry]', new ParseOptions(schema: Schema::core()->withTags([$tag])));
        $result = $document->toNative(new ConversionOptions(reviver: fn ($key, $value) => $key === 'count' ? $value + 1 : $value));

        $this->assertSame([['count' => 2], ['count' => 2]], $result);
        $this->assertSame(1, $tag->count);
        $this->assertSame(['count' => 1], $document->value->get(0)->value);
    }

    #[DataProvider('locatedFailures')]
    public function testConversionFailuresExposeTheOwningSourceRange(string $source, array $range, string $text): void
    {
        $document = Yaml::parseDocument($source, new ParseOptions(schema: Schema::core()->withMergeKeys()));

        try {
            $document->toNative(new ConversionOptions(associative: false));
        } catch (ConversionException $exception) {
            $this->assertSame($range, $exception->range);
            $this->assertSame($text, substr($source, $range[0], $range[1] - $range[0]));
            $this->assertStringContainsString("At byte offset {$range[0]}.", $exception->getMessage());
            $this->assertSame(1, $document->positionAt($exception->range[0])->line);

            return;
        }

        $this->fail('An invalid native value was accepted.');
    }

    /**
     * Locate scalar, merge and mapping failures without including trailing comments.
     */
    public static function locatedFailures(): iterable
    {
        yield 'unknown scalar' => ["item: !Unknown value # trailing\n", [15, 20], 'value'];
        yield 'invalid merge' => ["item: { <<: 42 } # trailing\n", [12, 14], '42'];
        yield 'key collision' => ["item: { 1: a, \"1\": b } # trailing\n", [6, 22], '{ 1: a, "1": b }'];
    }

    #[DataProvider('unconvertibleScalars')]
    public function testRejectsUnknownTagsAndExcessTimestampPrecisionBeforeProjectingKeys(string $source, string $message): void
    {
        $document = Yaml::parseDocument($source);
        $document->throwIfInvalid();
        $context = new ConversionContext($document);

        foreach ([$context->scalar(...), $context->nativeKey(...)] as $convert) {
            try {
                $convert($document->value);
            } catch (ConversionException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
                $this->assertStringContainsString('At byte offset', $exception->getMessage());
                $this->assertSame([$document->value->range[0], $document->value->range[1]], $exception->range);

                continue;
            }

            $this->fail('An unconvertible scalar was accepted.');
        }
    }

    /**
     * Provide representable document scalars that native conversion must reject.
     */
    public static function unconvertibleScalars(): array
    {
        return [
            ['!Unknown text', 'Tag "!Unknown" has no native conversion.'],
            ['!!timestamp 2001-12-15T02:59:43.1234567Z', 'more precision than a native PHP date'],
        ];
    }

    public function testTimestampKeysRespectTheExistingYearBounds(): void
    {
        $document = Document::from(new DateTimeImmutable('+10000-01-01T00:00:00Z'));
        try {
            (new ConversionContext($document))->nativeKey($document->value);
        } catch (ConversionException $exception) {
            $this->assertSame('The date cannot be represented by the YAML timestamp grammar.', $exception->getMessage());
            $this->assertNull($exception->range);

            return;
        }

        $this->fail('A timestamp key outside the supported year bounds was accepted.');
    }

    public function testKeyCallbackExceptionsPropagateUnchanged(): void
    {
        $failure = new RuntimeException('Custom key failed.');
        $tag = new class($failure) extends NativeObjectKeyTag {
            /**
             * Hold the exception raised by this application definition.
             */
            public function __construct(private RuntimeException $failure)
            {
            }

            /**
             * Fail while deriving application-owned key text.
             */
            public function canonicalKey(mixed $value): string
            {
                throw $this->failure;
            }
        };
        $document = Yaml::parseDocument('!native-key name', new ParseOptions(schema: Schema::core()->withTags([$tag])));

        try {
            (new ConversionContext($document))->nativeKey($document->value);
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);

            return;
        }

        $this->fail('The application exception was swallowed.');
    }

    #[DataProvider('invalidOptions')]
    public function testConversionLimitsRejectInvalidConfiguration(int $maxAliasCount, int $maxDepth): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ConversionOptions($maxAliasCount, $maxDepth);
    }

    /**
     * Supply values outside the supported alias and depth limit ranges.
     */
    public static function invalidOptions(): array
    {
        return [[-2, 1], [100, 0]];
    }

    public function testRejectsNegativeStartingByteOffset(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ConversionContext(Yaml::parseDocument('a: 1'), byteOffset: -1);
    }
}

class NativeKeyTag extends ScalarTag
{
    /**
     * Name the explicit custom tag used to verify payload-driven keys.
     */
    public function name(): string
    {
        return '!native-key';
    }

    /**
     * Keep explicitly tagged text as a string.
     */
    public function resolve(string $value, ParseContext $context): mixed
    {
        return $value;
    }
}

class NativeObjectKeyTag extends NativeKeyTag
{
    /**
     * Resolve the source into an application-owned value.
     */
    public function resolve(string $value, ParseContext $context): object
    {
        return (object) ['name' => $value];
    }

    /**
     * Use the domain name as equality identity and native key text.
     */
    public function canonicalKey(mixed $value): string
    {
        return $value->name;
    }
}
