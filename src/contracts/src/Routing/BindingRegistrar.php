<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Routing;

use Closure;
use Hypervel\Routing\Route;
use Hypervel\Support\Attributes\BootOnly;

interface BindingRegistrar
{
    /**
     * Add a new route parameter binder.
     *
     * When called on a worker-shared registrar, the binder persists for the
     * worker lifetime and runs on every subsequent route parameter resolution.
     *
     * @param (callable(string, Route): mixed)|string $binder
     */
    #[BootOnly(whenShared: true)]
    public function bind(string $key, string|callable $binder): void;

    /**
     * Register a model binder for a wildcard.
     *
     * When called on a worker-shared registrar, the model binder persists for
     * the worker lifetime and runs on every subsequent route parameter resolution.
     *
     * @param class-string $class
     * @param null|(Closure(string): mixed) $callback
     */
    #[BootOnly(whenShared: true)]
    public function model(string $key, string $class, ?Closure $callback = null): void;

    /**
     * Get the binding callback for a given binding.
     */
    public function getBindingCallback(string $key): ?Closure;
}
