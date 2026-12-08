<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Frontmatter;

use InvalidArgumentException;

use function mb_check_encoding;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpbrk;
use function strpos;
use function strspn;
use function trim;

readonly class Delimiters
{
    public string $close;

    /**
     * Define the opening and closing fence lines for a frontmatter block.
     */
    public function __construct(
        public string $open = '---',
        ?string $close = null,
    ) {
        if ($open === '---' && ($close === null || $close === '---')) {
            $this->close = '---';

            return;
        }

        $close ??= $open;

        self::validate($open, 'opening');

        if ($close !== $open) {
            self::validate($close, 'closing');
        }

        // A leading UTF-8 BOM on the opening token would be consumed as the file BOM on read.
        if (str_starts_with($open, "\xEF\xBB\xBF")) {
            throw new InvalidArgumentException('The frontmatter opening delimiter cannot start with a UTF-8 BOM.');
        }

        $this->close = $close;
    }

    /**
     * Find the first column-zero closing delimiter line at or after the given byte offset.
     *
     * @internal
     *
     * @return null|array{int, int, bool} [closeStartOffset, bodyStartOffset, closeHasNewline]
     */
    public static function findCloserLine(string $source, string $close, int $startOffset = 0): ?array
    {
        $length = strlen($source);
        $closeLength = strlen($close);
        $cursor = $startOffset;

        while (($match = strpos($source, $close, $cursor)) !== false) {
            if ($match === $startOffset || $source[$match - 1] === "\n" || $source[$match - 1] === "\r") {
                $afterClose = $match + $closeLength;
                $afterClose += strspn($source, " \t", $afterClose);

                if ($afterClose >= $length) {
                    return [$match, $length, false];
                }

                $closeBreak = $source[$afterClose];

                if ($closeBreak === "\r" || $closeBreak === "\n") {
                    $closeBreakLength = $closeBreak === "\r" && ($source[$afterClose + 1] ?? '') === "\n" ? 2 : 1;

                    return [$match, $afterClose + $closeBreakLength, true];
                }

                $cursor = $afterClose + strcspn($source, "\r\n", $afterClose);

                continue;
            }

            $cursor = $match + strcspn($source, "\r\n", $match);
        }

        return null;
    }

    /**
     * Validate a delimiter line token.
     */
    private static function validate(string $delimiter, string $role): void
    {
        if ($delimiter === '') {
            throw new InvalidArgumentException("The frontmatter {$role} delimiter cannot be empty.");
        }

        if (! mb_check_encoding($delimiter, 'UTF-8')) {
            throw new InvalidArgumentException("The frontmatter {$role} delimiter must be valid UTF-8.");
        }

        if (strpbrk($delimiter, "\r\n") !== false) {
            throw new InvalidArgumentException("The frontmatter {$role} delimiter cannot contain line breaks.");
        }

        if (trim($delimiter, " \t") !== $delimiter) {
            throw new InvalidArgumentException("The frontmatter {$role} delimiter cannot have leading or trailing whitespace.");
        }
    }
}
