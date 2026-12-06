<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Closure;
use Hypervel\Saloon\Enums\Method;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Nette\PhpGenerator\Helpers as PhpHelpers;

use function array_change_key_case;
use function array_key_exists;
use function array_keys;
use function implode;
use function is_string;
use function preg_match;
use function serialize;
use function str_starts_with;
use function strtolower;

class Naming
{
    /** @var list<array{schema: string, name: string, source: ?string}> */
    private array $schemas = [];

    /** @var list<array{operation: string, name: string, source: ?string, path: ?string, method: ?string}> */
    private array $operations = [];

    /** @var list<array{resource: ResourcePath, name: string, source: ?string}> */
    private array $resources = [];

    /** @var list<array{schema: string, property: string, name: string, source: ?string}> */
    private array $properties = [];

    /** @var null|Closure(string, NameKind, SourceNode, list<SourceTarget>): ?string */
    private ?Closure $resolver = null;

    /**
     * Rename a schema's PHP base before artifact role suffixes are added.
     */
    public function schema(string $schema, string $name, ?string $source = null): static
    {
        $this->schemas[] = ['schema' => $schema, 'name' => $name, 'source' => $source];

        return $this;
    }

    /**
     * Rename an operation, qualifying its occurrence when its identifier is reused.
     */
    public function operation(string $operation, string $name, ?string $source = null, ?string $path = null, Method|string|null $method = null): static
    {
        $this->operations[] = [
            'operation' => $operation,
            'name' => $name,
            'source' => $source,
            'path' => $path,
            'method' => $method instanceof Method ? $method->value : $method,
        ];

        return $this;
    }

    /**
     * Rename a resource class at an exact hierarchy of literal labels.
     */
    public function resource(string|ResourcePath $resource, string $name, ?string $source = null): static
    {
        $this->resources[] = [
            'resource' => is_string($resource) ? ResourcePath::make($resource) : $resource,
            'name' => $name,
            'source' => $source,
        ];

        return $this;
    }

    /**
     * Rename a PHP property without changing its literal wire key.
     */
    public function property(string $schema, string $property, string $name, ?string $source = null): static
    {
        $this->properties[] = ['schema' => $schema, 'property' => $property, 'name' => $name, 'source' => $source];

        return $this;
    }

    /**
     * Resolve names without an exact override, returning null to retain the default.
     *
     * @param Closure(string, NameKind, SourceNode, list<SourceTarget>): ?string $resolver
     */
    public function resolveUsing(Closure $resolver): static
    {
        $this->resolver = $resolver;

        return $this;
    }

    /**
     * Validate explicit PHP identifiers and source qualifications before loading.
     *
     * @param array<string, SourceConfiguration> $sources
     */
    public function freeze(string $definition, array $sources): NamingConfiguration
    {
        $keywords = array_change_key_case(PhpHelpers::Keywords);

        foreach (['schema' => $this->schemas, 'operation' => $this->operations, 'resource' => $this->resources, 'property' => $this->properties] as $kind => $rules) {
            $registered = [];

            foreach ($rules as $rule) {
                $name = $rule['name'];

                if (! PhpHelpers::isIdentifier($name)
                    || ($kind !== 'property' && isset($keywords[strtolower($name)]))
                    || ($kind === 'property' && $name === 'this')) {
                    throw new InvalidDefinitionException("Invalid {$kind} PHP name [{$name}] in [{$definition}].");
                }

                if ($rule['source'] !== null && ! array_key_exists($rule['source'], $sources)) {
                    throw new InvalidDefinitionException("Naming source [{$rule['source']}] in [{$definition}] is not configured. Available sources: " . implode(', ', array_keys($sources)) . '.');
                }

                $identity = $rule;
                unset($identity['name']);

                if ($kind === 'resource') {
                    $identity['resource'] = $rule['resource']->segments;
                }

                $key = serialize($identity);

                if (isset($registered[$key])) {
                    throw new InvalidDefinitionException("Duplicate {$kind} naming rule in [{$definition}].");
                }

                $registered[$key] = true;
            }
        }

        foreach ($this->operations as $rule) {
            if ($rule['path'] !== null && ! str_starts_with($rule['path'], '/')) {
                throw new InvalidDefinitionException("Operation naming path [{$rule['path']}] in [{$definition}] must start with [/].");
            }

            if ($rule['method'] !== null && ! preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', $rule['method'])) {
                throw new InvalidDefinitionException("Invalid operation naming method [{$rule['method']}] in [{$definition}].");
            }
        }

        return new NamingConfiguration($definition, $this->schemas, $this->operations, $this->resources, $this->properties, $this->resolver);
    }
}
