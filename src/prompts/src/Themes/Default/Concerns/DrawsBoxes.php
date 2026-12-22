<?php

declare(strict_types=1);

namespace Hypervel\Prompts\Themes\Default\Concerns;

use Hypervel\Prompts\Prompt;

use function array_diff;
use function array_merge;
use function count;
use function explode;
use function max;
use function mb_strwidth;
use function min;
use function str_repeat;

trait DrawsBoxes
{
    use InteractsWithStrings;

    protected int $minWidth = 60;

    /**
     * Draw a box.
     *
     * @return $this
     */
    protected function box(
        string $title,
        string $body,
        string $footer = '',
        string $color = 'gray',
        string $info = '',
    ): self {
        $this->minWidth = max(1, min($this->minWidth, Prompt::terminal()->cols() - 6));

        $bodyLines = explode(PHP_EOL, $body);
        $footerLines = array_diff(explode(PHP_EOL, $footer), ['']);

        $width = $this->longest(array_merge($bodyLines, $footerLines, [$title]));

        $titleLength = mb_strwidth($this->stripEscapeSequences($title));
        $titleLabel = $titleLength > 0 ? " {$title} " : '';
        $topBorder = str_repeat('─', $width - $titleLength + ($titleLength > 0 ? 0 : 2));

        $this->line("{$this->{$color}(' ┌')}{$titleLabel}{$this->{$color}($topBorder . '┐')}");

        foreach ($bodyLines as $line) {
            $this->line("{$this->{$color}(' │')} {$this->pad($line, $width)} {$this->{$color}('│')}");
        }

        if (count($footerLines) > 0) {
            $this->line($this->{$color}(' ├' . str_repeat('─', $width + 2) . '┤'));

            foreach ($footerLines as $line) {
                $this->line("{$this->{$color}(' │')} {$this->pad($line, $width)} {$this->{$color}('│')}");
            }
        }

        $borderWidth = $width + 2;

        if ($info !== '') {
            $info = $this->truncate($info, $width - 1);
            $borderWidth = $width - mb_strwidth($this->stripEscapeSequences($info));
            $info = " {$info} ";
        }

        $this->line($this->{$color}(' └' . str_repeat('─', $borderWidth) . $info . '┘'));

        return $this;
    }
}
