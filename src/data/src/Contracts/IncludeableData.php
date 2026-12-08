<?php

declare(strict_types=1);

namespace Hypervel\Data\Contracts;

use Closure;
use Hypervel\Data\Support\Partials\PartialsDefinition;

interface IncludeableData
{
    /**
     * Include the given properties.
     */
    public function include(string ...$includes): static;

    /**
     * Include the given properties for every transformation.
     */
    public function includePermanently(string ...$includes): static;

    /**
     * Exclude the given properties.
     */
    public function exclude(string ...$excludes): static;

    /**
     * Exclude the given lazy properties for every transformation.
     */
    public function excludePermanently(string ...$excludes): static;

    /**
     * Include only the given properties.
     */
    public function only(string ...$only): static;

    /**
     * Include only the given properties for every transformation.
     */
    public function onlyPermanently(string ...$only): static;

    /**
     * Include every property except the given properties.
     */
    public function except(string ...$except): static;

    /**
     * Exclude the given properties for every transformation.
     */
    public function exceptPermanently(string ...$except): static;

    /**
     * Include a property when the condition passes.
     */
    public function includeWhen(string $include, bool|Closure $condition, bool $permanent = false): static;

    /**
     * Exclude a property when the condition passes.
     */
    public function excludeWhen(string $exclude, bool|Closure $condition, bool $permanent = false): static;

    /**
     * Include only a property when the condition passes.
     */
    public function onlyWhen(string $only, bool|Closure $condition, bool $permanent = false): static;

    /**
     * Exclude a property when the condition passes.
     */
    public function exceptWhen(string $except, bool|Closure $condition, bool $permanent = false): static;

    /**
     * Determine whether this object has partial definitions.
     */
    public function hasPartialsDefinition(): bool;

    /**
     * Get the current partial definitions.
     */
    public function getPartialsDefinition(): PartialsDefinition;
}
