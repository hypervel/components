<?php

declare(strict_types=1);

namespace Hypervel\Prompts\Themes\Default;

use Hypervel\Prompts\Grid;
use Hypervel\Prompts\Output\BufferedConsoleOutput;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table as SymfonyTable;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Helper\TableStyle;

use function array_chunk;
use function array_map;
use function array_pad;
use function ceil;
use function count;
use function explode;
use function floor;
use function max;
use function mb_strwidth;
use function trim;

class GridRenderer extends Renderer
{
    use Concerns\InteractsWithStrings;

    protected int $minWidth = 60;

    /**
     * Render the grid.
     */
    public function __invoke(Grid $grid): string
    {
        if (empty($grid->items)) {
            return (string) $this;
        }

        $items = array_map(
            fn (string $item): string => $this->truncate($item, max(1, $grid->maxWidth - 5)),
            $grid->items,
        );

        $maxWidth = $grid->maxWidth - 2;
        $cellWidth = max(array_map(fn (string $item): int => mb_strwidth($this->stripEscapeSequences($item)), $items)) + 4;
        $maxColumns = max(1, (int) floor(($maxWidth - 1) / ($cellWidth + 1)));
        $columnCount = max(1, $this->balancedColumnCount(count($items), $maxColumns));

        $rows = $this->buildRowsWithSeparators($items, $columnCount);

        $tableStyle = (new TableStyle)
            ->setHorizontalBorderChars('─')
            ->setVerticalBorderChars('│', '│')
            ->setCellRowFormat('<fg=default>%s</>')
            ->setCrossingChars('┼', '┌', '┬', '┐', '┤', '┘', '┴', '└', '├');

        $buffered = new BufferedConsoleOutput(decorated: true, formatter: $this->formatter());

        (new SymfonyTable($buffered))
            ->setRows($rows)
            ->setStyle($tableStyle)
            ->render();

        foreach (explode(PHP_EOL, trim($buffered->content(), PHP_EOL)) as $line) {
            $this->line(' ' . OutputFormatter::escape($line));
        }

        return (string) $this;
    }

    /**
     * Calculate a balanced column count for even row distribution.
     */
    protected function balancedColumnCount(int $itemCount, int $maxColumns): int
    {
        if ($itemCount <= $maxColumns) {
            return $itemCount;
        }

        for ($cols = $maxColumns; $cols >= 1; --$cols) {
            $remainder = $itemCount % $cols;

            if ($remainder === 0 || $remainder >= (int) ceil($cols / 2)) {
                return $cols;
            }
        }

        return $maxColumns;
    }

    /**
     * Build rows with separators between them.
     *
     * @param array<int, string> $items
     * @param int<1, max> $columnCount
     * @return array<int, array<int, string>|TableSeparator>
     */
    protected function buildRowsWithSeparators(array $items, int $columnCount): array
    {
        $chunks = array_chunk($items, $columnCount);
        $rows = [];

        foreach ($chunks as $index => $chunk) {
            if ($index > 0) {
                $rows[] = new TableSeparator;
            }

            $rows[] = array_pad($chunk, $columnCount, '');
        }

        return $rows;
    }
}
