<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Auth;

use InvalidArgumentException;
use UnitEnum;

interface Factory
{
    /**
     * Get a guard instance by name.
     */
    public function guard(UnitEnum|string|null $name = null): Guard|StatefulGuard;

    /**
     * Get the default authentication driver name.
     */
    public function getDefaultDriver(): string;

    /**
     * Set the default authentication driver name.
     */
    public function setDefaultDriver(UnitEnum|string $name): void;

    /**
     * Set the default guard the factory should serve.
     */
    public function shouldUse(UnitEnum|string|null $name): void;

    /**
     * Create the user provider implementation for the driver.
     *
     * @throws InvalidArgumentException
     */
    public function createUserProvider(?string $provider = null): ?UserProvider;

    /**
     * Get the user provider name declared by the given guard.
     */
    public function getUserProviderName(UnitEnum|string|null $guard = null): ?string;
}
