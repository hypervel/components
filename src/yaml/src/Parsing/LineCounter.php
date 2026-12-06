<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Parsing;

use Hypervel\Yaml\Position;
use InvalidArgumentException;

use function count;
use function intdiv;
use function ord;
use function preg_match_all;
use function strlen;
use function substr;

class LineCounter
{
    private const int COLUMN_STRIDE = 1024;

    private ?string $columnSource = null;

    /** @var array<int, list<array{int, int}>> Cumulative code points and supplementary characters by line and byte block. */
    private array $columns = [];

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

        $start = $this->lineStarts[$lower];
        $block = intdiv($offset - $start, self::COLUMN_STRIDE);
        $characters = $supplementary = 0;

        if ($block > 0) {
            if ($this->columnSource !== $source) {
                $this->columnSource = $source;
                $this->columns = [];
            }

            $this->columns[$lower] ??= [[0, 0]];
            $columns = &$this->columns[$lower];

            for ($next = count($columns); $next <= $block; ++$next) {
                $previous = $next - 1;
                $chunk = substr($source, $start + $previous * self::COLUMN_STRIDE, self::COLUMN_STRIDE);
                [$characters, $supplementary] = $this->advanceColumns($chunk, ...$columns[$previous]);
                $columns[] = [$characters, $supplementary];
            }

            [$characters, $supplementary] = $columns[$block];
            $start += $block * self::COLUMN_STRIDE;
        }

        [$characters, $supplementary] = $this->advanceColumns(substr($source, $start, $offset - $start), $characters, $supplementary);

        return new Position($lower + 1, $characters + 1, $characters + $supplementary + 1);
    }

    /**
     * Count UTF-8 leading bytes so even blocks ending inside a character add up correctly.
     *
     * @return array{int, int}
     */
    private function advanceColumns(string $bytes, int $characters, int $supplementary): array
    {
        return [
            $characters + strlen($bytes) - preg_match_all('/[\x80-\xbf]/', $bytes),
            $supplementary + preg_match_all('/[\xf0-\xf4]/', $bytes),
        ];
    }
}
