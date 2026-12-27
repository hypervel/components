<?php

declare(strict_types=1);

namespace Hypervel\Tests\Prompts;

use Hypervel\Prompts\Grid;
use Hypervel\Prompts\Output\BufferedConsoleOutput;
use Hypervel\Prompts\Prompt;
use Hypervel\Prompts\Support\Utils;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Formatter\OutputFormatterStyle;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function explode;
use function max;
use function rtrim;
use function str_repeat;

class GridTest extends TestCase
{
    public function testPreservesLiteralTagsAndMeasuresCustomStyles(): void
    {
        Prompt::fake();
        $output = new BufferedConsoleOutput(decorated: true);
        $output->getFormatter()->setStyle('warning', new OutputFormatterStyle('yellow'));
        Prompt::setOutput($output);

        (new Grid([OutputFormatter::escape('<info>Literal</info>'), '<warning>Careful</warning>'], maxWidth: 60))->display();

        $content = Prompt::content();
        $this->assertStringContainsString('<info>Literal</info>', $content);
        $this->assertStringContainsString("\e[33m", $content);
        $this->assertStringNotContainsString('<warning>', $content);
        $lines = array_values(array_filter(explode(PHP_EOL, Utils::stripTerminalControls($content))));
        $this->assertStringContainsString('Careful', $lines[1]);
        $this->assertStringContainsString('<info>Literal</info>', $lines[1]);
        $this->assertCount(1, array_unique(array_map(mb_strwidth(...), $lines)));
    }

    #[DataProvider('multipleItemsProvider')]
    public function testRendersGridWithMultipleItems($items): void
    {
        Prompt::fake();

        (new Grid($items, maxWidth: 80))->display();

        Prompt::assertStrippedOutputContains('lint');
        Prompt::assertStrippedOutputContains('phpstan');
        Prompt::assertStrippedOutputContains('pint');
        Prompt::assertStrippedOutputContains('rector');
    }

    public static function multipleItemsProvider(): array
    {
        return [
            'arrays' => [['lint', 'phpstan', 'pint', 'rector']],
            'collections' => [collect(['lint', 'phpstan', 'pint', 'rector'])],
        ];
    }

    #[DataProvider('singleItemProvider')]
    public function testRendersGridWithSingleItem($items): void
    {
        Prompt::fake();

        (new Grid($items, maxWidth: 80))->display();

        Prompt::assertStrippedOutputContains('laravel');
    }

    public static function singleItemProvider(): array
    {
        return [
            'arrays' => [['laravel']],
            'collections' => [collect(['laravel'])],
        ];
    }

    #[DataProvider('emptyItemsProvider')]
    public function testRendersEmptyGridWithoutOutput($items): void
    {
        Prompt::fake();

        (new Grid($items, maxWidth: 80))->display();

        $this->assertSame('', Prompt::content());
    }

    public static function emptyItemsProvider(): array
    {
        return [
            'arrays' => [[]],
            'collections' => [collect()],
        ];
    }

    #[DataProvider('unicodeItemsProvider')]
    public function testRendersGridWithUnicodeCharacters($items): void
    {
        Prompt::fake();

        (new Grid($items, maxWidth: 80))->display();

        Prompt::assertStrippedOutputContains('測試');
        Prompt::assertStrippedOutputContains('café');
        Prompt::assertStrippedOutputContains('🚀');
    }

    public static function unicodeItemsProvider(): array
    {
        return [
            'arrays' => [['測試', 'café', '🚀']],
            'collections' => [collect(['測試', 'café', '🚀'])],
        ];
    }

    public function testRendersBoxDrawingCharactersForBorders(): void
    {
        Prompt::fake();

        (new Grid(['item1', 'item2'], maxWidth: 80))->display();

        $output = Prompt::content();

        $this->assertStringContainsString('┌', $output);
        $this->assertStringContainsString('┐', $output);
        $this->assertStringContainsString('└', $output);
        $this->assertStringContainsString('┘', $output);
        $this->assertStringContainsString('│', $output);
        $this->assertStringContainsString('─', $output);
    }

    public function testRendersTableSeparatorsBetweenMultipleRows(): void
    {
        Prompt::fake();

        (new Grid(['item1', 'item2', 'item3', 'item4', 'item5', 'item6', 'item7', 'item8', 'item9', 'item10'], maxWidth: 50))->display();

        $output = Prompt::content();

        $this->assertStringContainsString('├', $output);
        $this->assertStringContainsString('┤', $output);
    }

    public function testRespectsCustomMaxWidthParameter(): void
    {
        Prompt::fake();

        (new Grid(['item1', 'item2', 'item3'], maxWidth: 40))->display();

        $output = Prompt::content();

        $this->assertStringContainsString('item1', $output);
        $this->assertStringContainsString('item2', $output);
        $this->assertStringContainsString('item3', $output);
    }

    public function testUsesDefaultTerminalWidthWhenMaxWidthNotProvided(): void
    {
        Prompt::fake();

        (new Grid(['item1', 'item2']))->display();

        $output = Prompt::content();

        $this->assertStringContainsString('item1', $output);
        $this->assertStringContainsString('item2', $output);
    }

    public function testHandlesGridItemsWithVaryingCharacterLengths(): void
    {
        Prompt::fake();

        (new Grid(['a', 'medium-length-item', 'xyz'], maxWidth: 80))->display();

        Prompt::assertStrippedOutputContains('a');
        Prompt::assertStrippedOutputContains('medium-length-item');
        Prompt::assertStrippedOutputContains('xyz');
    }

    public function testArrangesManyItemsInBalancedColumnsAcrossMultipleRows(): void
    {
        Prompt::fake();

        $items = ['item1', 'item2', 'item3', 'item4', 'item5', 'item6', 'item7', 'item8', 'item9'];

        (new Grid($items, maxWidth: 80))->display();

        foreach ($items as $item) {
            Prompt::assertStrippedOutputContains($item);
        }
    }

    public function testRendersGridItemsContainingSpecialCharacters(): void
    {
        Prompt::fake();

        (new Grid(['@hypervel', '#cache', '$100', '%progress'], maxWidth: 80))->display();

        Prompt::assertStrippedOutputContains('@hypervel');
        Prompt::assertStrippedOutputContains('#cache');
        Prompt::assertStrippedOutputContains('$100');
        Prompt::assertStrippedOutputContains('%progress');
    }

    public function testPadsIncompleteRowsWithEmptyCellsToMaintainGridStructure(): void
    {
        Prompt::fake();

        (new Grid(['item1', 'item2', 'item3', 'item4', 'item5'], maxWidth: 80))->display();

        $output = Prompt::content();

        $this->assertStringContainsString('item1', $output);
        $this->assertStringContainsString('item2', $output);
        $this->assertStringContainsString('item3', $output);
        $this->assertStringContainsString('item4', $output);
        $this->assertStringContainsString('item5', $output);
        $this->assertStringContainsString('│', $output);
    }

    public function testReturnsTrueWhenPromptMethodCalled(): void
    {
        Prompt::fake();

        $grid = new Grid(['item1', 'item2'], maxWidth: 80);

        $this->assertTrue($grid->prompt());
    }

    public function testReturnsTrueWhenValueMethodCalled(): void
    {
        Prompt::fake();

        $grid = new Grid(['item1', 'item2'], maxWidth: 80);

        $this->assertTrue($grid->value());
    }

    public function testSetsPromptStateToSubmitAfterRendering(): void
    {
        Prompt::fake();

        $grid = new Grid(['item1'], maxWidth: 80);
        $grid->prompt();

        $this->assertSame('submit', $grid->state);
    }

    public function testDisplaysGridItemsWhenDisplayMethodCalled(): void
    {
        Prompt::fake();

        $grid = new Grid(['item1', 'item2'], maxWidth: 80);
        $grid->display();

        Prompt::assertStrippedOutputContains('item1');
        Prompt::assertStrippedOutputContains('item2');
    }

    public function testDoesNotOutputGridItemsUntilDisplayMethodCalled(): void
    {
        Prompt::fake();

        new Grid(['item1', 'item2'], maxWidth: 80);

        Prompt::assertStrippedOutputDoesntContain('item1');
    }

    public function testRendersCompleteGridWithMultipleRowsAndBalancedColumns(): void
    {
        Prompt::fake();

        (new Grid([
            'building-livewire-components',
            'building-mcp-servers',
            'testing-with-data',
            'using-fluxui',
            'using-folio-routing',
            'using-tailwindcss',
        ], maxWidth: 120))->display();

        Prompt::assertStrippedOutputContains('┌──────────────────────────────┬──────────────────────┬───────────────────┐');
        Prompt::assertStrippedOutputContains('│ building-livewire-components │ building-mcp-servers │ testing-with-data │');
        Prompt::assertStrippedOutputContains('├──────────────────────────────┼──────────────────────┼───────────────────┤');
        Prompt::assertStrippedOutputContains('│ using-fluxui                 │ using-folio-routing  │ using-tailwindcss │');
        Prompt::assertStrippedOutputContains('└──────────────────────────────┴──────────────────────┴───────────────────┘');
    }

    public function testTruncatesItemsThatAreWiderThanTheGrid(): void
    {
        Prompt::fake();

        (new Grid([str_repeat('a', 200)], maxWidth: 80))->display();

        $widest = max(array_map(
            fn (string $line): int => \mb_strwidth(rtrim($line)),
            explode(PHP_EOL, Prompt::strippedContent()),
        ));

        $this->assertLessThanOrEqual(80, $widest);
        Prompt::assertStrippedOutputContains('…');
    }

    public function testNarrowGridStillUsesAPositiveTruncationWidth(): void
    {
        Prompt::fake();

        (new Grid(['long item'], maxWidth: 2))->display();

        Prompt::assertStrippedOutputContains('…');
    }

    public function testLeavesItemsThatAlreadyFitUntouched(): void
    {
        Prompt::fake();

        (new Grid(['item1', 'item2'], maxWidth: 80))->display();

        Prompt::assertStrippedOutputContains('│ item1 │ item2 │');
        Prompt::assertStrippedOutputDoesntContain('…');
    }
}
