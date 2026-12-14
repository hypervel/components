<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Auth\Access;

use Hypervel\Auth\Access\AuthorizationException;
use Hypervel\Auth\Access\Response;
use UnitEnum;

interface Authorizable
{
    /**
     * Determine if the given ability should be granted for the entity.
     *
     * @throws AuthorizationException
     */
    public function authorize(UnitEnum|string $ability, mixed $arguments = []): Response;

    /**
     * Determine if the entity has a given ability.
     *
     * @param iterable<array-key, string|UnitEnum>|string|UnitEnum $abilities
     */
    public function can(iterable|UnitEnum|string $abilities, mixed $arguments = []): bool;

    /**
     * Determine if the entity has any of the given abilities.
     *
     * @param iterable<array-key, string|UnitEnum>|string|UnitEnum $abilities
     */
    public function canAny(iterable|UnitEnum|string $abilities, mixed $arguments = []): bool;

    /**
     * Determine if the entity does not have the given abilities.
     *
     * @param iterable<array-key, string|UnitEnum>|string|UnitEnum $abilities
     */
    public function cant(iterable|UnitEnum|string $abilities, mixed $arguments = []): bool;

    /**
     * Determine if the entity does not have the given abilities.
     *
     * @param iterable<array-key, string|UnitEnum>|string|UnitEnum $abilities
     */
    public function cannot(iterable|UnitEnum|string $abilities, mixed $arguments = []): bool;
}
