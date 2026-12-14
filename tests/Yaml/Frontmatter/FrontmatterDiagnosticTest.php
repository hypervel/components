<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Frontmatter;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Exceptions\ConversionException;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Frontmatter;
use Hypervel\Yaml\Options\ConversionOptions;
use Hypervel\Yaml\Position;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use LogicException;

use function substr;

class FrontmatterDiagnosticTest extends TestCase
{
    public function testTranslatesSyntaxAndDuplicateKeyDiagnosticsToHostFileCoordinates(): void
    {
        // UTF-8 BOM (3) + "---\n" (4) = yamlStartOffset 7, yamlStartLine 2.
        $source = "\xEF\xBB\xBF---\nemoji: 🚀\ntitle: First\ntitle: Second\n---\nBody\n";
        $parts = Frontmatter::split($source);

        try {
            $parts->metadata();
            $this->fail('Expected ParseException for duplicate key.');
        } catch (ParseException $exception) {
            $diagnostic = $exception->diagnostic;
            $this->assertSame('DUPLICATE_KEY', $diagnostic->code);
            $this->assertSame(4, $diagnostic->position?->line);
            $this->assertSame(1, $diagnostic->position?->column);
            $this->assertSame(1, $diagnostic->position?->utf16Column);
            $this->assertNotNull($diagnostic->range);
            $this->assertSame('title', substr($source, $diagnostic->range[0], $diagnostic->range[1] - $diagnostic->range[0]));
            $this->assertStringContainsString('title: Second', $diagnostic->excerpt);
        }

        // Multibyte / supplementary character (emoji = 2 UTF-16 code units) column accuracy on syntax error.
        $emojiSource = "---\na: 🚀\nb: '🚀' [bad\n---\nBody";

        try {
            Frontmatter::parse($emojiSource);
            $this->fail('Expected ParseException for syntax error after emoji.');
        } catch (ParseException $exception) {
            $diagnostic = $exception->diagnostic;
            $this->assertSame(3, $diagnostic->position?->line);
            $this->assertGreaterThan($diagnostic->position?->column, $diagnostic->position?->utf16Column);
        }
    }

    public function testTranslatesMultipleDocumentsAndNonMappingRootDiagnostics(): void
    {
        try {
            Frontmatter::parse("---\nfirst: 1\n...\nsecond: 2\n---\nBody");
            $this->fail('Expected ParseException for multiple YAML documents inside header.');
        } catch (ParseException $exception) {
            $this->assertSame('MULTIPLE_DOCS', $exception->diagnostic->code);
            $this->assertSame(4, $exception->diagnostic->position?->line);
        }

        $nonMapping = "\xEF\xBB\xBF---\n# comment\n- item\n---\nBody";

        try {
            Frontmatter::parse($nonMapping);
            $this->fail('Expected ParseException for sequence root.');
        } catch (ParseException $exception) {
            $diagnostic = $exception->diagnostic;
            $this->assertSame('NON_MAPPING_ROOT', $diagnostic->code);
            $this->assertSame(3, $diagnostic->position?->line);
            $this->assertSame(1, $diagnostic->position?->column);
            $this->assertNotNull($diagnostic->range);
            $this->assertSame("- item\n", substr($nonMapping, $diagnostic->range[0], $diagnostic->range[1] - $diagnostic->range[0]));
        }
    }

    public function testReportsWholeHeaderHostRangeForMalformedUtf8AndUtf16Utf32Boms(): void
    {
        $cases = [
            'malformed utf8' => "\xEF\xBB\xBF---\nx: \xFF\n---\nBody",
            'utf16be bom' => "---\n\xFE\xFFa: 1\n---\nBody",
            'utf16le bom' => "---\n\xFF\xFEa: 1\n---\nBody",
            'utf32be bom' => "---\n\x00\x00\xFE\xFFa: 1\n---\nBody",
            'utf32le bom' => "---\n\xFF\xFE\x00\x00a: 1\n---\nBody",
        ];

        foreach ($cases as $label => $source) {
            $parts = Frontmatter::split($source);

            try {
                $parts->parseDocument();
                $this->fail("Expected ParseException for {$label}.");
            } catch (ParseException $exception) {
                $diagnostic = $exception->diagnostic;
                $this->assertSame('INVALID_ENCODING', $diagnostic->code, $label);
                $this->assertSame([$parts->yamlStartOffset, $parts->yamlEndOffset], $diagnostic->range, $label);
                $this->assertSame(2, $diagnostic->position?->line, $label);
                $this->assertSame(1, $diagnostic->position?->column, $label);
                $this->assertSame(1, $diagnostic->position?->utf16Column, $label);
                $this->assertSame('', $diagnostic->excerpt, $label);

                if ($label === 'malformed utf8') {
                    $this->assertInstanceOf(ParseException::class, $exception->getPrevious());
                }
            }
        }
    }

    public function testShiftsConversionExceptionRangeToHostByteOffsets(): void
    {
        $source = "\xEF\xBB\xBF---\ntitle: Ok\nbad: !custom value\n---\nBody";

        try {
            Frontmatter::parse($source);
            $this->fail('Expected ConversionException for unknown tag.');
        } catch (ConversionException $exception) {
            $this->assertNotNull($exception->range);
            $this->assertSame('value', substr($source, $exception->range[0], $exception->range[1] - $exception->range[0]));
            $this->assertStringContainsString("At byte offset {$exception->range[0]}.", $exception->getMessage());
        }

        $collision = "---\n0: first\n\"0\": second\n---\nBody";

        try {
            Frontmatter::parse($collision);
            $this->fail('Expected ConversionException for colliding integer and string keys.');
        } catch (ConversionException $exception) {
            $this->assertSame([4, 25], $exception->range);
            $this->assertStringContainsString('at byte 4', $exception->getMessage());
            $this->assertStringContainsString('at byte 13', $exception->getMessage());
            $this->assertStringContainsString('At byte offset 4.', $exception->getMessage());
        }

        try {
            Frontmatter::parse(
                "---\ntitle: Ok\n---\nBody",
                conversion: new ConversionOptions(reviver: static fn (mixed $key, mixed $value): mixed => $key === 'title' ? Yaml::parse('!other value') : $value),
            );
            $this->fail('Expected ConversionException from reviver to propagate unchanged.');
        } catch (ConversionException $exception) {
            $this->assertSame([7, 12], $exception->range);
            $this->assertStringContainsString('At byte offset 7.', $exception->getMessage());
        }
    }

    public function testParseDocumentKeepsHeaderRelativeRangesWhilePartsTranslatesCoordinates(): void
    {
        $source = "\xEF\xBB\xBF---\nfirst: 1\nsecond: 🚀\n---\nBody";
        $parts = Frontmatter::split($source);
        $document = $parts->parseDocument();

        $this->assertNotNull($document);
        $second = $document->get('second');
        $this->assertNotNull($second);
        $this->assertNotNull($second->range);

        $yamlPosition = $document->positionAt($second->range[0]);
        $this->assertSame(2, $yamlPosition->line);
        $this->assertSame('🚀', substr($parts->rawYaml() ?? '', $second->range[0], $second->range[1] - $second->range[0]));

        $hostOffset = $parts->hostOffset($second->range[0]);
        $this->assertSame('🚀', substr($source, $hostOffset, $second->range[1] - $second->range[0]));

        $hostPosition = $parts->hostPosition($yamlPosition);
        $this->assertSame(3, $hostPosition->line);
        $this->assertSame($yamlPosition->column, $hostPosition->column);
        $this->assertSame($yamlPosition->utf16Column, $hostPosition->utf16Column);

        $bareDiagnostic = new Diagnostic('CUSTOM', 'Custom warning.', [$second->range[0], $second->range[1]]);
        $translated = $parts->hostDiagnostic($bareDiagnostic);
        $this->assertSame([$hostOffset, $parts->hostOffset($second->range[1])], $translated->range);
        $this->assertSame(3, $translated->position?->line);
        $this->assertSame($yamlPosition->column, $translated->position?->column);
        $this->assertStringContainsString('second: 🚀', $translated->excerpt);

        $noRange = $parts->hostDiagnostic(new Diagnostic('PLAIN', 'No location.'));
        $this->assertNull($noRange->range);
        $this->assertNull($noRange->position);
    }

    public function testRejectsOutOfBoundsOffsetsAndTranslationWithoutFrontmatter(): void
    {
        $parts = Frontmatter::split("---\na: 1\n---\nBody");

        try {
            $parts->hostOffset(-1);
            $this->fail('Expected InvalidArgumentException for negative offset.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $parts->hostOffset(999);
            $this->fail('Expected InvalidArgumentException for offset past header end.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $headerless = Frontmatter::split("No header\n");

        foreach ([
            static fn (): mixed => $headerless->hostOffset(0),
            static fn (): mixed => $headerless->hostPosition(new Position(1, 1, 1)),
            static fn (): mixed => $headerless->hostDiagnostic(new Diagnostic('ERR', 'Oops')),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected LogicException without frontmatter.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
