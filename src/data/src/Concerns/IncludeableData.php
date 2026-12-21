<?php

declare(strict_types=1);

namespace Hypervel\Data\Concerns;

use Closure;
use Hypervel\Data\Contracts\IncludeableData as IncludeableDataContract;
use Hypervel\Data\Support\Partials\ForwardsToPartialsDefinition;
use Hypervel\Data\Support\Partials\PartialsDefinition;

/**
 * @phpstan-require-implements IncludeableDataContract
 */
trait IncludeableData
{
    use ForwardsToPartialsDefinition;

    /**
     * Null before defaults are inspected, false when they are empty, or the mutable definition store.
     */
    protected PartialsDefinition|false|null $_partialDefinitions = null;

    /**
     * Determine whether this object has partial definitions.
     *
     * @phpstan-impure
     */
    public function hasPartialsDefinition(): bool
    {
        if ($this->_partialDefinitions instanceof PartialsDefinition) {
            return ! $this->_partialDefinitions->isEmpty();
        }

        if ($this->_partialDefinitions === false) {
            return false;
        }

        $includes = $this->includeProperties();
        $excludes = $this->excludeProperties();
        $only = $this->onlyProperties();
        $except = $this->exceptProperties();

        if ($includes === [] && $excludes === [] && $only === [] && $except === []) {
            $this->_partialDefinitions = false;

            return false;
        }

        $partialDefinitions = new PartialsDefinition;
        $partialDefinitions->addDefaults('include', $includes);
        $partialDefinitions->addDefaults('exclude', $excludes);
        $partialDefinitions->addDefaults('only', $only);
        $partialDefinitions->addDefaults('except', $except);

        if ($partialDefinitions->isEmpty()) {
            $this->_partialDefinitions = false;

            return false;
        }

        $this->_partialDefinitions = $partialDefinitions;

        return true;
    }

    /**
     * Get the current partial definitions.
     */
    public function getPartialsDefinition(): PartialsDefinition
    {
        if ($this->_partialDefinitions instanceof PartialsDefinition) {
            return $this->_partialDefinitions;
        }

        if ($this->_partialDefinitions === null) {
            // Initialize class-owned defaults before creating an empty store for explicit writes.
            $this->hasPartialsDefinition();

            if ($this->_partialDefinitions instanceof PartialsDefinition) {
                return $this->_partialDefinitions;
            }
        }

        $this->_partialDefinitions = new PartialsDefinition;

        return $this->_partialDefinitions;
    }

    /**
     * Get class-owned permanent include definitions.
     *
     * @return array<array-key, bool|Closure|string>
     */
    protected function includeProperties(): array
    {
        return [];
    }

    /**
     * Get class-owned permanent exclude definitions.
     *
     * @return array<array-key, bool|Closure|string>
     */
    protected function excludeProperties(): array
    {
        return [];
    }

    /**
     * Get class-owned permanent only definitions.
     *
     * @return array<array-key, bool|Closure|string>
     */
    protected function onlyProperties(): array
    {
        return [];
    }

    /**
     * Get class-owned permanent except definitions.
     *
     * @return array<array-key, bool|Closure|string>
     */
    protected function exceptProperties(): array
    {
        return [];
    }
}
