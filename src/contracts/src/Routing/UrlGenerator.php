<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Routing;

use BackedEnum;
use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Routing\Exceptions\UrlGenerationException;
use Hypervel\Routing\Route;
use Hypervel\Support\Attributes\BootOnly;
use InvalidArgumentException;

interface UrlGenerator
{
    /**
     * Get the full URL for the current request.
     */
    public function full(): string;

    /**
     * Get the current URL for the request.
     */
    public function current(): string;

    /**
     * Get the URL for the previous request.
     */
    public function previous(false|string $fallback = false): string;

    /**
     * Get the previous path info for the request.
     */
    public function previousPath(false|string $fallback = false): string;

    /**
     * Generate an absolute URL to the given path.
     */
    public function to(string $path, mixed $extra = [], ?bool $secure = null): string;

    /**
     * Generate an absolute URL with the given query parameters.
     *
     * @param array<array-key, mixed> $query
     */
    public function query(string $path, array $query = [], mixed $extra = [], ?bool $secure = null): string;

    /**
     * Generate a secure, absolute URL to the given path.
     */
    public function secure(string $path, mixed $parameters = []): string;

    /**
     * Generate the URL to an application asset.
     */
    public function asset(string $path, ?bool $secure = null): string;

    /**
     * Get the default scheme for a raw URL.
     */
    public function formatScheme(?bool $secure = null): string;

    /**
     * Create a signed route URL for a named route.
     *
     * @throws InvalidArgumentException
     */
    public function signedRoute(BackedEnum|string $name, mixed $parameters = [], DateInterval|DateTimeInterface|int|null $expiration = null, bool $absolute = true): string;

    /**
     * Create a temporary signed route URL for a named route.
     */
    public function temporarySignedRoute(BackedEnum|string $name, DateInterval|DateTimeInterface|int $expiration, mixed $parameters = [], bool $absolute = true): string;

    /**
     * Get the URL to a named route.
     *
     * @throws InvalidArgumentException
     * @throws UrlGenerationException
     */
    public function route(BackedEnum|string $name, mixed $parameters = [], bool $absolute = true): string;

    /**
     * Get the URL for a given route instance.
     *
     * @throws UrlGenerationException
     */
    public function toRoute(Route $route, mixed $parameters, bool $absolute): string;

    /**
     * Get the URL to a controller action.
     *
     * @param array<int, string>|string $action
     */
    public function action(array|string $action, mixed $parameters = [], bool $absolute = true): string;

    /**
     * Register the default route parameter resolver.
     *
     * When called on a worker-shared URL generator, the callback persists for
     * the worker lifetime and is evaluated for subsequent route generations
     * across all coroutines.
     *
     * @param null|(Closure(): ?array<string, mixed>) $resolver
     */
    #[BootOnly(whenShared: true)]
    public function resolveDefaultsUsing(?Closure $resolver): void;

    /**
     * Set the default named parameters used by the URL generator.
     *
     * Inside a coroutine the defaults apply to that coroutine's request, job,
     * scheduled task or command. Outside one, as when a service provider
     * boots, they apply to everything the worker handles afterwards.
     *
     * @param array<string, mixed> $defaults
     */
    public function defaults(array $defaults): void;

    /**
     * Get the effective default named parameters used by the URL generator.
     *
     * @return array<string, mixed>
     */
    public function getDefaultParameters(): array;

    /**
     * Replace the default route parameters for the current coroutine.
     *
     * @param null|array<string, mixed> $defaults
     */
    public function useDefaults(?array $defaults): void;

    /**
     * Get the default route parameter overrides for the current coroutine.
     *
     * @return array<string, mixed>
     */
    public function getDefaultParameterOverrides(): array;

    /**
     * Force the scheme for URLs.
     *
     * When called on a worker-shared URL generator, the scheme persists for
     * the worker lifetime and affects subsequent requests across coroutines.
     */
    #[BootOnly(whenShared: true)]
    public function forceScheme(?string $scheme): void;

    /**
     * Get the forced scheme for URLs.
     */
    public function getForcedScheme(): ?string;

    /**
     * Register the URL origin resolver.
     *
     * When called on a worker-shared URL generator, the callback persists for
     * the worker lifetime and is evaluated for subsequent URL generations
     * across all coroutines.
     *
     * @param null|(Closure(): ?string) $resolver
     */
    #[BootOnly(whenShared: true)]
    public function resolveOriginUsing(?Closure $resolver): void;

    /**
     * Set the URL origin for the current coroutine.
     */
    public function useOrigin(?string $root): void;

    /**
     * Get the URL origin override for the current coroutine.
     */
    public function getForcedOrigin(): ?string;

    /**
     * Set the asset URL origin for the current coroutine.
     */
    public function useAssetOrigin(?string $root): void;

    /**
     * Get the asset URL origin override for the current coroutine.
     */
    public function getForcedAssetOrigin(): ?string;

    /**
     * Set a callback to be used to format the host of generated URLs.
     *
     * When called on a worker-shared URL generator, the callback persists for
     * the worker lifetime and affects every subsequent request.
     *
     * @param Closure(string, ?Route): string $callback
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function formatHostUsing(Closure $callback): static;

    /**
     * Get the root controller namespace.
     */
    public function getRootControllerNamespace(): ?string;

    /**
     * Set the root controller namespace.
     *
     * When called on a worker-shared URL generator, the namespace persists for
     * the worker lifetime and affects every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setRootControllerNamespace(string $rootNamespace): static;
}
