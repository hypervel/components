<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\GeneratorCommand;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Http\Resources\Json\ResourceCollection;
use Hypervel\Http\Resources\JsonApi\JsonApiResource;
use Symfony\Component\Console\Input\InputOption;

use function is_a;
use function is_string;
use function is_subclass_of;
use function str_ends_with;
use function str_replace;
use function strcasecmp;
use function trim;

class ResourceMakeCommand extends GeneratorCommand
{
    protected ?string $name = 'make:resource';

    protected string $description = 'Create a new resource';

    protected string $type = 'Resource';

    protected function getOptions(): array
    {
        return [
            ['force', 'f', InputOption::VALUE_NONE, 'Create the class even if the resource already exists'],
            ['json-api', 'j', InputOption::VALUE_NONE, 'Create a JSON:API resource'],
            ['collects', null, InputOption::VALUE_REQUIRED, 'Create a collection for the given item resource'],
        ];
    }

    protected function getStub(): string
    {
        return $this->paths()->stub(__DIR__ . '/stubs/' . match (true) {
            $this->option('collects') !== null => 'resource-collection.stub',
            $this->option('json-api') => 'resource-json-api.stub',
            default => 'resource.stub',
        });
    }

    protected function buildClass(string $name): string
    {
        $item = $this->option('collects');
        if ($item === null && ! str_ends_with($name, 'Collection')) {
            return parent::buildClass($name);
        }

        if ($this->option('json-api')) {
            $this->fail('For JSON:API collections, call the item resource’s collection() method.');
        }

        if (! is_string($item) || trim($item) === '') {
            $this->fail('Specify the item resource with --collects=UserResource.');
        }

        $resource = $this->qualifyReference($item, $this->rootNamespace() . 'Http\Resources\\', 'make:resource');
        if (is_a($resource, JsonApiResource::class, true)) {
            $this->fail("Use {$resource}::collection() for JSON:API collections.");
        }

        if (strcasecmp($resource, $name) === 0 || ! is_subclass_of($resource, JsonResource::class)
            || is_a($resource, ResourceCollection::class, true)) {
            $this->fail("Expected an existing JSON item resource for --collects, got [{$resource}].");
        }

        $stub = parent::buildClass($name);
        $class = $this->replaceTypeImport($stub, 'resource', $resource, $name, 'ResourceCollection');

        return str_replace('{{ collects }}', $class, $stub);
    }

    /**
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace . '\Http\Resources';
    }
}
