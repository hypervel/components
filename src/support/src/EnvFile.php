<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\EntryParser;
use Dotenv\Parser\Lines;
use Dotenv\Parser\Parser;
use Dotenv\Parser\Value;
use Hypervel\Filesystem\Filesystem;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

use function array_column;
use function assert;
use function clearstatcache;
use function explode;
use function is_bool;
use function is_string;
use function max;
use function mb_strlen;
use function mb_substr;
use function preg_match;
use function preg_split;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function substr_count;
use function substr_replace;

/**
 * @internal
 * @phpstan-type Assignment array{start: int, end: int, raw: string, value: ?Value}
 */
final readonly class EnvFile
{
    private string $byteOrderMark;

    private string $contents;

    /** @var array<array-key, Assignment> */
    private array $assignments;

    public function __construct(private Filesystem $files, private string $path)
    {
        $contents = $files->get($path);
        $this->byteOrderMark = str_starts_with($contents, "\u{FEFF}") ? "\u{FEFF}" : '';
        $this->contents = substr($contents, strlen($this->byteOrderMark));
        $this->assignments = $this->parse($this->contents);
    }

    /** Read the last assignment without expanding references. */
    public function value(string $key): ?string
    {
        return ($this->assignments[$key]['value'] ?? null)?->getChars();
    }

    public function hasValue(string $key): bool
    {
        return ($this->value($key) ?? '') !== '';
    }

    /** @param array<array-key, bool|EnvTemplate|float|int|string> $variables */
    public function write(#[SensitiveParameter] array $variables, bool $overwrite): void
    {
        $contents = $this->contents;

        foreach ($variables as $key => $value) {
            $contents = $this->update($contents, (string) $key, $value, $overwrite);
        }

        if ($contents !== $this->contents) {
            $this->files->replace($this->path, $this->byteOrderMark . $contents, self::fileMode($this->path));
        }
    }

    private function update(
        #[SensitiveParameter]
        string $contents,
        string $key,
        #[SensitiveParameter]
        bool|float|int|string|EnvTemplate $value,
        bool $overwrite,
    ): string {
        $assignments = $contents === $this->contents ? $this->assignments : $this->parse($contents);
        $assignment = $assignments[$key] ?? null;
        if ($assignment === null && EntryParser::parse($key . '=')->success()->getOrElse(null)?->getName() !== $key) {
            throw new InvalidArgumentException("Invalid environment variable name [{$key}].");
        }

        $current = $assignment['value'] ?? null;

        if (! $overwrite && $current !== null && $current->getChars() !== '') {
            return $contents;
        }

        $stringValue = match (true) {
            $value instanceof EnvTemplate => $value->text,
            is_bool($value) => $value ? 'true' : 'false',
            default => (string) $value,
        };

        if (! $value instanceof EnvTemplate && $current !== null && $current->getVars() === [] && $current->getChars() === $stringValue) {
            return $contents;
        }

        $line = $key . '=' . ($value instanceof EnvTemplate || (is_string($value) && preg_match('/[^a-zA-Z0-9]/', $value) === 1)
            ? Env::quoteValue($value)
            : $stringValue);

        $prefix = explode('_', $key)[0] . '_';
        $lastPrefix = -1;
        $lastReference = -1;

        foreach ($assignments as $name => $entry) {
            if (str_starts_with((string) $name, $prefix)) {
                $lastPrefix = max($lastPrefix, $entry['end']);
            }

            if ($value instanceof EnvTemplate && str_contains($value->text, '${' . $name . '}')) {
                $lastReference = max($lastReference, $entry['end']);
            }
        }

        preg_match('/\r\n|\r|\n/', $contents, $matches);
        $newline = $matches[0] ?? PHP_EOL;

        if ($assignment !== null) {
            $raw = $assignment['raw'];
            preg_match('/^(?:[ \t]*export[ \t]+|[ \t]+)/', $raw, $prefixMatch);
            $line = ($prefixMatch[0] ?? '') . $line . self::suffix($raw);
            $start = $assignment['start'];
            $length = $assignment['end'] - $start;

            if ($lastReference <= $assignment['end']) {
                return substr_replace($contents, $line, $start, $length);
            }

            // Dotenv expands references in file order. Move the assignment after its last dependency.
            self::ensureMovePreservesReferences($key, substr($contents, $assignment['end'], $lastReference - $assignment['end']));
            $contents = substr_replace($contents, $newline . $line, $lastReference, 0);
            $length += substr($contents, $assignment['end'], 2) === "\r\n" ? 2 : 1;

            return substr_replace($contents, '', $start, $length);
        }

        if ($lastPrefix >= 0 && $lastPrefix >= $lastReference) {
            return substr_replace($contents, $newline . $line, $lastPrefix, 0);
        }

        if ($contents === '') {
            return $line;
        }

        if (! str_ends_with($contents, $newline)) {
            return $contents . $newline . $newline . $line;
        }

        $separator = $contents === $newline || str_ends_with($contents, $newline . $newline) ? '' : $newline;

        return $contents . $separator . $line . $newline;
    }

    private static function ensureMovePreservesReferences(string $key, #[SensitiveParameter] string $crossed): void
    {
        $reference = '${' . $key . '}';
        if (! str_contains($crossed, $reference)) {
            return;
        }

        // The assignment map keeps only the last definition. Earlier ones can still expand this key.
        foreach ((new Parser)->parse($crossed) as $entry) {
            $value = $entry->getValue()->getOrElse(null);
            foreach ($value?->getVars() ?? [] as $offset) {
                if (mb_substr($value->getChars(), $offset, mb_strlen($reference, 'UTF-8'), 'UTF-8') === $reference) {
                    throw new RuntimeException("Cannot move [{$key}] past [{$entry->getName()}], which references it. Move the dependencies of [{$key}] above it first.");
                }
            }
        }
    }

    private static function suffix(#[SensitiveParameter] string $raw): string
    {
        // A hash inside a quoted value leaves an incomplete entry when split there.
        $offset = 0;
        while (($hash = strpos($raw, '#', $offset)) !== false) {
            $before = substr($raw, 0, $hash);
            if (EntryParser::parse($before)->success()->isDefined()) {
                return substr($raw, strlen(rtrim($before, " \t")));
            }

            $offset = $hash + 1;
        }

        return substr($raw, strlen(rtrim($raw, " \t")));
    }

    /** @return array<array-key, Assignment> */
    private function parse(#[SensitiveParameter] string $contents): array
    {
        // Dotenv normalizes multiline values. Keep byte offsets into the original file for edits.
        $lines = preg_split('/\r\n|\r|\n/', $contents, -1, PREG_SPLIT_OFFSET_CAPTURE);
        assert($lines !== false);
        $assignments = [];
        $index = 0;

        foreach (Lines::process(array_column($lines, 0)) as $raw) {
            $first = explode("\n", $raw, 2)[0];
            while ($lines[$index][0] !== $first) {
                ++$index;
            }

            $parsed = EntryParser::parse($raw)->success();
            if (! $parsed->isDefined()) {
                throw new InvalidFileException('Invalid environment entry at line ' . ($index + 1) . " in [{$this->path}]. Check the Dotenv syntax.");
            }

            $entry = $parsed->get();
            $start = $lines[$index][1];
            $index += substr_count($raw, "\n");
            $assignments[$entry->getName()] = [
                'start' => $start,
                'end' => $lines[$index][1] + strlen($lines[$index][0]),
                'raw' => $raw,
                'value' => $entry->getValue()->getOrElse(null),
            ];
            ++$index;
        }

        return $assignments;
    }

    /**
     * Get the basic permission bits for an environment file.
     */
    private static function fileMode(string $path): int
    {
        clearstatcache(true, $path);

        $mode = @fileperms($path);

        if ($mode === false) {
            throw new RuntimeException("Unable to read permissions for environment file [{$path}].");
        }

        return $mode & 0777;
    }
}
