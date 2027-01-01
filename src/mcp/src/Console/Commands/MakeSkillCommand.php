<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Console\Commands;

use Hypervel\Console\GeneratorCommand;
use Hypervel\Support\Str;
use Symfony\Component\Console\Input\InputOption;

use function dirname;
use function str_repeat;
use function str_replace;
use function strlen;
use function substr;
use function substr_count;

class MakeSkillCommand extends GeneratorCommand
{
    protected ?string $name = 'make:mcp-skill';

    protected string $description = 'Create a new MCP skill class and SKILL.md file';

    protected string $type = 'Skill';

    /**
     * Generate the skill class and its SKILL.md file.
     */
    protected function generate(): void
    {
        $skillName = $this->skillName();

        if ($skillName === '') {
            $this->fail("The skill name [{$this->getNameInput()}] must contain at least one letter or number.");
        }

        if (strlen($skillName) > 64) {
            $this->fail("The skill name [{$skillName}] must not be longer than 64 characters.");
        }

        parent::generate();

        $this->createSkillFile();
    }

    /**
     * Create the skill's SKILL.md file if missing or forced.
     */
    protected function createSkillFile(): void
    {
        $name = $this->skillName();
        $path = ($this->localModule()?->path() ?? $this->paths()->root) . "/resources/skills/{$name}/SKILL.md";

        $this->queueFile($path, str_replace(
            ['{{ name }}', '{{ title }}'],
            [$name, Str::headline(class_basename($this->getNameInput()))],
            $this->files->get($this->paths()->stub(dirname(__DIR__, 3) . '/stubs/mcp-skill.md.stub')),
        ), 'Skill file', reuse: true);
    }

    /**
     * Get the skill class stub.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(dirname(__DIR__, 3) . '/stubs/mcp-skill.stub');
    }

    /**
     * Get the default skill namespace.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return "{$rootNamespace}\\Mcp\\Skills";
    }

    /**
     * Build the skill class with its directory path.
     */
    protected function buildClass(string $name): string
    {
        $path = "skills/{$this->skillName()}";
        if ($this->paths()->package && ! $this->localModule()) {
            $directory = dirname($this->getPath($name));
            $levels = substr_count(substr($directory, strlen($this->paths()->root)), '/');

            $expression = "__DIR__ . '/" . str_repeat('../', $levels) . "resources/{$path}'";
        } else {
            $expression = "'{$path}'";
        }

        return str_replace('{{ path }}', $expression, parent::buildClass($name));
    }

    /**
     * Derive the slugged skill name from the class input.
     */
    protected function skillName(): string
    {
        return Str::slug(Str::kebab(class_basename($this->getNameInput())));
    }

    /**
     * Get the generation options.
     *
     * @return array<int, array<int, int|string>>
     */
    protected function getOptions(): array
    {
        return [
            ['force', 'f', InputOption::VALUE_NONE, 'Create the class and SKILL.md even if the skill already exists'],
        ];
    }
}
