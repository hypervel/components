<?php

declare(strict_types=1);

namespace Hypervel\Ai\Skills;

use Stringable;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

use function basename;
use function file_get_contents;
use function is_file;
use function is_scalar;
use function is_string;
use function preg_match;
use function rtrim;
use function trim;

class Skill
{
    /**
     * Create a new skill instance.
     *
     * @param array<string, string|Stringable> $files
     */
    public function __construct(
        public readonly string $name,
        public readonly Stringable|string $description,
        public readonly Stringable|string $instructions,
        public readonly array $files = [],
        public readonly ?string $path = null,
    ) {
    }

    /**
     * Create a skill from a directory containing a SKILL.md file.
     */
    public static function fromDirectory(string $directory): ?self
    {
        $directory = rtrim($directory, '/');

        if (! is_file($file = $directory . '/SKILL.md')) {
            return null;
        }

        if (preg_match('/(*ANYCRLF)\A(?:\xEF\xBB\xBF)?---[ \t]*\R(.*?)^---[ \t]*(?:\R|\z)(.*)\z/ms', (string) file_get_contents($file), $matches) !== 1) {
            return null;
        }

        try {
            $frontmatter = (array) Yaml::parse($matches[1]);
        } catch (ParseException $exception) {
            $exception->setParsedFile($file);

            throw $exception;
        }

        $description = $frontmatter['description'] ?? null;

        if (! is_string($description) || blank($description)) {
            return null;
        }

        $name = $frontmatter['name'] ?? null;

        return new self(
            name: is_scalar($name) && ! blank($name) ? (string) $name : basename($directory),
            description: $description,
            instructions: trim($matches[2]),
            path: $directory,
        );
    }
}
