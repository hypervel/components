<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\GenerationException;

use function array_values;
use function strtolower;

class ArtifactRegistry
{
    /** @var array<string, GeneratedType> */
    private array $classes = [];

    /** @var array<string, GeneratedType> */
    private array $paths = [];

    /**
     * Register one artifact after effective schema sharing has been resolved.
     */
    public function add(GeneratedType $artifact): void
    {
        $name = strtolower($artifact->className());
        $previous = $this->classes[$name] ?? $this->paths[$artifact->path()] ?? null;

        if ($previous !== null) {
            throw new GenerationException("Generated artifacts [{$previous->className()}] at [{$previous->source()->location}] and [{$artifact->className()}] at [{$artifact->source()->location}] share a PHP name or output path [{$artifact->path()}]. Configure distinct names.");
        }

        $this->classes[$name] = $artifact;
        $this->paths[$artifact->path()] = $artifact;
    }

    /**
     * Return artifacts in their generation dependency order.
     *
     * @return list<GeneratedType>
     */
    public function all(): array
    {
        return array_values($this->classes);
    }
}
