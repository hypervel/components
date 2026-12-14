<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Serialization;

use Closure;
use Hypervel\Yaml\Enums\FoldMode;
use Hypervel\Yaml\Options\DumpOptions;

use function max;
use function ord;
use function str_contains;
use function strlen;
use function strspn;
use function substr;

class LineFolder
{
    /**
     * Fold validated UTF-8 text without splitting escapes or more-indented block lines.
     */
    public static function fold(
        string $text,
        string $indent,
        FoldMode $mode,
        DumpOptions $options,
        ?int $indentAtStart = null,
        ?Closure $onFold = null,
        ?Closure $onOverflow = null,
    ): string {
        $lineWidth = $options->lineWidth;

        if ($lineWidth === 0) {
            return $text;
        }

        $indentLength = strlen($indent);
        $minimum = $lineWidth < $options->minContentWidth ? 0 : $options->minContentWidth;
        $endStep = max(1 + $minimum, 1 + $lineWidth - $indentLength);
        $length = strlen($text);

        if ($length <= $endStep) {
            return $text;
        }

        $folds = [];
        $escapedFolds = [];
        $end = $lineWidth - $indentLength;

        if ($indentAtStart !== null) {
            if ($indentAtStart > $lineWidth - max(2, $minimum)) {
                $folds[] = 0;
            } else {
                $end = $lineWidth - $indentAtStart;
            }
        }

        $splitOffset = null;
        $splitPosition = 0;
        $previous = '';
        $previousOffset = $previousPosition = -1;
        $beforePreviousOffset = $beforePreviousPosition = -1;
        $escapeEnd = $escapePreviousOffset = $escapePreviousPosition = -1;
        $overflow = false;
        $moreIndented = $mode === FoldMode::Block && ($text[0] === ' ' || $text[0] === "\t");

        for ($offset = 0, $position = 0; $offset < $length; $offset = $nextOffset, ++$position) {
            $character = $text[$offset];
            $byte = ord($character);
            $nextOffset = $offset + ($byte < 0x80 ? 1 : ($byte < 0xE0 ? 2 : ($byte < 0xF0 ? 3 : 4)));
            $escapeLength = 0;

            if ($mode === FoldMode::Quoted && $character === '\\') {
                $escapePreviousOffset = $previousOffset;
                $escapePreviousPosition = $previousPosition;
                $escapeLength = match ($text[$offset + 1] ?? '') {
                    'x' => 4,
                    'u' => 6,
                    'U' => 10,
                    default => 2,
                };
                $nextOffset = $offset + $escapeLength;
                $position += $escapeLength - 1;
                $escapeEnd = $position;
            }

            if ($character === "\n") {
                $end = $position + $indentLength + $endStep;
                $splitOffset = null;

                if ($mode === FoldMode::Block) {
                    $spaces = strspn($text, ' ', $nextOffset);
                    $moreIndented = $spaces > $indentLength
                        || ($spaces >= $indentLength && ($text[$nextOffset + $spaces] ?? '') === "\t");
                }
            } elseif (! $moreIndented) {
                if ($character === ' ' && $previous !== '' && ! str_contains(" \n\t", $previous)) {
                    $next = $text[$nextOffset] ?? '';

                    if ($next !== '' && ! str_contains(" \n\t", $next)) {
                        $splitOffset = $offset;
                        $splitPosition = $position;
                    }
                }

                if ($position >= $end) {
                    if ($splitOffset !== null) {
                        $folds[] = $splitOffset;
                        $end = $splitPosition + $endStep;
                        $splitOffset = null;
                    } elseif ($mode === FoldMode::Quoted && $previous !== ' ' && $previous !== "\t") {
                        $afterEscape = $position > $escapeEnd + 1;
                        $foldOffset = $afterEscape ? $beforePreviousOffset : $escapePreviousOffset;
                        $foldPosition = $afterEscape ? $beforePreviousPosition : $escapePreviousPosition;

                        if ($foldOffset < 0 || isset($escapedFolds[$foldOffset])) {
                            return $text;
                        }

                        $folds[] = $foldOffset;
                        $escapedFolds[$foldOffset] = true;
                        $end = $foldPosition + $endStep;
                    } else {
                        $overflow = true;
                    }
                }
            }

            if ($escapeLength > 0) {
                $beforePreviousOffset = $nextOffset - 2;
                $beforePreviousPosition = $position - 1;
                $previousOffset = $nextOffset - 1;
            } else {
                $beforePreviousOffset = $previousOffset;
                $beforePreviousPosition = $previousPosition;
                $previousOffset = $offset;
            }

            $previousPosition = $position;
            $previous = $character;
        }

        if ($overflow) {
            $onOverflow?->__invoke();
        }

        if ($folds === []) {
            return $text;
        }

        $onFold?->__invoke();
        $result = substr($text, 0, $folds[0]);

        foreach ($folds as $index => $fold) {
            $endOffset = $folds[$index + 1] ?? $length;

            if ($fold === 0) {
                $result = "\n" . $indent . substr($text, 0, $endOffset);
            } elseif (isset($escapedFolds[$fold])) {
                $byte = ord($text[$fold]);
                $characterLength = $byte < 0x80 ? 1 : ($byte < 0xE0 ? 2 : ($byte < 0xF0 ? 3 : 4));
                $result .= substr($text, $fold, $characterLength) . "\\\n" . $indent
                    . substr($text, $fold + $characterLength, $endOffset - $fold - $characterLength);
            } else {
                $result .= "\n" . $indent . substr($text, $fold + 1, $endOffset - $fold - 1);
            }
        }

        return $result;
    }
}
