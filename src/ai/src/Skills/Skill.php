<?php

declare(strict_types=1);

namespace Hypervel\Ai\Skills;

use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Exceptions\ConversionException;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Frontmatter;
use Stringable;

use function basename;
use function is_file;
use function is_scalar;
use function is_string;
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

        // Use hypervel/yaml instead of symfony/yaml (upstream Laravel) for framing and YAML 1.2 parsing.
        $parts = Frontmatter::split((string) file_get_contents($file));

        if (! $parts->hasFrontmatter()) {
            return null;
        }

        try {
            $frontmatter = $parts->metadata();
        } catch (ParseException $exception) {
            if ($exception->diagnostic->code === 'NON_MAPPING_ROOT') {
                return null;
            }

            $diagnostic = $exception->diagnostic;

            throw new ParseException(new Diagnostic(
                $diagnostic->code,
                "{$diagnostic->message} in [{$file}]",
                $diagnostic->range,
                $diagnostic->severity,
                $diagnostic->position,
                $diagnostic->endPosition,
                $diagnostic->excerpt,
            ), $exception);
        } catch (ConversionException $exception) {
            throw new ConversionException(
                "{$exception->getMessage()} in [{$file}]",
                $exception->getCode(),
                $exception,
                $exception->range,
            );
        } catch (DepthLimitException $exception) {
            throw new DepthLimitException(
                "{$exception->getMessage()} in [{$file}]",
                $exception->getCode(),
                $exception,
            );
        }

        $description = $frontmatter['description'] ?? null;

        if (! is_string($description) || blank($description)) {
            return null;
        }

        $name = $frontmatter['name'] ?? null;

        return new self(
            name: (is_scalar($name) || $name instanceof BigInteger) && ! blank($name) ? (string) $name : basename($directory),
            description: $description,
            instructions: trim($parts->body()),
            path: $directory,
        );
    }
}
