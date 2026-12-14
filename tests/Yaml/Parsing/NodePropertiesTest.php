<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Parsing;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Cst\BlockCollection;
use Hypervel\Yaml\Cst\Document;
use Hypervel\Yaml\Cst\FlowCollection;
use Hypervel\Yaml\Cst\FlowScalar;
use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\Cst\SourceToken;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\Severity;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Parsing\NodeProperties;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_column;
use function implode;
use function in_array;
use function iterator_to_array;
use function strlen;

class NodePropertiesTest extends TestCase
{
    public function testResolvesPropertiesFromTheDocumentSyntaxTree(): void
    {
        $tokens = iterator_to_array((new Parser)->parse("--- &root !!str # note\r\n\r\ntext\n"));
        $document = $tokens[0];
        $this->assertInstanceOf(Document::class, $document);
        $properties = NodeProperties::resolve($document->start, TokenType::DocumentStart, $document->value, $document->offset, startOnNewline: true);

        $this->assertSame(4, $properties->start);
        $this->assertSame(26, $properties->end);
        $this->assertSame($document->value->offset, $properties->end);
        $this->assertSame('&root', $properties->anchor->source);
        $this->assertSame('!!str', $properties->tag->source);
        $this->assertSame($document->start[0], $properties->found);
        $this->assertSame(24, $properties->newlineAfterProperty->offset);
        $this->assertTrue($properties->hasNewline);
        $this->assertFalse($properties->spaceBefore);
        $this->assertSame(" note\r\n", $properties->comment);
    }

    public function testEmptyPropertiesUseTheSuppliedOffset(): void
    {
        $properties = NodeProperties::resolve([], TokenType::ExplicitKeyIndicator, null, 17);

        $this->assertSame(17, $properties->start);
        $this->assertSame(17, $properties->end);
        $this->assertNull($properties->anchor);
        $this->assertNull($properties->tag);
        $this->assertNull($properties->found);
        $this->assertFalse($properties->hasNewline);
    }

    #[DataProvider('commentLines')]
    public function testRetainsCommentsAndBlankLineIntent(array $source, string $comment, bool $spaceBefore): void
    {
        $properties = NodeProperties::resolve($this->tokens($source), TokenType::ExplicitKeyIndicator, null, 0, startOnNewline: true);

        $this->assertSame($comment, $properties->comment);
        $this->assertSame($spaceBefore, $properties->spaceBefore);
    }

    /**
     * Provide comment text and physical line breaks with distinct attachment rules.
     */
    public static function commentLines(): iterable
    {
        yield 'blank line before node' => [["\n"], '', true];
        yield 'blank line before comment' => [["\r", '# note'], ' note', true];
        yield 'empty comment after zero' => [['#0', "\r\n", '#'], "0\r\n ", false];
        yield 'blank line between comments' => [['# first', "\n", "\n", '# last'], " first\n\n last", false];
    }

    public function testNewlineAfterSequenceIndicatorDoesNotAddBlankLineIntent(): void
    {
        $properties = NodeProperties::resolve($this->tokens(['-', "\n"]), TokenType::SequenceItemIndicator, null, 0, startOnNewline: true);

        $this->assertNotNull($properties->found);
        $this->assertTrue($properties->hasNewline);
        $this->assertFalse($properties->spaceBefore);
    }

    #[DataProvider('invalidProperties')]
    public function testReportsInvalidPropertiesAndRetainsTheirBoundaries(array $source, TokenType $indicator, bool $flow, array $codes): void
    {
        $errors = [];
        $tokens = $this->tokens($source);
        $properties = NodeProperties::resolve($tokens, $indicator, null, 0, startOnNewline: true, flow: $flow, onError: static function (Diagnostic $diagnostic) use (&$errors): void {
            $errors[] = $diagnostic;
        });

        $this->assertSame($codes, array_column($errors, 'code'));
        $this->assertSame(strlen(implode('', $source)), $properties->end);

        foreach ($errors as $error) {
            $this->assertGreaterThanOrEqual(0, $error->range[0]);
            $this->assertLessThanOrEqual($properties->end, $error->range[1]);
        }

        if (in_array('MULTIPLE_ANCHORS', $codes, true)) {
            $this->assertSame('&last', $properties->anchor->source);
        }

        if (in_array('MULTIPLE_TAGS', $codes, true)) {
            $this->assertSame('!!int', $properties->tag->source);
        }
    }

    /**
     * Provide malformed source properties handled by all composer callers.
     */
    public static function invalidProperties(): iterable
    {
        yield 'multiple anchors' => [['&first', ' ', '&last'], TokenType::DocumentStart, false, ['MULTIPLE_ANCHORS']];
        yield 'multiple tags' => [['!!str', ' ', '!!int'], TokenType::DocumentStart, false, ['MULTIPLE_TAGS']];
        yield 'unseparated properties' => [['&first', '!!str'], TokenType::DocumentStart, false, ['MISSING_CHAR']];
        yield 'properties before indicator' => [['&first', ' ', '?'], TokenType::ExplicitKeyIndicator, false, ['BAD_PROP_ORDER']];
        yield 'repeated indicator' => [['?', ' ', '?'], TokenType::ExplicitKeyIndicator, false, ['UNEXPECTED_TOKEN']];
        yield 'unseparated comment' => [[':', '# note'], TokenType::MapValueIndicator, false, ['MISSING_CHAR']];
        yield 'repeated comma' => [[',', ','], TokenType::ExplicitKeyIndicator, true, ['UNEXPECTED_TOKEN']];
        yield 'block comma' => [[','], TokenType::ExplicitKeyIndicator, false, ['UNEXPECTED_TOKEN']];
        yield 'unexpected delimiter' => [['}'], TokenType::ExplicitKeyIndicator, true, ['UNEXPECTED_TOKEN']];
        yield 'tab before property' => [["\t", '&anchor'], TokenType::ExplicitKeyIndicator, false, ['TAB_AS_INDENT']];
    }

    public function testRequiresSeparationFromTheFollowingNode(): void
    {
        $tag = new SourceToken(TokenType::Tag, 0, 0, '!!str');
        $next = new FlowScalar(TokenType::SingleQuotedScalar, 5, 0, "'text'");
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Tags and anchors must be separated');

        NodeProperties::resolve([$tag], TokenType::DocumentStart, $next, 0);
    }

    public function testEmptyScalarAndFlowCommaNeedNoAdditionalSeparation(): void
    {
        $tag = new SourceToken(TokenType::Tag, 0, 0, '!!str');
        $empty = new FlowScalar(TokenType::Scalar, 5, 0, '');
        $comma = new SourceToken(TokenType::Comma, 5, 0, ',');

        $this->assertSame($tag, NodeProperties::resolve([$tag], TokenType::DocumentStart, $empty, 0)->tag);
        $this->assertSame($tag, NodeProperties::resolve([$tag], TokenType::ExplicitKeyIndicator, $comma, 0, flow: true)->tag);
        $this->assertSame($comma, NodeProperties::resolve([$tag, $comma], TokenType::ExplicitKeyIndicator, null, 0, flow: true)->comma);
    }

    public function testTabBeforeBlockCollectionIsIndentationEvenAfterAnIndicator(): void
    {
        $next = new BlockCollection(TokenType::BlockMap, 2, 0);
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Tabs are not allowed as indentation.');

        NodeProperties::resolve($this->tokens([':', "\t"]), TokenType::MapValueIndicator, $next, 0);
    }

    public function testTabsBeforeCommentsAndRootFlowCollectionsAreNotBlockIndentation(): void
    {
        $next = new FlowCollection(1, 0, new SourceToken(TokenType::FlowSequenceStart, 1, 0, '['));
        $flow = NodeProperties::resolve($this->tokens(["\t"]), TokenType::DocumentStart, $next, 0, parentIndent: 0, startOnNewline: true);
        $comment = NodeProperties::resolve($this->tokens(["\t", '# note', "\n"]), TokenType::ExplicitKeyIndicator, null, 0, parentIndent: 0, startOnNewline: true);

        $this->assertSame(1, $flow->end);
        $this->assertSame(' note', $comment->comment);
    }

    public function testAmbiguousAnchorReportsAWarningAtItsTrailingColon(): void
    {
        $diagnostics = [];
        $properties = NodeProperties::resolve($this->tokens(['&anchor:']), TokenType::DocumentStart, null, 0, onError: static function (Diagnostic $diagnostic) use (&$diagnostics): void {
            $diagnostics[] = $diagnostic;
        });

        $this->assertSame('&anchor:', $properties->anchor->source);
        $this->assertCount(1, $diagnostics);
        $this->assertSame(Severity::Warning, $diagnostics[0]->severity);
        $this->assertSame('BAD_ALIAS', $diagnostics[0]->code);
        $this->assertSame([7, 8], $diagnostics[0]->range);
    }

    public function testPropagatesDiagnosticCallbackExceptions(): void
    {
        $exception = new RuntimeException('Application diagnostic handler failed.');

        try {
            NodeProperties::resolve($this->tokens([',']), TokenType::DocumentStart, null, 0, onError: static fn () => throw $exception);
            $this->fail('The diagnostic callback exception was not propagated.');
        } catch (RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }
    }

    /**
     * Build source tokens with consecutive byte offsets.
     *
     * @param list<string> $source
     * @return list<SourceToken>
     */
    private function tokens(array $source): array
    {
        $tokens = [];
        $offset = 0;

        foreach ($source as $lexeme) {
            $tokens[] = new SourceToken(TokenType::fromLexeme($lexeme), $offset, 0, $lexeme);
            $offset += strlen($lexeme);
        }

        return $tokens;
    }
}
