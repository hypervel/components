<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Closure;
use Hypervel\Saloon\Enums\Method;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\Yaml\BigInteger;
use stdClass;

use function array_map;
use function array_values;
use function preg_match;
use function str_starts_with;
use function strlen;
use function trim;

/**
 * @phpstan-import-type SourceValue from SourceNode
 */
class OperationSelection
{
    /** @var array<'method'|'operation'|'path'|'source'|'tag', list<string>> */
    private array $includes = [];

    /** @var array<'method'|'operation'|'path'|'source'|'tag', list<string>> */
    private array $excludes = [];

    /** @var array<string, list<mixed>> */
    private array $includedExtensions = [];

    /** @var array<string, list<mixed>> */
    private array $excludedExtensions = [];

    private bool $excludeDeprecated = false;

    /** @var list<Closure(OperationMetadata): bool> */
    private array $predicates = [];

    /**
     * Include operations matching any of the given identifier patterns.
     */
    public function includeOperations(string ...$operations): static
    {
        $this->includes['operation'] = [...($this->includes['operation'] ?? []), ...array_values($operations)];

        return $this;
    }

    /**
     * Exclude operations matching any of the given identifier patterns.
     */
    public function excludeOperations(string ...$operations): static
    {
        $this->excludes['operation'] = [...($this->excludes['operation'] ?? []), ...array_values($operations)];

        return $this;
    }

    /**
     * Include operations with at least one of the given tags.
     */
    public function includeTags(string ...$tags): static
    {
        $this->includes['tag'] = [...($this->includes['tag'] ?? []), ...array_values($tags)];

        return $this;
    }

    /**
     * Exclude operations with any of the given tags.
     */
    public function excludeTags(string ...$tags): static
    {
        $this->excludes['tag'] = [...($this->excludes['tag'] ?? []), ...array_values($tags)];

        return $this;
    }

    /**
     * Include operations using one of the given HTTP methods.
     */
    public function includeMethods(Method|string ...$methods): static
    {
        $this->includes['method'] = [...($this->includes['method'] ?? []), ...array_map(static fn (Method|string $method): string => $method instanceof Method ? $method->value : $method, array_values($methods))];

        return $this;
    }

    /**
     * Exclude operations using any of the given HTTP methods.
     */
    public function excludeMethods(Method|string ...$methods): static
    {
        $this->excludes['method'] = [...($this->excludes['method'] ?? []), ...array_map(static fn (Method|string $method): string => $method instanceof Method ? $method->value : $method, array_values($methods))];

        return $this;
    }

    /**
     * Include operations whose paths match any of the given wildcard patterns.
     */
    public function includePaths(string ...$paths): static
    {
        $this->includes['path'] = [...($this->includes['path'] ?? []), ...array_values($paths)];

        return $this;
    }

    /**
     * Exclude operations whose paths match any of the given wildcard patterns.
     */
    public function excludePaths(string ...$paths): static
    {
        $this->excludes['path'] = [...($this->excludes['path'] ?? []), ...array_values($paths)];

        return $this;
    }

    /**
     * Include operations from one of the configured source keys.
     */
    public function includeSources(string ...$sources): static
    {
        $this->includes['source'] = [...($this->includes['source'] ?? []), ...array_values($sources)];

        return $this;
    }

    /**
     * Exclude operations from any of the configured source keys.
     */
    public function excludeSources(string ...$sources): static
    {
        $this->excludes['source'] = [...($this->excludes['source'] ?? []), ...array_values($sources)];

        return $this;
    }

    /**
     * Include operations with an extension equal to one of its configured values.
     *
     * @param SourceValue $value
     */
    public function includeExtension(string $name, array|stdClass|BigInteger|string|int|float|bool|null $value): static
    {
        $this->includedExtensions[$name][] = $value;

        return $this;
    }

    /**
     * Exclude operations with the given extension value.
     *
     * @param SourceValue $value
     */
    public function excludeExtension(string $name, array|stdClass|BigInteger|string|int|float|bool|null $value): static
    {
        $this->excludedExtensions[$name][] = $value;

        return $this;
    }

    /**
     * Omit deprecated operations.
     */
    public function excludeDeprecated(bool $exclude = true): static
    {
        $this->excludeDeprecated = $exclude;

        return $this;
    }

    /**
     * Require an operation to satisfy the given predicate.
     *
     * @param Closure(OperationMetadata): bool $predicate
     */
    public function where(Closure $predicate): static
    {
        $this->predicates[] = $predicate;

        return $this;
    }

    /**
     * Validate and snapshot filters before loading any provider document.
     */
    public function freeze(string $definition): SelectionConfiguration
    {
        foreach ([$this->includes, $this->excludes] as $filters) {
            foreach ($filters as $kind => $values) {
                foreach ($values as $value) {
                    if (trim($value) === '') {
                        throw new InvalidDefinitionException("The {$kind} selector in [{$definition}] must not be empty.");
                    }

                    if ($kind === 'method' && ! preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', $value)) {
                        throw new InvalidDefinitionException("Method selector [{$value}] in [{$definition}] must be an HTTP token.");
                    }
                }
            }
        }

        return new SelectionConfiguration(
            $definition,
            $this->includes,
            $this->excludes,
            $this->freezeExtensions($this->includedExtensions, $definition),
            $this->freezeExtensions($this->excludedExtensions, $definition),
            $this->excludeDeprecated,
            $this->predicates,
        );
    }

    /**
     * Copy extension values without retaining caller-owned mutable objects.
     *
     * @param array<string, list<mixed>> $extensions
     * @return array<string, list<SourceNode>>
     */
    private function freezeExtensions(array $extensions, string $definition): array
    {
        $result = [];

        foreach ($extensions as $name => $values) {
            if (! str_starts_with($name, 'x-') || strlen($name) === 2) {
                throw new InvalidDefinitionException("Extension selector [{$name}] in [{$definition}] must name an x- extension.");
            }

            foreach ($values as $value) {
                $result[$name][] = SourceNode::from($value, new SourcePointer($definition, 'configuration', $definition));
            }
        }

        return $result;
    }
}
