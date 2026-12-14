<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Cst;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Cst\BlockScalar;
use Hypervel\Yaml\Cst\Document;
use Hypervel\Yaml\Cst\FlowScalar;
use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\Cst\ScalarTokens;
use Hypervel\Yaml\Cst\SourceToken;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_key_last;
use function iterator_to_array;

class ScalarTokensTest extends TestCase
{
    public function testCreationDoesNotResolveNumericOrBooleanSpellings(): void
    {
        $plain = ScalarTokens::create('true');
        $quoted = ScalarTokens::create('true', style: ScalarStyle::SingleQuoted);

        $this->assertSame("true\n", $plain->toSource());
        $this->assertSame('true', $plain->resolve()['value']);
        $this->assertTrue(Yaml::parse($plain->toSource()));
        $this->assertSame('true', Yaml::parse($quoted->toSource()));
        $this->assertSame(-1, $plain->offset);
        $this->assertSame(0, $plain->indent);
    }

    #[DataProvider('rootMarkers')]
    public function testRootMarkersRemainScalarContent(string $value): void
    {
        $token = ScalarTokens::create($value);

        $this->assertSame($value, $token->resolve()['value']);
        $this->assertSame($value, Yaml::parse($token->toSource()));
    }

    /**
     * Cover both document boundary spellings and marker-prefixed content.
     */
    public static function rootMarkers(): array
    {
        return [['---'], ['...'], ["--- content\nnext"]];
    }

    #[DataProvider('placements')]
    public function testReplacementPreservesTextAcrossScalarStylesAndPlacements(string $source, array $path, int $parentIndent): void
    {
        foreach ([" leading\n", "first\nsecond", "\n  indented\nlast\n\n", '---', "line\0end"] as $value) {
            foreach (ScalarStyle::cases() as $style) {
                $document = $this->document($source);
                $document->visit(function ($item) use ($value, $style, $parentIndent): void {
                    if (($item->value instanceof FlowScalar || $item->value instanceof BlockScalar)
                        && $item->value->resolve()['value'] === 'old') {
                        $original = $item->value;
                        $item->value = ScalarTokens::replace($original, $value, indent: $parentIndent + 2, parentIndent: $parentIndent, style: $style);
                        $this->assertSame($value, $item->value->resolve()['value']);
                        $this->assertSame('old', $original->resolve()['value']);
                        $this->assertSame($original->offset, $item->value->offset);
                        $this->assertSame($item->value instanceof BlockScalar ? $parentIndent : $original->indent, $item->value->indent);
                    }
                });
                $output = $document->toSource();
                $parsed = Yaml::parseDocument($output)->throwIfInvalid();
                $this->assertSame($value, $parsed->get($path)->value, $output);
            }
        }
    }

    /**
     * Exercise flow and block tokens in root, mapping and sequence positions.
     */
    public static function placements(): array
    {
        return [
            'root' => ["old\n", [], 0],
            'mapping' => ["key: old # retained\n", ['key'], 0],
            'sequence' => ["- old # retained\n", [0], 0],
            'nested block sequence' => ["items:\n  - |-\n    old\n", ['items', 0], 2],
            'nested block mapping' => ["outer:\n  key: >-\n    old\n", ['outer', 'key'], 2],
            'nested quoted mapping' => ["outer:\n    key: 'old'\n", ['outer', 'key'], 4],
        ];
    }

    public function testReplacementRetainsStyleAndOwnsItsTrivia(): void
    {
        $original = $this->document("'old' # retained\n")->value;
        $before = $original->toSource();
        $replacement = ScalarTokens::replace($original, 'new');

        $this->assertSame(TokenType::SingleQuotedScalar, $replacement->type);
        $this->assertSame(' retained', $replacement->resolve()['comment']);
        $this->assertNotSame($original->end[0], $replacement->end[0]);
        $replacement->end[0]->source = "\t";
        $this->assertSame($before, $original->toSource());

        $block = ScalarTokens::replace($original, "new\n", style: ScalarStyle::Literal);
        $this->assertSame(' retained', $block->resolve()['comment']);
        $flow = ScalarTokens::replace($block, 'last', style: ScalarStyle::Plain);
        $this->assertSame(' retained', $flow->resolve()['comment']);
        $this->assertSame('last', $flow->resolve()['value']);
        $this->assertNotSame($block->properties[1], $flow->end[0]);
        $this->assertSame($before, $original->toSource());
    }

    public function testCreationRetainsSuppliedTriviaWithoutSharingIt(): void
    {
        $end = [new SourceToken(TokenType::Space, 5, 0, ' '), new SourceToken(TokenType::Comment, 6, 0, '# retained')];
        $token = ScalarTokens::create('new', offset: 2, end: $end, style: ScalarStyle::Literal);

        $this->assertSame(2, $token->offset);
        $this->assertSame(TokenType::Newline, $token->properties[array_key_last($token->properties)]->type);
        $this->assertSame('new', $token->resolve()['value']);
        $this->assertSame(' retained', $token->resolve()['comment']);
        $this->assertNotSame($end[0], $token->properties[1]);
        $this->assertSame('plain', ScalarTokens::create('plain', end: [])->toSource());
    }

    public function testCreatingImplicitKeysAndFlowValuesUsesCompatibleScalarStyles(): void
    {
        $key = ScalarTokens::create("two\nlines", implicitKey: true, style: ScalarStyle::Literal, end: []);
        $flow = ScalarTokens::create("[a, b]\n", inFlow: true, style: ScalarStyle::Folded, end: []);

        $this->assertInstanceOf(FlowScalar::class, $key);
        $this->assertInstanceOf(FlowScalar::class, $flow);
        $this->assertSame(["two\nlines" => 'value'], Yaml::parse($key->toSource() . ": value\n"));
        $this->assertSame(["[a, b]\n"], Yaml::parse('[' . $flow->toSource() . "]\n"));
    }

    #[DataProvider('collections')]
    public function testReplacingCollectionsDiscardsTheirDelimitersAndContents(string $source): void
    {
        $document = $this->document($source);
        $original = $document->value;
        $document->value = ScalarTokens::replace($original, 'replacement');

        $this->assertSame('replacement', Yaml::parse($document->toSource()));
        $this->assertSame($source, $original->toSource());
    }

    /**
     * Cover collection-specific suffixes and block collection newline creation.
     */
    public static function collections(): array
    {
        return [["[one, two] # retained\n"], ["{key: value} # retained\n"], ["- one\n- two\n"], ["key: value\n"]];
    }

    public function testLargeIndentationStepsUseQuotesWhenAnIndicatorCannotRepresentThem(): void
    {
        $token = ScalarTokens::create(" leading\n", indent: 10, style: ScalarStyle::Literal);

        $this->assertInstanceOf(FlowScalar::class, $token);
        $this->assertSame(" leading\n", $token->resolve()['value']);
        $this->assertSame(" leading\n", Yaml::parse($token->toSource()));
    }

    public function testInvalidPlacementFailsBeforeFormatting(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ScalarTokens::create('text', indent: 2, parentIndent: 2);
    }

    /**
     * Parse one source document without applying a schema.
     */
    private function document(string $source): Document
    {
        return iterator_to_array((new Parser)->parse($source))[0];
    }
}
