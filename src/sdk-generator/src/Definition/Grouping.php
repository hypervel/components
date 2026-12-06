<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Closure;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;

use function array_key_exists;
use function ksort;

class Grouping
{
    private bool $allTags = false;

    /** @var list<array{operation: string, tag: string}> */
    private array $primaryTags = [];

    /** @var null|(Closure(OperationMetadata): (null|ResourcePath)) */
    private ?Closure $resolver = null;

    /**
     * Expose each request through every declared tag's resource.
     */
    public function allTags(bool $expose = true): static
    {
        $this->allTags = $expose;

        return $this;
    }

    /**
     * Choose one of an operation's declared tags as its primary resource.
     */
    public function primaryTag(string $operation, string $tag): static
    {
        $this->primaryTags[] = ['operation' => $operation, 'tag' => $tag];

        return $this;
    }

    /**
     * Resolve a resource hierarchy, returning null to use ordinary tag grouping.
     *
     * @param Closure(OperationMetadata): (null|ResourcePath) $resolver
     */
    public function resolveUsing(Closure $resolver): static
    {
        $this->resolver = $resolver;

        return $this;
    }

    /**
     * Freeze grouping without executing callbacks or reading operations.
     */
    public function freeze(string $definition): GroupingConfiguration
    {
        $primaryTags = [];

        foreach ($this->primaryTags as ['operation' => $operation, 'tag' => $tag]) {
            if (array_key_exists($operation, $primaryTags)) {
                throw new InvalidDefinitionException("Duplicate primary-tag rule for [{$operation}] in [{$definition}].");
            }

            $primaryTags[$operation] = $tag;
        }

        ksort($primaryTags, SORT_STRING);

        return new GroupingConfiguration($definition, $this->allTags, $primaryTags, $this->resolver);
    }
}
