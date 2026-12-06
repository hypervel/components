<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Cst;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Cst\CollectionItem;
use Hypervel\Yaml\Cst\Document;
use Hypervel\Yaml\Cst\FlowScalar;
use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Enums\VisitAction;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_key_last;
use function array_splice;
use function count;
use function iterator_to_array;

class VisitTest extends TestCase
{
    public function testVisitsPathsInOrderAndFindsTheirItems(): void
    {
        $document = $this->document("foo:\n  - baz\n  - [ bar: 42 ]\n? { fuzz, ball }\n: fii\n");
        $paths = [];

        $this->assertSame($document, $document->visit(function ($item, $path) use ($document, &$paths) {
            $paths[] = $path;
            $this->assertSame($item, $document->itemAtPath($path));

            if ($path !== []) {
                $this->assertSame($item, $document->parentCollection($path)->items[$path[array_key_last($path)][1]]);
            }
        }));

        $this->assertSame([
            [],
            [['value', 0]],
            [['value', 0], ['value', 0]],
            [['value', 0], ['value', 1]],
            [['value', 0], ['value', 1], ['value', 0]],
            [['value', 1]],
            [['value', 1], ['key', 0]],
            [['value', 1], ['key', 1]],
        ], $paths);
        $this->assertNull($document->itemAtPath([['value', 99]]));
        $this->assertNull($document->itemAtPath([['key', 0]]));
        $this->assertNull($document->itemAtPath([['value', 0], ['key', 0]]));
    }

    public function testRootReplacementEditsTheActualDocument(): void
    {
        $document = $this->document("a: b\n");
        $replacement = new FlowScalar(TokenType::Scalar, 0, 0, 'replacement');

        $document->visit(function ($item, $path) use ($document, $replacement) {
            if ($path === []) {
                $this->assertSame($document, $item);
                $item->value = $replacement;
                $this->assertSame($replacement, $document->itemAtPath([])->value);
            }
        });

        $this->assertSame('replacement', $document->toSource());
    }

    #[DataProvider('entryControls')]
    public function testAppliesEntryControls(VisitAction|int $action, int $expectedVisits, string $expected): void
    {
        $document = $this->document("- \" foo\"\n- \"foo\"\n- \"bar\"\n");
        $visits = 0;

        $document->visit(function ($item) use ($action, &$visits) {
            ++$visits;

            return $item->value instanceof FlowScalar && $item->value->source === '"foo"' ? $action : null;
        });

        $this->assertSame($expectedVisits, $visits);
        $this->assertSame($expected, $document->toSource());
    }

    /**
     * Provide entry controls for stopping, removing, and advancing siblings.
     */
    public static function entryControls(): iterable
    {
        yield 'stop' => [VisitAction::Stop, 3, "- \" foo\"\n- \"foo\"\n- \"bar\"\n"];
        yield 'remove' => [VisitAction::Remove, 4, "- \" foo\"\n- \"bar\"\n"];
        yield 'next index' => [3, 3, "- \" foo\"\n- \"foo\"\n- \"bar\"\n"];
    }

    #[DataProvider('firstFlowItems')]
    public function testRemovingTheFirstFlowItemPreservesTheFollowingTrivia(string $source, string $expected): void
    {
        $document = $this->document($source);
        $first = $document->value->items[0];
        $document->visit(fn ($item) => $item === $first ? VisitAction::Remove : null);
        $this->assertSame($expected, $document->toSource());
    }

    /**
     * Provide flow items whose following comma belongs to the removed entry.
     */
    public static function firstFlowItems(): iterable
    {
        yield ['[a, b]', '[ b]'];
        yield ["{a: 1, # note\n b: 2}", "{ # note\n b: 2}"];
        yield ['[a,]', '[]'];
    }

    public function testSkipsChildrenAndVisitsFollowingSiblings(): void
    {
        $document = $this->document("- \" foo\"\n- [foo, 13, 42]\n- \"bar\"\n");
        $visits = 0;

        $document->visit(function ($item) use (&$visits) {
            ++$visits;

            return $item->value?->type === TokenType::FlowCollection ? VisitAction::Skip : null;
        });

        $this->assertSame(4, $visits);
    }

    public function testInsertsAnItemUsingItsParentAndNextIndex(): void
    {
        $document = $this->document("-  \" foo\"\n- \"foo\"\n- \"bar\"\n");
        $visits = 0;

        $document->visit(function ($item, $path) use ($document, &$visits) {
            ++$visits;

            if ($item->value instanceof FlowScalar && $item->value->source === '"foo"') {
                $parent = $document->parentCollection($path);
                $index = $path[array_key_last($path)][1];
                $scalar = new FlowScalar(TokenType::Scalar, $item->value->offset, $item->value->indent, "hip\n");
                array_splice($parent->items, $index, 0, [new CollectionItem(start: $item->start, value: $scalar)]);

                return $index + 2;
            }

            return null;
        });

        $this->assertSame(4, $visits);
        $this->assertSame("-  \" foo\"\n- hip\n- \"foo\"\n- \"bar\"\n", $document->toSource());
    }

    #[DataProvider('keyStages')]
    public function testRunsTheDocumentedCallbackStages(string $source, bool $hasKey): void
    {
        $document = $this->document($source);
        $stages = [];

        $document->visit(function ($item, $path) use ($hasKey, &$stages) {
            if (count($path) !== 1) {
                return null;
            }

            $stages[] = 'enter';

            return function ($item, $path) use ($hasKey, &$stages) {
                $this->assertSame([['value', 0]], $path);
                $stages[] = $hasKey ? 'after-key' : 'leave';

                return $hasKey ? function ($item, $path) use (&$stages) {
                    $this->assertSame([['value', 0]], $path);
                    $stages[] = 'leave';
                } : null;
            };
        });

        $this->assertSame($hasKey ? ['enter', 'after-key', 'leave'] : ['enter', 'leave'], $stages);
    }

    /**
     * Provide scalar, alias, collection, and absent keys for callback staging.
     */
    public static function keyStages(): iterable
    {
        yield 'scalar key' => ["a: b\n", true];
        yield 'alias key' => ["*a : b\n", true];
        yield 'collection key' => ["? [a]\n: b\n", true];
        yield 'keyless item' => ["- b\n", false];
    }

    #[DataProvider('afterKeyControls')]
    public function testHonorsAfterKeyControlsBeforeVisitingTheValue(VisitAction $action): void
    {
        $document = $this->document("? [key]\n: [value]\nnext: last\n");
        $first = $document->value->items[0];
        $last = $document->value->items[1];
        $key = $first->key->items[0];
        $visited = [];

        $document->visit(function ($item) use ($first, $action, &$visited) {
            $visited[] = $item;

            return $item === $first ? fn () => $action : null;
        });

        $expected = [$document, $first, $key];

        if ($action !== VisitAction::Stop) {
            $expected[] = $last;
        }

        $this->assertSame($expected, $visited);
        $this->assertSame($action === VisitAction::Remove ? [$last] : [$first, $last], $document->value->items);
    }

    /**
     * Provide controls that must take effect at the after-key stage.
     */
    public static function afterKeyControls(): iterable
    {
        foreach (VisitAction::cases() as $action) {
            yield $action->name => [$action];
        }
    }

    public function testItemRootsRemainCallerOwnedAndCallbacksPropagateExceptions(): void
    {
        $item = new CollectionItem(value: new FlowScalar(TokenType::Scalar, 0, 0, 'value'));
        $this->assertSame($item, $item->itemAtPath([]));
        $this->assertSame($item, $item->visit(fn () => VisitAction::Remove));
        $this->assertSame('value', $item->toSource());
        $exception = new InvalidArgumentException('callback failure');

        $this->expectExceptionObject($exception);

        $item->visit(fn () => throw $exception);
    }

    public function testRootHasNoParentCollection(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The root has no parent collection.');

        $this->document('a')->parentCollection([]);
    }

    /**
     * Parse a single concrete syntax document for a visitor test.
     */
    protected function document(string $source): Document
    {
        $tokens = iterator_to_array((new Parser)->parse($source));
        $this->assertCount(1, $tokens);
        $this->assertInstanceOf(Document::class, $tokens[0]);

        return $tokens[0];
    }
}
