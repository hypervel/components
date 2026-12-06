<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Parsing;

use Closure;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Exceptions\ParseException;
use RuntimeException;

use function mb_check_encoding;
use function mb_convert_encoding;
use function mb_ord;
use function preg_last_error_msg;
use function preg_match;
use function sprintf;
use function str_starts_with;
use function strlen;

class Input
{
    /**
     * Validate and transcode BOM-identified input without altering its contents.
     */
    public static function normalize(string $source): string
    {
        $encoding = match (true) {
            str_starts_with($source, "\x00\x00\xfe\xff") => 'UTF-32BE',
            str_starts_with($source, "\xff\xfe\x00\x00") => 'UTF-32LE',
            str_starts_with($source, "\xfe\xff") => 'UTF-16BE',
            str_starts_with($source, "\xff\xfe") => 'UTF-16LE',
            default => 'UTF-8',
        };

        if (! mb_check_encoding($source, $encoding)) {
            throw new ParseException(new Diagnostic('INVALID_ENCODING', "The source is not valid {$encoding}."));
        }

        return $encoding === 'UTF-8' ? $source : mb_convert_encoding($source, 'UTF-8', $encoding);
    }

    /**
     * Validate literal characters in an already normalized token.
     *
     * @param int $offset the token's start byte offset in the normalized source
     * @param null|Closure(Diagnostic): void $onError
     */
    public static function validateCharacters(string $source, int $offset = 0, bool $quoted = false, ?Closure $onError = null): void
    {
        // Quoted nb-json permits characters excluded by unquoted nb-char.
        $pattern = $quoted
            ? '/[\x00-\x08\x0b\x0c\x0e-\x1f]/'
            : '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|\xc2[\x80-\x84\x86-\x9f]|\xef\xbb\xbf|\xef\xbf[\xbe\xbf]/';
        $matched = preg_match($pattern, $source, $matches, PREG_OFFSET_CAPTURE);

        if ($matched === false) {
            throw new RuntimeException(preg_last_error_msg());
        }

        if ($matched === 0) {
            return;
        }

        [$character, $position] = $matches[0];
        $start = $offset + $position;
        $codePoint = sprintf('U+%04X', mb_ord($character, 'UTF-8'));
        $diagnostic = new Diagnostic('INVALID_CHARACTER', "Character {$codePoint} is not allowed literally here.", [$start, $start + strlen($character)]);

        if ($onError === null) {
            throw new ParseException($diagnostic);
        }

        $onError($diagnostic);
    }
}
