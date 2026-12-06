<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Serialization;

use DateTimeImmutable;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\ScalarTag;
use Hypervel\Yaml\Serialization\StringifyContext;
use Hypervel\Yaml\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function is_float;
use function is_nan;
use function pack;
use function str_repeat;

class ScalarTagFormattingTest extends TestCase
{
    #[DataProvider('scalarFormats')]
    public function testResolvedTagsEmitTheirExactValueAndPresentation(string $schemaName, string $source, string $expected): void
    {
        $schema = Schema::$schemaName();
        $options = new ParseOptions(schema: $schema);
        $document = Yaml::parseDocument($source, $options)->throwIfInvalid();
        $node = $document->value;
        $output = $node->definition->stringify($node, new StringifyContext($schema));
        $this->assertSame($expected, $output);
        $prefix = $node->tag === null ? '' : $document->directives->formatTag($node->tag) . ' ';
        $parsed = Yaml::parseDocument($prefix . $output . "\n", $options)->throwIfInvalid()->value;

        if ($node->value instanceof BigInteger) {
            $this->assertInstanceOf(BigInteger::class, $parsed->value);
            $this->assertSame((string) $node->value, (string) $parsed->value);
        } elseif ($node->value instanceof DateTimeImmutable) {
            $this->assertSame($node->value->format('U.uP'), $parsed->value->format('U.uP'));
        } elseif (is_float($node->value) && is_nan($node->value)) {
            $this->assertNan($parsed->value);
        } elseif (is_float($node->value)) {
            $this->assertIsFloat($parsed->value);
            $this->assertSame(pack('d', $node->value), pack('d', $parsed->value));
        } else {
            $this->assertSame($node->value, $parsed->value);
        }
    }

    /**
     * Cover each built-in scalar presentation and schema-specific spelling.
     */
    public static function scalarFormats(): iterable
    {
        yield ['core', '0o0', '0o0'];
        yield ['core', '0o52', '0o52'];
        yield ['core', '0x2A', '0x2a'];
        yield ['core', '-42', '-42'];
        yield ['core', '18446744073709551616', '18446744073709551616'];
        yield ['core', '0x10000000000000000', '0x10000000000000000'];
        yield ['core', '!!float 1', '1.0'];
        yield ['core', '10.0', '10.0'];
        yield ['core', '1.2300', '1.2300'];
        yield ['core', '-0.0', '-0.0'];
        yield ['core', '1.2e+3', '1.2e+3'];
        yield ['core', '.nan', '.nan'];
        yield ['core', '-.inf', '-.inf'];
        yield ['core', 'true', 'true'];
        yield ['core', 'false', 'false'];
        yield ['core', '~', 'null'];
        yield ['core', '!!merge arbitrary', '<<'];
        yield ['core', '!!timestamp 2001-12-15T02:59:43.1+02:30', '2001-12-15T02:59:43.1+02:30'];
        yield ['core', '!!timestamp 2001-12-15T02:59:43.1234567Z', '2001-12-15T02:59:43.1234567Z'];
        yield ['core', '!Ref target', 'target'];
        yield ['yaml11', '00', '0'];
        yield ['yaml11', '-052', '-052'];
        yield ['yaml11', '-0b101010', '-0b101010'];
        yield ['yaml11', '-0x2a', '-0x2a'];
        yield ['yaml11', '1:00', '1:00'];
        yield ['yaml11', '1:00.0', '1:00.0'];
        yield ['yaml11', '454:32.061785246', '7:34:32.061785246'];
        yield ['yaml11', 'on', 'true'];
        yield ['yaml11', 'OFF', 'false'];
        yield ['yaml11', '2001-12-15', '2001-12-15'];
        yield ['json', '1.', '1.0'];
        yield ['json', '10.0', '10.0'];
    }

    #[DataProvider('binaryStyles')]
    public function testBinaryOutputUsesTheSameFormattingOptions(ScalarStyle $style, int $width): void
    {
        $bytes = "\x00\xff\xc3" . str_repeat('binary bytes', 15);
        $document = Document::from($bytes, new CreateOptions(tag: '!!binary'));
        $node = $document->value;
        $node->style = $style;
        $context = new StringifyContext($document->schema, new DumpOptions(lineWidth: $width, minContentWidth: 0));
        $output = $node->definition->stringify($node, $context);
        $parsed = Yaml::parseDocument('!!binary ' . $output . "\n")->throwIfInvalid();

        $this->assertSame($bytes, $parsed->value->value);
    }

    /**
     * Exercise binary wrapping and its explicit no-wrap option.
     */
    public static function binaryStyles(): iterable
    {
        foreach (ScalarStyle::cases() as $style) {
            foreach ([0, 16] as $width) {
                yield $style->value . '-' . $width => [$style, $width];
            }
        }
    }

    public function testEmptyBinaryAndDefaultBlockPresentation(): void
    {
        foreach (['', 'hello'] as $bytes) {
            $document = Document::from($bytes, new CreateOptions(tag: '!!binary'));
            $node = $document->value;
            $output = $node->definition->stringify($node, new StringifyContext($document->schema));
            $this->assertStringStartsWith($bytes === '' ? '"' : '|', $output);
            $this->assertSame($bytes, Yaml::parseDocument('!!binary ' . $output . "\n")->throwIfInvalid()->value->value);
        }
    }

    #[DataProvider('configuredSpellings')]
    public function testConfiguredBooleanAndNullSpellingsRetainTheirMeaning(string $schemaName, mixed $value, array $settings, string $expected): void
    {
        $schema = Schema::$schemaName();
        $document = Document::from($value, new CreateOptions(schema: $schema));
        $node = $document->value;
        $output = $node->definition->stringify($node, new StringifyContext($schema, new DumpOptions(...$settings)));

        $this->assertSame($expected, $output);
        $this->assertSame($value, Yaml::parseDocument($output, new ParseOptions(schema: $schema))->throwIfInvalid()->value->value);
    }

    /**
     * Provide supported spellings, including an empty null scalar.
     */
    public static function configuredSpellings(): iterable
    {
        yield ['core', true, ['trueString' => 'TRUE'], 'TRUE'];
        yield ['core', false, ['falseString' => 'False'], 'False'];
        yield ['core', null, ['nullString' => ''], ''];
        yield ['core', null, ['nullString' => '~'], '~'];
        yield ['yaml11', true, ['trueString' => 'ON'], 'ON'];
        yield ['yaml11', false, ['falseString' => 'n'], 'n'];
    }

    #[DataProvider('invalidSpellings')]
    public function testConfiguredSpellingsCannotChangeTypeOrBooleanValue(string $schemaName, mixed $value, array $settings): void
    {
        $schema = Schema::$schemaName();
        $document = Document::from($value, new CreateOptions(schema: $schema));
        $node = $document->value;
        $this->expectException(DumpException::class);
        $node->definition->stringify($node, new StringifyContext($schema, new DumpOptions(...$settings)));
    }

    /**
     * Distinguish invalid grammar from a valid spelling of the wrong boolean.
     */
    public static function invalidSpellings(): iterable
    {
        yield ['core', true, ['trueString' => 'on']];
        yield ['core', true, ['trueString' => 'false']];
        yield ['core', false, ['falseString' => 'true']];
        yield ['yaml11', true, ['trueString' => 'OFF']];
        yield ['json', null, ['nullString' => '']];
        yield ['json', true, ['trueString' => 'TRUE']];
    }

    public function testCustomSerializerUsesTheSharedStringFormatter(): void
    {
        $tag = new class extends ScalarTag {
            /**
             * Return the domain tag name.
             */
            public function name(): string
            {
                return '!Ref';
            }

            /**
             * Resolve a domain object from its scalar content.
             */
            public function resolve(string $value, ParseContext $context): stdClass
            {
                return (object) ['name' => $value];
            }

            /**
             * Serialize the domain payload without duplicating string escaping.
             */
            public function stringify(Scalar $node, StringifyContext $context): string
            {
                return $context->string($node->value->name);
            }
        };
        $schema = Schema::core()->withTags([$tag]);
        $document = Yaml::parseDocument('!Ref "name: value"', new ParseOptions(schema: $schema));
        $this->assertSame('"name: value"', $tag->stringify($document->value, new StringifyContext($schema)));
    }

    public function testUnimplementedObjectSerializationFailsWithoutStringCoercion(): void
    {
        $tag = new class extends ScalarTag {
            /**
             * Return the domain tag name.
             */
            public function name(): string
            {
                return '!Object';
            }

            /**
             * Produce an application-owned value.
             */
            public function resolve(string $value, ParseContext $context): stdClass
            {
                return new stdClass;
            }
        };
        $schema = Schema::core()->withTags([$tag]);
        $this->expectException(DumpException::class);
        $this->expectExceptionMessage('must define stringify()');
        $tag->stringify(new Scalar(new stdClass, $tag, $schema), new StringifyContext($schema));
    }
}
