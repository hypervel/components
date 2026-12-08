<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Frontmatter;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Enums\VisitAction;
use Hypervel\Yaml\Exceptions\ConversionException;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Frontmatter;
use Hypervel\Yaml\Frontmatter\Delimiters;
use Hypervel\Yaml\Nodes\Set;
use Hypervel\Yaml\Options\ConversionOptions;
use Hypervel\Yaml\Options\ParseOptions;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function strlen;

class FrontmatterParseTest extends TestCase
{
    public function testSplitsAndParsesStandardHeaderWithLfCrlfAndLoneCr(): void
    {
        foreach (["\n", "\r\n", "\r"] as $newline) {
            $source = "---{$newline}title: Intro{$newline}draft: false{$newline}---{$newline}# Hello{$newline}";
            $parts = Frontmatter::split($source);

            $this->assertTrue($parts->hasFrontmatter());
            $this->assertTrue(Frontmatter::has($source));
            $this->assertSame("title: Intro{$newline}draft: false{$newline}", $parts->rawYaml());
            $this->assertSame(['title' => 'Intro', 'draft' => false], $parts->metadata());
            $this->assertSame(['title' => 'Intro', 'draft' => false], Frontmatter::parse($source));
            $this->assertSame("# Hello{$newline}", $parts->body());
            $this->assertSame("# Hello{$newline}", Frontmatter::strip($source));
            $this->assertSame(2, $parts->yamlStartLine);
            $this->assertSame(3 + strlen($newline), $parts->yamlStartOffset);
            $this->assertSame(5, $parts->bodyStartLine);
            $this->assertSame(strlen($source) - strlen("# Hello{$newline}"), $parts->bodyStartOffset);
        }
    }

    public function testHandlesClosingDelimiterAtEofWithoutTrailingNewline(): void
    {
        $source = "---\ntitle: Minimal\n---";
        $parts = Frontmatter::split($source);

        $this->assertTrue($parts->hasFrontmatter());
        $this->assertSame("title: Minimal\n", $parts->rawYaml());
        $this->assertSame(['title' => 'Minimal'], $parts->metadata());
        $this->assertSame('', $parts->body());
        $this->assertSame(3, $parts->bodyStartLine);
        $this->assertSame(strlen($source), $parts->bodyStartOffset);
    }

    public function testHandlesOptionalLeadingUtf8BomWithExactOffsets(): void
    {
        $source = "\xEF\xBB\xBF---\r\ntitle: Café\r\n---\r\n\r\nBody";
        $parts = Frontmatter::split($source);

        $this->assertTrue($parts->hasFrontmatter());
        $this->assertSame(2, $parts->yamlStartLine);
        $this->assertSame(8, $parts->yamlStartOffset);
        $this->assertSame(22, $parts->yamlEndOffset);
        $this->assertSame(4, $parts->bodyStartLine);
        $this->assertSame(27, $parts->bodyStartOffset);
        $this->assertSame(['title' => 'Café'], $parts->metadata());
        $this->assertSame("\r\nBody", $parts->body());
    }

    public function testAllowsTrailingHorizontalWhitespaceOnDelimiterLines(): void
    {
        $source = "---   \t\ntitle: Hi\n---\t  \nBody";
        $parts = Frontmatter::split($source);

        $this->assertTrue($parts->hasFrontmatter());
        $this->assertSame(['title' => 'Hi'], $parts->metadata());
        $this->assertSame('Body', $parts->body());
    }

    public function testKeepsIndentedDashesLongerRunsAndTrailingTextAsYamlContent(): void
    {
        $source = "---\nblock: |\n  ---\n  content\nextra: |\n  ----\n  --- extra\n---\nBody\n";
        $parts = Frontmatter::split($source);

        $this->assertTrue($parts->hasFrontmatter());
        $this->assertSame([
            'block' => "---\ncontent\n",
            'extra' => "----\n--- extra\n",
        ], $parts->metadata());
        $this->assertSame("Body\n", $parts->body());

        $columnZeroSource = "---\n----: long\nmid: foo---bar\n--- extra: text\n---\nBody\n";
        $columnZeroParts = Frontmatter::split($columnZeroSource);
        $this->assertTrue($columnZeroParts->hasFrontmatter());
        $this->assertSame("----: long\nmid: foo---bar\n--- extra: text\n", $columnZeroParts->rawYaml());
        $this->assertSame("Body\n", $columnZeroParts->body());
        $this->assertSame(6, $columnZeroParts->bodyStartLine);
    }

    public function testUnclosedOpeningDelimiterAndBareOpenerLeaveSourceIntact(): void
    {
        foreach (["---\ntitle: Unclosed\nBody", '---', "---   \t", "\xEF\xBB\xBF---\nNo closer"] as $source) {
            $parts = Frontmatter::split($source);

            $this->assertFalse($parts->hasFrontmatter());
            $this->assertFalse(Frontmatter::has($source));
            $this->assertNull($parts->rawYaml());
            $this->assertNull($parts->yamlStartLine);
            $this->assertNull($parts->yamlStartOffset);
            $this->assertNull($parts->yamlEndOffset);
            $this->assertSame(1, $parts->bodyStartLine);
            $this->assertSame(0, $parts->bodyStartOffset);
            $this->assertSame($source, $parts->body());
            $this->assertSame($source, Frontmatter::strip($source));
            $this->assertSame([], $parts->metadata());
            $this->assertNull($parts->parseDocument());
        }
    }

    public function testIgnoresMidDocumentThematicBreaksAndEmbeddedFrontmatterExamples(): void
    {
        $source = "# Intro\n\n---\n\n```md\n---\ntitle: Example\n---\n```\n";
        $parts = Frontmatter::split($source);

        $this->assertFalse($parts->hasFrontmatter());
        $this->assertSame($source, $parts->body());
        $this->assertSame([], $parts->metadata());
    }

    public function testPreservesIntentionalBlankLinesImmediatelyAfterClosingDelimiter(): void
    {
        $source = "---\ntitle: Guide\n---\n\n\n# Heading\n";
        $parts = Frontmatter::split($source);

        $this->assertSame("\n\n# Heading\n", $parts->body());
        $this->assertSame("\n\n# Heading\n", Frontmatter::strip($source));
    }

    public function testHasAndStripSucceedEvenWhenYamlHeaderIsMalformed(): void
    {
        $source = "---\ntitle: [unclosed\n---\nBody\n";

        $this->assertTrue(Frontmatter::has($source));
        $this->assertSame("Body\n", Frontmatter::strip($source));
        $this->assertSame("title: [unclosed\n", Frontmatter::split($source)->rawYaml());
    }

    #[DataProvider('emptyMappingHeaderProvider')]
    public function testEmptyWhitespaceCommentOnlyAndEmptyMappingHeadersReturnEmptyArray(string $source, string $expectedRawYaml): void
    {
        $parts = Frontmatter::split($source);

        $this->assertTrue($parts->hasFrontmatter());
        $this->assertSame($expectedRawYaml, $parts->rawYaml());
        $this->assertSame([], $parts->metadata());
        $this->assertSame("Body\n", $parts->body());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function emptyMappingHeaderProvider(): array
    {
        return [
            'empty block' => ["---\n---\nBody\n", ''],
            'whitespace only' => ["---\n   \n\t\n---\nBody\n", "   \n\t\n"],
            'comment only' => ["---\n# just a comment\n---\nBody\n", "# just a comment\n"],
            'empty mapping' => ["---\n{}\n---\nBody\n", "{}\n"],
        ];
    }

    public function testAcceptsSequentialIntegerKeyedMapping(): void
    {
        $source = "---\n0: first\n1: second\n---\nBody";

        $this->assertSame([0 => 'first', 1 => 'second'], Frontmatter::parse($source));
    }

    public function testSyntaxErrorsTakePrecedenceOverRootClassification(): void
    {
        try {
            Frontmatter::parse("---\n%YAML 1.2\n---\nBody");
            $this->fail('Expected ParseException for directive-only header.');
        } catch (ParseException $exception) {
            $this->assertSame('MISSING_CHAR', $exception->diagnostic->code);
        }

        try {
            Frontmatter::parse("---\n*missing\n---\nBody");
            $this->fail('Expected ParseException for unresolved root alias.');
        } catch (ParseException $exception) {
            $this->assertSame('BAD_ALIAS', $exception->diagnostic->code);
        }
    }

    #[DataProvider('nonMappingRootProvider')]
    public function testRejectsNonMappingRoots(string $yaml, int $expectedLine): void
    {
        $source = "---\n{$yaml}\n---\nBody";

        try {
            Frontmatter::parse($source);
            $this->fail('Expected ParseException for non-mapping root.');
        } catch (ParseException $exception) {
            $this->assertSame('NON_MAPPING_ROOT', $exception->diagnostic->code);
            $this->assertSame($expectedLine, $exception->diagnostic->position?->line);
        }
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function nonMappingRootProvider(): array
    {
        return [
            'empty sequence' => ['[]', 2],
            'sequence' => ['- first', 2],
            'block set' => ["!!set\n? red\n? blue", 3],
            'flow set' => ['!!set {red: null}', 2],
            'explicit null' => ['null', 2],
            'tilde null' => ['~', 2],
            'explicit null tag' => ['!!null', 2],
            'anchored null' => ['&empty', 2],
            'string scalar' => ['hello', 2],
            'integer scalar' => ['42', 2],
        ];
    }

    public function testParseDocumentExposesSetUnrestrictedValuesObjectsAndRootRevivers(): void
    {
        $setDocument = Frontmatter::split("---\n!!set\n? red\n? blue\n---\nBody")->parseDocument();

        $this->assertNotNull($setDocument);
        $this->assertInstanceOf(Set::class, $setDocument->value);
        $this->assertSame(['red', 'blue'], $setDocument->toNative());

        $scalarDocument = Frontmatter::split("---\nhello\n---\nBody")->parseDocument();

        $this->assertNotNull($scalarDocument);
        $this->assertSame('hello', $scalarDocument->toNative());

        $mappingDocument = Frontmatter::split("---\ntitle: Guide\n---\nBody")->parseDocument();

        $this->assertNotNull($mappingDocument);
        $object = $mappingDocument->toNative(new ConversionOptions(associative: false));
        $this->assertInstanceOf(stdClass::class, $object);
        $this->assertSame('Guide', $object->title);
    }

    public function testRejectsNonAssociativeConversionAndNonArrayRootReviverInMetadata(): void
    {
        $parts = Frontmatter::split("---\ntitle: Guide\n---\nBody");

        try {
            $parts->metadata(conversion: new ConversionOptions(associative: false));
            $this->fail('Expected InvalidArgumentException for associative: false.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('associative', $exception->getMessage());
        }

        try {
            $parts->metadata(conversion: new ConversionOptions(reviver: static fn (mixed $key, mixed $value): mixed => $key === null ? 'scalar' : $value));
            $this->fail('Expected ConversionException for non-array root reviver.');
        } catch (ConversionException $exception) {
            $this->assertSame([4, 17], $exception->range);
        }

        try {
            $parts->metadata(conversion: new ConversionOptions(reviver: static fn (mixed $key, mixed $value): mixed => $key === null ? VisitAction::Remove : $value));
            $this->fail('Expected ConversionException for removed root.');
        } catch (ConversionException $exception) {
            $this->assertSame([4, 17], $exception->range);
        }
    }

    public function testPropagatesUnknownTagConversionAndDepthLimitExceptions(): void
    {
        $this->expectException(ConversionException::class);
        Frontmatter::parse("---\nobject: !php/object 'O:8:\"stdClass\":0:{}'\n---\nBody");
    }

    public function testPropagatesParseAndConversionDepthLimitExceptions(): void
    {
        $source = "---\na:\n  b:\n    c: 1\n---\nBody";

        try {
            Frontmatter::parse($source, new ParseOptions(maxDepth: 2));
            $this->fail('Expected ParseException for parser depth limit.');
        } catch (ParseException $exception) {
            $this->assertSame('DEPTH_LIMIT_EXCEEDED', $exception->diagnostic->code);
            $this->assertSame(4, $exception->diagnostic->position?->line);
            $this->assertSame([16, 16], $exception->diagnostic->range);
            $this->assertInstanceOf(ParseException::class, $exception->getPrevious());
        }

        $this->expectException(DepthLimitException::class);
        Frontmatter::parse($source, conversion: new ConversionOptions(maxDepth: 2));
    }

    public function testSupportsCustomDelimiters(): void
    {
        $tilde = Frontmatter::split("~~~\ntitle: Tilde\n~~~\nBody", new Delimiters('~~~'));
        $this->assertSame(['title' => 'Tilde'], $tilde->metadata());
        $this->assertSame('Body', $tilde->body());

        $yamlFence = Frontmatter::split("---\ntitle: Yaml\n...\nBody", new Delimiters('---', '...'));
        $this->assertSame(['title' => 'Yaml'], $yamlFence->metadata());
        $this->assertSame('Body', $yamlFence->body());

        $commentFence = Frontmatter::split("/*---\ntitle: Comment\n---*/\nBody", new Delimiters('/*---', '---*/'));
        $this->assertSame(['title' => 'Comment'], $commentFence->metadata());
        $this->assertSame('Body', $commentFence->body());
    }
}
