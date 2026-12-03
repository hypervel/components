<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server\Skills;

use Hypervel\Mcp\Server\Skill;
use InvalidArgumentException;
use ReflectionMethod;
use Stringable;
use Symfony\Component\Yaml\Yaml;

class InlineSkill extends Skill
{
    /**
     * Create a skill from its instructions and supporting files.
     *
     * @param array<array-key, string|Stringable> $files
     */
    public function __construct(
        public readonly string $name,
        public readonly Stringable|string $description,
        public readonly Stringable|string $instructions,
        public readonly array $files = [],
    ) {
    }

    /**
     * Get the skill's name for frontmatter validation.
     */
    public function path(): string
    {
        return $this->name;
    }

    /**
     * List the skill's files after checking its size limits.
     */
    public function files(): array
    {
        $contents = $this->contents();

        if (count($contents) > self::MAX_FILES || array_sum(array_map(strlen(...), $contents)) > self::MAX_SIZE) {
            throw new InvalidArgumentException(sprintf('The skill [%s] must not contain more than %d files or %d MiB.', $this->name, self::MAX_FILES, self::MAX_SIZE / 1_048_576));
        }

        $files = array_map(strval(...), array_keys($contents));

        sort($files);

        return $files;
    }

    /**
     * Read a file from the inline skill.
     */
    public function read(string $file): string
    {
        // A manifest reads each file separately. Only a custom contents() needs to render the entire map here.
        if (static::class !== self::class && (new ReflectionMethod($this, 'contents'))->class !== self::class) {
            return $this->contents()[$file] ?? throw new InvalidArgumentException("The skill file [{$file}] is not readable.");
        }

        return $file === 'SKILL.md' ? $this->markdown()
            : (string) ($this->files[$file] ?? throw new InvalidArgumentException("The skill file [{$file}] is not readable."));
    }

    /**
     * Render the generated Markdown and supporting files.
     *
     * @return array<array-key, string>
     */
    protected function contents(): array
    {
        return ['SKILL.md' => $this->markdown()] + array_map(strval(...), $this->files);
    }

    /**
     * Render the skill instructions with their YAML frontmatter.
     */
    private function markdown(): string
    {
        $frontmatter = Yaml::dump(['name' => $this->name, 'description' => (string) $this->description]);

        return "---\n{$frontmatter}---\n\n{$this->instructions}\n";
    }
}
