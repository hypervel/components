<?php

declare(strict_types=1);

namespace Hypervel\Contracts\View;

use Closure;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Support\Attributes\BootOnly;

interface Factory
{
    /**
     * Determine if a given view exists.
     */
    public function exists(string $view): bool;

    /**
     * Get the evaluated view contents for the given path.
     *
     * @param array<string, mixed>|Arrayable<array<array-key, mixed>> $data
     * @param array<string, mixed> $mergeData
     */
    public function file(string $path, Arrayable|array $data = [], array $mergeData = []): View;

    /**
     * Get the evaluated view contents for the given view.
     *
     * @param array<string, mixed>|Arrayable<array<array-key, mixed>> $data
     * @param array<string, mixed> $mergeData
     */
    public function make(string $view, Arrayable|array $data = [], array $mergeData = []): View;

    /**
     * Get the first view that actually exists from the given list.
     *
     * @param array<int, string> $views
     * @param array<string, mixed>|Arrayable<array<array-key, mixed>> $data
     * @param array<string, mixed> $mergeData
     */
    public function first(array $views, Arrayable|array $data = [], array $mergeData = []): View;

    /**
     * Get the rendered content of the view based on a given condition.
     *
     * @param array<string, mixed>|Arrayable<array<array-key, mixed>> $data
     * @param array<string, mixed> $mergeData
     */
    public function renderWhen(bool $condition, string $view, Arrayable|array $data = [], array $mergeData = []): string;

    /**
     * Get the rendered content of the view based on the negation of a given condition.
     *
     * @param array<string, mixed>|Arrayable<array<array-key, mixed>> $data
     * @param array<string, mixed> $mergeData
     */
    public function renderUnless(bool $condition, string $view, Arrayable|array $data = [], array $mergeData = []): string;

    /**
     * Get the rendered contents of a partial from a loop.
     *
     * @param array<array-key, mixed> $data
     */
    public function renderEach(string $view, array $data, string $iterator, string $empty = 'raw|'): string;

    /**
     * Add a piece of shared data to the environment.
     *
     * Shared data persists on the singleton factory for the worker lifetime
     * and is visible to every request handled by that worker.
     *
     * @param array<string, mixed>|string $key
     */
    #[BootOnly(whenShared: true)]
    public function share(array|string $key, mixed $value = null): mixed;

    /**
     * Get an item from the shared data.
     */
    public function shared(string $key, mixed $default = null): mixed;

    /**
     * Get all of the shared data for the environment.
     *
     * @return array<string, mixed>
     */
    public function getShared(): array;

    /**
     * Register a view composer event.
     *
     * When the dispatcher is the application's worker-shared dispatcher, the
     * listener persists for the worker lifetime and affects every subsequent request.
     *
     * @param array<int, string>|string $views
     * @return list<null|Closure>
     */
    public function composer(array|string $views, Closure|string $callback): array;

    /**
     * Register multiple view composers via an array.
     *
     * When the dispatcher is the application's worker-shared dispatcher, the
     * listeners persist for the worker lifetime and affect every subsequent request.
     *
     * @param array<string, array<int, string>|string> $composers
     * @return list<null|Closure>
     */
    public function composers(array $composers): array;

    /**
     * Register a view creator event.
     *
     * When the dispatcher is the application's worker-shared dispatcher, the
     * listener persists for the worker lifetime and affects every subsequent request.
     *
     * @param array<int, string>|string $views
     * @return list<null|Closure>
     */
    public function creator(array|string $views, Closure|string $callback): array;

    /**
     * Add a location to the array of view locations.
     *
     * The location persists on the shared factory's finder for the worker
     * lifetime and affects every subsequent request.
     */
    #[BootOnly(whenShared: true)]
    public function addLocation(string $location): void;

    /**
     * Prepend a location to the array of view locations.
     *
     * The location persists on the shared factory's finder for the worker
     * lifetime and affects every subsequent request.
     */
    #[BootOnly(whenShared: true)]
    public function prependLocation(string $location): void;

    /**
     * Add a new namespace to the loader.
     *
     * The namespace persists on the shared factory's finder for the worker
     * lifetime and affects every subsequent request.
     *
     * @param array<int, string>|string $hints
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function addNamespace(string $namespace, string|array $hints): static;

    /**
     * Prepend a new namespace to the loader.
     *
     * The namespace persists on the shared factory's finder for the worker
     * lifetime and affects every subsequent request.
     *
     * @param array<int, string>|string $hints
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function prependNamespace(string $namespace, string|array $hints): static;

    /**
     * Replace the namespace hints for the given namespace.
     *
     * The namespace persists on the shared factory's finder for the worker
     * lifetime and affects every subsequent request.
     *
     * @param array<int, string>|string $hints
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function replaceNamespace(string $namespace, string|array $hints): static;

    /**
     * Register a valid view extension and its engine.
     *
     * On the shared factory, the extension persists for the worker lifetime and
     * affects every subsequent request. A given resolver is also registered on
     * the engine resolver, which cloned factories share and which is usually the
     * application's worker-shared resolver.
     */
    #[BootOnly(whenShared: true)]
    public function addExtension(string $extension, string $engine, ?Closure $resolver = null): void;

    /**
     * Flush the cache of located views.
     */
    public function flushFinderCache(): void;
}
