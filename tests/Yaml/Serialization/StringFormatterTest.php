<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Serialization;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Enums\BlockStyle;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Serialization\StringifyContext;
use Hypervel\Yaml\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function json_decode;
use function str_repeat;

class StringFormatterTest extends TestCase
{
    #[DataProvider('strings')]
    public function testPreferredStylesPreserveStringValues(string $value, ScalarStyle $style): void
    {
        $context = new StringifyContext(Schema::core(), new DumpOptions(lineWidth: 24, minContentWidth: 8));
        $output = $context->string($value, $style);
        $document = Yaml::parseDocument($output . "\n")->throwIfInvalid();

        $this->assertInstanceOf(Scalar::class, $document->value, $output);
        $this->assertSame($value, $document->value->value, $output);
    }

    /**
     * Cover string grammar, whitespace and folding through every preferred style.
     */
    public static function strings(): iterable
    {
        $values = [
            '', 'hello', 'true', '1.0', 'null', 'a: b', '[one, two]', '# text',
            '-', '?', 'hello#world', 'one "two"', "one 'two'", "both '\" quotes",
            ' ', "\t", " \n", " \n \n", "\n\n", "script\n", "script\n\n",
            " one\ntwo\n", "\n one\ntwo", " \n  one\n", "one\n \n", "one\n\t",
            "one \ntwo", "one\n two", "one\n\ttwo\nthree", "---\n%YAML 1.2\n...",
            "printf '%s\\n' \"\${{ github.ref }}\"\necho done\n",
            "one two three four five six seven eight nine ten\nnext line\n",
            "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ\nend",
            "éééééééééééééééééééééééé 😀😀😀 😀😀\nfin\n",
            "\0\x07\x0b\x1b\x7f\u{85}\u{feff}\u{fffe}",
            "one\rtwo\r\nthree", "a\u{2028}b\u{2029}c", 'a\n b\\\c',
        ];

        foreach ($values as $index => $value) {
            foreach (ScalarStyle::cases() as $style) {
                yield $index . '-' . $style->value => [$value, $style];
            }
        }
    }

    #[DataProvider('placements')]
    public function testBlockIndicatorsUseTheirActualBodyIndent(int $indent, string $placement): void
    {
        $context = new StringifyContext(Schema::core(), new DumpOptions(indent: $indent));
        $value = " \n  command\nnext\n\n";
        $prefix = '';
        $path = [];

        if ($placement === 'mapping') {
            $context->indent = str_repeat(' ', $indent);
            $prefix = 'script: ';
            $path = ['script'];
        } elseif ($placement === 'nested') {
            $context->indent = str_repeat(' ', $indent * 2);
            $prefix = "job:\n" . str_repeat(' ', $indent) . 'script: ';
            $path = ['job', 'script'];
        } elseif ($placement === 'sequence') {
            $context->indent = '  ';
            $context->blockIndentStep = 2;
            $prefix = '- ';
            $path = [0];
        }

        $output = $context->string($value, ScalarStyle::Literal);
        $expectedStep = $placement === 'sequence' ? 2 : $indent;
        $this->assertStringStartsWith($expectedStep > 9 ? '"' : '|' . $expectedStep . '+', $output);
        $document = Yaml::parseDocument($prefix . $output . "\n")->throwIfInvalid();
        $node = $document->value;

        foreach ($path as $segment) {
            $node = $node->get($segment);
        }

        $this->assertSame($value, $node->value, $prefix . $output);
    }

    /**
     * Exercise each distinct owner of block indentation without a style cross-product.
     */
    public static function placements(): iterable
    {
        foreach ([1, 2, 4, 10] as $indent) {
            foreach (['root', 'mapping', 'nested', 'sequence'] as $placement) {
                yield $indent . '-' . $placement => [$indent, $placement];
            }
        }
    }

    public function testDefaultStyleAndGlobalBlockPreferenceAreApplied(): void
    {
        $value = "short\ntext\n";

        foreach ([[ScalarStyle::Literal, '|'], [ScalarStyle::Folded, '>']] as [$style, $indicator]) {
            $context = new StringifyContext(Schema::core(), new DumpOptions(defaultStringStyle: $style));
            $this->assertStringStartsWith($indicator, $context->string($value));
        }

        $context = new StringifyContext(Schema::core(), new DumpOptions(blockQuote: BlockStyle::Literal));
        $this->assertStringStartsWith('|', $context->string($value, ScalarStyle::Folded));
        $context = new StringifyContext(Schema::core(), new DumpOptions(blockQuote: BlockStyle::Folded));
        $this->assertStringStartsWith('>', $context->string($value, ScalarStyle::Literal));
    }

    public function testWhitespaceOnlyBlocksFallBackToVisibleQuotes(): void
    {
        $context = new StringifyContext(Schema::core());

        foreach (['', ' ', "\n", " \n \n", "value\n ", "value\n\t"] as $value) {
            $output = $context->string($value, ScalarStyle::Literal);
            $this->assertStringStartsWith('"', $output);
            $this->assertSame($value, Yaml::parseDocument($output . "\n")->throwIfInvalid()->value->value);
        }
    }

    public function testFlowAndImplicitKeyContextsCannotEmitBlockScalars(): void
    {
        $context = new StringifyContext(Schema::core(), new DumpOptions(defaultKeyStyle: ScalarStyle::SingleQuoted));
        $context->implicitKey = true;
        $this->assertSame("'key'", $context->string('key'));
        $this->assertSame('"one\ntwo"', $context->string("one\ntwo", ScalarStyle::Literal));
        $context->implicitKey = false;
        $context->inFlow = true;
        $output = $context->string("one\ntwo", ScalarStyle::Folded);
        $document = Yaml::parseDocument('[' . $output . "]\n")->throwIfInvalid();
        $this->assertSame("one\ntwo", $document->value->get(0)->value);
    }

    #[DataProvider('plainIndicators')]
    public function testPlainStyleDoesNotTurnSeparatorsIntoStructure(string $value, string $placement): void
    {
        $context = new StringifyContext(Schema::core());
        $context->indent = $placement === 'root' ? '' : '  ';
        $context->inFlow = $placement === 'flow';
        $output = $context->string($value, ScalarStyle::Plain);
        $source = match ($placement) {
            'mapping' => 'text: ' . $output,
            'sequence' => '- ' . $output,
            'flow' => '[' . $output . ']',
            default => $output,
        };
        $document = Yaml::parseDocument($source . "\n")->throwIfInvalid();
        $node = match ($placement) {
            'mapping' => $document->value->get('text'),
            'sequence', 'flow' => $document->value->get(0),
            default => $document->value,
        };

        $this->assertInstanceOf(Scalar::class, $node);
        $this->assertSame($value, $node->value, $source);
    }

    /**
     * Cover first-character separators, colons and safe continuation indicators.
     */
    public static function plainIndicators(): iterable
    {
        foreach (["-\na", "?\na", ":\na", "a:\nb", "a\n:\nb", "a\n-\nb", "a\n?\nb", '-text', '?text', ':text', 'https://example.test/path'] as $index => $value) {
            foreach (['root', 'mapping', 'sequence', 'flow'] as $placement) {
                yield $index . '-' . $placement => [$value, $placement];
            }
        }
    }

    #[DataProvider('foldedMarkers')]
    public function testWrappingCannotCreateRootDocumentMarkers(string $suffix, ScalarStyle $style): void
    {
        $value = str_repeat('ab ', 26) . $suffix;
        $context = new StringifyContext(Schema::core());
        $output = $context->string($value, $style);
        $document = Yaml::parseDocument($output . "\n")->throwIfInvalid();

        $this->assertSame($value, $document->value->value, $output);
    }

    /**
     * Cover marker tokens before text and physical breaks in each root flow style.
     */
    public static function foldedMarkers(): iterable
    {
        foreach (['--- tail', '... tail', "---\nnext", "...\nnext", '%YAML 1.2'] as $suffix) {
            foreach ([ScalarStyle::Plain, ScalarStyle::SingleQuoted, ScalarStyle::DoubleQuoted] as $style) {
                yield $suffix . '-' . $style->value => [$suffix, $style];
            }
        }
    }

    public function testIndentedMarkerTextStillUsesPlainStyle(): void
    {
        $value = str_repeat('ab ', 26) . '--- tail';
        $context = new StringifyContext(Schema::core());
        $context->indent = '  ';
        $context->depth = 2;
        $output = $context->string($value, ScalarStyle::Plain);

        $this->assertStringStartsWith('ab ', $output);
        $this->assertSame($value, Yaml::parseDocument('text: ' . $output . "\n")->throwIfInvalid()->value->get('text')->value);
    }

    public function testSchemaAndCompatibilityKeepAmbiguousStringsQuoted(): void
    {
        $context = new StringifyContext(Schema::core()->withCompatibility(Schema::yaml11()));

        foreach (['on', 'yes', '2026-09-13', 'true', '42'] as $value) {
            $this->assertSame('"' . $value . '"', $context->string($value));
        }

        $context = new StringifyContext(Schema::failsafe());
        $this->assertSame('true', $context->string('true'));
        $context = new StringifyContext(Schema::json());
        $output = $context->string('hello');
        $this->assertSame('"hello"', $output);
        $this->assertSame('hello', Yaml::parseDocument($output, new ParseOptions(schema: Schema::json()))->throwIfInvalid()->value->value);
    }

    public function testBlockCommentsAndKeepChompingRemainLocalToEachFormattingCall(): void
    {
        $context = new StringifyContext(Schema::core());
        $output = $context->string(
            "echo hello\n\n",
            ScalarStyle::Literal,
            " Script\n second line",
        );

        $this->assertStringStartsWith('|+ # Script  second line', $output);
        $this->assertTrue($context->commentConsumed);
        $this->assertTrue($context->chompKeep);
        $this->assertSame("echo hello\n\n", Yaml::parseDocument($output . "\n")->throwIfInvalid()->value->value);

        $context->string('hello');
        $this->assertFalse($context->commentConsumed);
        $this->assertFalse($context->chompKeep);
    }

    public function testCommentFormatterExceptionsPropagateUnchanged(): void
    {
        $exception = new RuntimeException('formatter failed');
        $context = new StringifyContext(Schema::core(), new DumpOptions(commentFormatter: static fn () => throw $exception));

        try {
            $context->string('hello', ScalarStyle::Literal, 'comment');
            $this->fail('The comment formatter must be called.');
        } catch (RuntimeException $actual) {
            $this->assertSame($exception, $actual);
        }
    }

    public function testJsonQuotingDisablesYamlEscapesAndPhysicalFolding(): void
    {
        $value = "\0 \n" . str_repeat('word ', 20);
        $context = new StringifyContext(Schema::core(), new DumpOptions(lineWidth: 10, doubleQuotedAsJson: true));
        $output = $context->string($value, ScalarStyle::DoubleQuoted);

        $this->assertStringNotContainsString("\n", $output);
        $this->assertSame($value, json_decode($output, flags: JSON_THROW_ON_ERROR));
    }

    public function testInvalidUtf8RequiresAnExplicitBinaryScalar(): void
    {
        $this->expectException(DumpException::class);
        $this->expectExceptionMessage('binary scalar');
        (new StringifyContext(Schema::core()))->string("\xff");
    }
}
