<?php

declare(strict_types=1);

namespace Hypervel\Pennant\Contracts;

use Hypervel\Support\Attributes\BootOrTestsOnly;

interface Driver
{
    /**
     * Define an initial feature flag state resolver.
     *
     * On a shared store, the definition persists for the worker lifetime and
     * applies to every subsequent request.
     *
     * @param (callable(mixed $scope): mixed) $resolver
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function define(string $feature, callable $resolver): void;

    /**
     * Retrieve the names of all defined features.
     *
     * @return array<string>
     */
    public function defined(): array;

    /**
     * Get multiple feature flag values.
     *
     * @param array<string, array<int, mixed>> $features
     * @return array<string, array<int, mixed>>
     */
    public function getAll(array $features): array;

    /**
     * Retrieve a feature flag's value.
     */
    public function get(string $feature, mixed $scope): mixed;

    /**
     * Set a feature flag's value.
     */
    public function set(string $feature, mixed $scope, mixed $value): void;

    /**
     * Set a feature flag's value for all scopes.
     */
    public function setForAllScopes(string $feature, mixed $value): void;

    /**
     * Delete a feature flag's value.
     */
    public function delete(string $feature, mixed $scope): void;

    /**
     * Purge the given features from storage, or every feature when null is given.
     *
     * @param null|array<array-key, string> $features
     */
    public function purge(?array $features): void;
}
