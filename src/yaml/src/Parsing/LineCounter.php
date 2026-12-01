<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Parsing;

use Hypervel\Yaml\Position;
use InvalidArgumentException;

class LineCounter
{
    /** @var list<int> */
    protected array $lineStarts = [0];

    /**
     * Append a nonzero line-start byte offset in ascending source order.
     */
    public function addNewLine(int $offset): void
    {
        $this->lineStarts[] = $offset;
    }

    /**
     * Find the line and columns at a UTF-8 byte offset.
     */
    public function positionAt(string $source, int $offset): Position
    {
        $length = strlen($source);

        if ($offset < 0 || $offset > $length) {
            throw new InvalidArgumentException('The offset is outside the source.');
        }

        if ($offset < $length && (ord($source[$offset]) & 0xC0) === 0x80) {
            throw new InvalidArgumentException('The offset must be at a UTF-8 character boundary.');
        }

        $lower = 0;
        $upper = count($this->lineStarts);

        while ($lower + 1 < $upper) {
            $middle = intdiv($lower + $upper, 2);

            if ($this->lineStarts[$middle] <= $offset) {
                $lower = $middle;
            } else {
                $upper = $middle;
            }
        }

        $prefix = substr($source, $this->lineStarts[$lower], $offset - $this->lineStarts[$lower]);
        $column = mb_strlen($prefix, 'UTF-8') + 1;
        // Supplementary code points occupy two UTF-16 code units, but one column.
        $utf16Column = $column + preg_match_all('/[\xf0-\xf4]/', $prefix);

        return new Position($lower + 1, $column, $utf16Column);
    }
}
