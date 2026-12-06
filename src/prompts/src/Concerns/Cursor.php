<?php

declare(strict_types=1);

namespace Hypervel\Prompts\Concerns;

use Hypervel\Support\Attributes\BootOrTestsOnly;

use function abs;

trait Cursor
{
    /**
     * Indicates if the cursor has been hidden.
     */
    protected static bool $cursorHidden = false;

    /**
     * Hide the cursor.
     */
    public function hideCursor(): void
    {
        if (! static::canControlTerminal()) {
            return;
        }

        $this->terminalStateRestored = false;

        static::writeDirectly("\e[?25l");

        static::$cursorHidden = true;
    }

    /**
     * Show the cursor.
     */
    public function showCursor(): void
    {
        if (! static::canControlTerminal()) {
            static::$cursorHidden = false;

            return;
        }

        static::writeDirectly("\e[?25h");

        static::$cursorHidden = false;
    }

    /**
     * Restore the cursor if it was hidden.
     */
    public function restoreCursor(): void
    {
        if (static::$cursorHidden) {
            $this->showCursor();
        }
    }

    /**
     * Move the cursor.
     */
    public function moveCursor(int $x, int $y = 0): void
    {
        if (! static::canControlTerminal()) {
            return;
        }

        $sequence = '';

        if ($x < 0) {
            $sequence .= "\e[" . abs($x) . 'D'; // Left
        } elseif ($x > 0) {
            $sequence .= "\e[{$x}C"; // Right
        }

        if ($y < 0) {
            $sequence .= "\e[" . abs($y) . 'A'; // Up
        } elseif ($y > 0) {
            $sequence .= "\e[{$y}B"; // Down
        }

        static::writeDirectly($sequence);
    }

    /**
     * Move the cursor to the given column.
     */
    public function moveCursorToColumn(int $column): void
    {
        if (! static::canControlTerminal()) {
            return;
        }

        static::writeDirectly("\e[{$column}G");
    }

    /**
     * Move the cursor up by the given number of lines.
     */
    public function moveCursorUp(int $lines): void
    {
        if (! static::canControlTerminal()) {
            return;
        }

        static::writeDirectly("\e[{$lines}A");
    }

    /**
     * Reset cursor state to defaults.
     *
     * Clears worker-wide cursor visibility tracking; concurrent prompts
     * may restore cursor state differently depending on timing.
     */
    #[BootOrTestsOnly]
    public static function resetCursor(): void
    {
        static::$cursorHidden = false;
    }
}
