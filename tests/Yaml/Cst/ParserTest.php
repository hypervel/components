<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Cst;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Cst\BlockCollection;
use Hypervel\Yaml\Cst\Document;
use Hypervel\Yaml\Cst\FlowCollection;
use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Parsing\Lexer;
use Hypervel\Yaml\Parsing\LineCounter;
use Hypervel\Yaml\Position;
use Hypervel\Yaml\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;
use WeakReference;

use function array_map;
use function implode;
use function iterator_to_array;
use function strlen;
use function strpos;

class ParserTest extends TestCase
{
    public function testBuildsTypedMappingsSequencesAndSourceProperties(): void
    {
        $source = "# build\nname: Build\njobs:\n  - [test, {run: check}] # done\n";
        $tokens = iterator_to_array((new Parser)->parse($source));

        $this->assertSame($source, implode('', array_map(fn ($token) => $token->toSource(), $tokens)));
        $this->assertSame(TokenType::Comment, $tokens[0]->type);
        $this->assertSame(TokenType::Newline, $tokens[1]->type);
        $document = $tokens[2];
        $this->assertInstanceOf(Document::class, $document);
        $map = $document->value;
        $this->assertInstanceOf(BlockCollection::class, $map);
        $this->assertSame(TokenType::BlockMap, $map->type);
        $this->assertSame('name', $map->items[0]->key->source);
        $this->assertSame('Build', $map->items[0]->value->source);
        $sequence = $map->items[1]->value;
        $this->assertSame(TokenType::BlockSequence, $sequence->type);
        $flow = $sequence->items[0]->value;
        $this->assertInstanceOf(FlowCollection::class, $flow);
        $this->assertNull($flow->items[0]->key);
        $this->assertNull($flow->items[0]->separator);
        $this->assertSame('test', $flow->items[0]->value->source);
        $this->assertSame('run', $flow->items[1]->value->items[0]->key->source);
    }

    public function testNextAndEndReturnOnlyNewlyCompletedTokens(): void
    {
        $source = "%YAML 1.2\n---\na: b\n...\n# trailing\n---\n]\n---\n[]\n";
        $parser = new Parser;
        $actual = [];

        foreach (Lexer::lex($source) as $lexeme) {
            foreach ($parser->next($lexeme) as $token) {
                $actual[] = $token;
            }
        }

        foreach ($parser->end() as $token) {
            $actual[] = $token;
        }

        $this->assertEquals(iterator_to_array((new Parser)->parse($source)), $actual);
        $this->assertSame([], $parser->end());
        $this->assertSame($source, implode('', array_map(fn ($token) => $token->toSource(), $actual)));
    }

    public function testTracksUtf8OffsetsAcrossAllPhysicalLineBreaksAndScalarStyles(): void
    {
        $source = "a: \"\u{00e9}\r  \u{1f680}\"\r\nb: |\n  x\r  y\r\nz: end\n";
        $lines = new LineCounter;
        $tokens = iterator_to_array((new Parser($lines->addNewLine(...)))->parse($source));

        $this->assertSame($source, $tokens[0]->toSource());
        $this->assertEquals(new Position(2, 3, 3), $lines->positionAt($source, strpos($source, "\u{1f680}")));
        $this->assertEquals(new Position(3, 1, 1), $lines->positionAt($source, strpos($source, 'b:')));
        $this->assertEquals(new Position(6, 1, 1), $lines->positionAt($source, strpos($source, 'z:')));
        $this->assertEquals(new Position(7, 1, 1), $lines->positionAt($source, strlen($source)));
        $this->assertSame(strpos($source, 'z:'), $tokens[0]->value->items[2]->key->offset);
    }

    public function testReleasingAnUnfinishedGeneratorReleasesItsParser(): void
    {
        $parser = new Parser;
        $reference = WeakReference::create($parser);
        $stream = $parser->parse("---\na\n---\nb\n");
        unset($parser);

        $first = $stream->current();
        $this->assertSame("---\na\n", $first->toSource());
        $this->assertNotNull($reference->get());
        unset($stream);

        $this->assertNull($reference->get());
        $this->assertSame("---\na\n", $first->toSource());
    }

    #[DataProvider('recoveredScalarLines')]
    public function testTracksLinesInsideScalarsAbsorbedByErrorRecovery(string $source, string $target, int $line, int $column): void
    {
        $lines = new LineCounter;
        iterator_to_array((new Parser($lines->addNewLine(...)))->parse($source));

        $this->assertEquals(new Position($line, $column, $column), $lines->positionAt($source, strpos($source, $target)));
    }

    /**
     * Provide scalar text retained as trailing syntax during error recovery.
     */
    public static function recoveredScalarLines(): iterable
    {
        yield 'document end' => ["--- \"a\n... x\nb\"\n", 'b"', 3, 1];
        yield 'flow indentation' => ["- [\n\tfoo,\n foo\n ]\n", ' ]', 4, 1];
    }

    public function testInterleavedParsersKeepTheirOwnPendingConstructions(): void
    {
        $firstSource = "a: [b, c]\n---\nd: e\n";
        $secondSource = "- f\n- g\n";
        $first = (new Parser)->parse($firstSource);
        $second = (new Parser)->parse($secondSource);
        $firstResult = '';
        $secondResult = '';

        while ($first->valid() || $second->valid()) {
            if ($first->valid()) {
                $firstResult .= $first->current()->toSource();
                $first->next();
            }

            if ($second->valid()) {
                $secondResult .= $second->current()->toSource();
                $second->next();
            }
        }

        $this->assertSame($firstSource, $firstResult);
        $this->assertSame($secondSource, $secondResult);
    }

    #[DataProvider('acceptedLimits')]
    public function testAcceptsInputsAtTheSyntaxLimits(string $source, int $depth, int $nodes): void
    {
        $tokens = iterator_to_array((new Parser(maxDepth: $depth, maxNodes: $nodes))->parse($source));

        $this->assertSame($source, implode('', array_map(fn ($token) => $token->toSource(), $tokens)));
    }

    /**
     * Provide exact syntax-node budgets and open-construction boundaries.
     */
    public static function acceptedLimits(): iterable
    {
        yield 'empty stream' => ['', 1, 0];
        yield 'trivia is not a value node' => ["# comment\n", 1, 0];
        yield 'two omitted values' => ["-\n-\n", 2, 3];
        yield 'omitted mapping key and value' => [":\n", 2, 3];
        yield 'scalar root' => ['a', 1, 1];
        yield 'empty collection root' => ['[]', 1, 1];
        yield 'scalar key promotion' => ['a: b', 2, 3];
        yield 'flow key promotion' => ['[[a]]: b', 2, 5];
        yield 'implicit flow-pair maps belong to composition' => ['[a: [b: c]]', 3, 5];
        yield 'alias is a node' => ['[&a x, *a]', 2, 3];
        yield 'separate documents share one count' => ["a\n---\nb", 1, 2];
    }

    public function testEmptyItemsConsumeTheBudgetWhileTheSequenceIsStillOpen(): void
    {
        $parser = new Parser(maxNodes: 2);
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('node count');

        foreach (Lexer::lex("-\n-\n-\n") as $lexeme) {
            $parser->next($lexeme);
        }
    }

    #[DataProvider('exceededLimits')]
    public function testStopsImmediatelyWhenASyntaxLimitIsExceeded(string $source, int $depth, int $nodes, string $code): void
    {
        try {
            iterator_to_array((new Parser(maxDepth: $depth, maxNodes: $nodes))->parse($source));
        } catch (ParseException $exception) {
            $this->assertSame($code, $exception->diagnostic->code);
            $this->assertNotNull($exception->diagnostic->range);

            return;
        }

        $this->fail('The syntax resource limit was not enforced.');
    }

    /**
     * Provide nesting and allocation paths exceeding their configured limits.
     */
    public static function exceededLimits(): iterable
    {
        yield 'nested collection' => ['[[]]', 1, 10, 'DEPTH_LIMIT_EXCEEDED'];
        yield 'scalar exceeds zero' => ['a', 1, 0, 'NODE_LIMIT_EXCEEDED'];
        yield 'promoted mapping counts' => ['a: b', 2, 1, 'NODE_LIMIT_EXCEEDED'];
        yield 'promoted flow mapping counts' => ['[]: b', 2, 1, 'NODE_LIMIT_EXCEEDED'];
        yield 'nested block mapping counts' => ["a:\n  b: c", 3, 4, 'NODE_LIMIT_EXCEEDED'];
        yield 'alias counts' => ['[&a x, *a]', 2, 2, 'NODE_LIMIT_EXCEEDED'];
        yield 'stream budget is cumulative' => ["a\n---\nb", 1, 1, 'NODE_LIMIT_EXCEEDED'];
    }

    public function testConsumesSyntheticFlowErrorEndWithoutCorruptingSourceOrEnclosingBlocks(): void
    {
        foreach ([
            "a: 'x' [bad\n",
            "a: \"x\" {bad\n",
            "a: [1] [bad\n",
            "a: 'x' [bad\nb: 2\n",
            "a: [x: y: z\nb: 2\n",
            "- 'x' [bad\n- next\n",
            "a: 1\n... [bad\n---\nb: 2\n",
        ] as $source) {
            $tokens = iterator_to_array((new Parser)->parse($source));
            $this->assertSame($source, implode('', array_map(static fn ($token): string => $token->toSource(), $tokens)));
        }

        $midFile = Yaml::parseDocument("a: 'x' [bad\nb: 2\n");
        $this->assertInstanceOf(Mapping::class, $midFile->value);
        $this->assertTrue($midFile->has('a'));
        $midFileValue = $midFile->get('b');
        $this->assertInstanceOf(Scalar::class, $midFileValue);
        $this->assertSame(2, $midFileValue->value);

        $nestedUnclosed = Yaml::parseDocument("a: [\n  {k: 1\nb: 2\n");
        $this->assertInstanceOf(Mapping::class, $nestedUnclosed->value);
        $nestedValue = $nestedUnclosed->get('b');
        $this->assertInstanceOf(Scalar::class, $nestedValue);
        $this->assertSame(2, $nestedValue->value);

        $recoveryBlockInFlow = Yaml::parseDocument("a: [x: y: z\nb: 2\n");
        $this->assertInstanceOf(Mapping::class, $recoveryBlockInFlow->value);
        $this->assertTrue($recoveryBlockInFlow->has('a'));
        $recoveryValue = $recoveryBlockInFlow->get('b');
        $this->assertInstanceOf(Scalar::class, $recoveryValue);
        $this->assertSame(2, $recoveryValue->value);
    }
}
