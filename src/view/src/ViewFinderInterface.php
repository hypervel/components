<?php

declare(strict_types=1);

namespace Hypervel\View;

use Hypervel\Support\Attributes\BootOnly;

interface ViewFinderInterface
{
    /**
     * Hint path delimiter value.
     *
     * @var non-empty-string
     */
    public const string HINT_PATH_DELIMITER = '::';

    /**
     * Get the fully-qualified location of the view.
     */
    public function find(string $view): string;

    /**
     * Add a location to the finder.
     *
     * On the shared factory's finder, request-time use changes view paths while
     * concurrent coroutines may still be resolving views.
     */
    #[BootOnly(whenShared: true)]
    public function addLocation(string $location): void;

    /**
     * Add a namespace hint to the finder.
     *
     * On the shared factory's finder, request-time use changes view hints while
     * concurrent coroutines may still be resolving views.
     *
     * @param array<int, string>|string $hints
     */
    #[BootOnly(whenShared: true)]
    public function addNamespace(string $namespace, string|array $hints): void;

    /**
     * Prepend a namespace hint to the finder.
     *
     * On the shared factory's finder, request-time use changes view hints while
     * concurrent coroutines may still be resolving views.
     *
     * @param array<int, string>|string $hints
     */
    #[BootOnly(whenShared: true)]
    public function prependNamespace(string $namespace, string|array $hints): void;

    /**
     * Replace the namespace hints for the given namespace.
     *
     * On the shared factory's finder, request-time use changes view hints while
     * concurrent coroutines may still be resolving views.
     *
     * @param array<int, string>|string $hints
     */
    #[BootOnly(whenShared: true)]
    public function replaceNamespace(string $namespace, string|array $hints): void;

    /**
     * Add a valid view extension to the finder.
     *
     * On the shared factory's finder, request-time use changes view extensions
     * while concurrent coroutines may still be resolving views.
     */
    #[BootOnly(whenShared: true)]
    public function addExtension(string $extension): void;

    /**
     * Flush the cache of located views.
     */
    public function flush(): void;

    /**
     * Prepend a location to the finder.
     *
     * On the shared factory's finder, request-time use changes view paths while
     * concurrent coroutines may still be resolving views.
     */
    #[BootOnly(whenShared: true)]
    public function prependLocation(string $location): void;

    /**
     * Get the active view paths.
     *
     * @return array<int, string>
     */
    public function getPaths(): array;

    /**
     * Get the namespace to file path hints.
     *
     * Hypervel pairs namespace registration with discovery on the contract.
     *
     * @return array<string, array<int, string>>
     */
    public function getHints(): array;
}
