<?php

declare(strict_types=1);

namespace Hypervel\Prompts\Themes\Default\Concerns;

use Hypervel\Support\Collection;

use function array_map;
use function array_values;
use function count;
use function range;
use function round;

trait DrawsScrollbars
{
    use InteractsWithStrings;

    /**
     * Render a scrollbar beside the visible items.
     *
     * @template T of array<int, string>|Collection<int, string>
     *
     * @param T $visible
     * @return T
     */
    protected function scrollbar(array|Collection $visible, int $firstVisible, int $height, int $total, int $width, string $color = 'cyan'): array|Collection
    {
        if ($height >= $total) {
            return $visible;
        }

        $scrollPosition = $this->scrollPosition($firstVisible, $height, $total);

        $lines = $visible instanceof Collection ? $visible->all() : $visible;

        $result = array_map(fn ($line, $index) => match ($index) {
            $scrollPosition => $this->replaceLastVisibleGrapheme($this->pad($line, $width), $this->{$color}('┃')),
            default => $this->replaceLastVisibleGrapheme($this->pad($line, $width), $this->gray('│')),
        }, array_values($lines), range(0, count($lines) - 1));

        // @phpstan-ignore return.type (the lines are returned in the kind of container they came in)
        return $visible instanceof Collection ? new Collection($result) : $result;
    }

    /**
     * Return the position where the scrollbar "handle" should be rendered.
     */
    protected function scrollPosition(int $firstVisible, int $height, int $total): int
    {
        if ($firstVisible === 0) {
            return 0;
        }

        $maxPosition = $total - $height;

        if ($firstVisible === $maxPosition) {
            return $height - 1;
        }

        if ($height <= 2) {
            return -1;
        }

        $percent = $firstVisible / $maxPosition;

        return (int) round($percent * ($height - 3)) + 1;
    }
}
