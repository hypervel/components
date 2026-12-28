<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Session;

use Closure;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Http\Request;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Uri;
use RuntimeException;
use SessionHandlerInterface;
use UnitEnum;

interface Session
{
    /**
     * Get the name of the session.
     */
    public function getName(): string;

    /**
     * Set the name of the session.
     *
     * Mutates the shared session store name; per-request use races across
     * coroutines and changes the cookie name for concurrent requests.
     */
    #[BootOnly(whenShared: true)]
    public function setName(string $name): void;

    /**
     * Get the current session ID.
     */
    public function id(): string;

    /**
     * Get the current session ID.
     */
    public function getId(): string;

    /**
     * Set the session ID.
     */
    public function setId(?string $id): void;

    /**
     * Start the session, reading the data from a handler.
     */
    public function start(): bool;

    /**
     * Save the session data to storage.
     */
    public function save(): void;

    /**
     * Get all of the session data.
     *
     * @return array<array-key, mixed>
     */
    public function all(): array;

    /**
     * Checks if a key exists.
     *
     * @param array<int, string|UnitEnum>|string|UnitEnum $key
     */
    public function exists(array|UnitEnum|string $key): bool;

    /**
     * Determine if the given key is missing from the session data.
     *
     * @param array<int, string|UnitEnum>|string|UnitEnum $key
     */
    public function missing(array|UnitEnum|string $key): bool;

    /**
     * Checks if a key is present and not null.
     *
     * @param array<int, string|UnitEnum>|string|UnitEnum $key
     */
    public function has(array|UnitEnum|string $key): bool;

    /**
     * Determine if any of the given keys are present and not null.
     *
     * @param array<int, string|UnitEnum>|string|UnitEnum $key
     */
    public function hasAny(array|UnitEnum|string $key): bool;

    /**
     * Get an item from the session.
     */
    public function get(UnitEnum|string $key, mixed $default = null): mixed;

    /**
     * Get the value of a given key and then forget it.
     */
    public function pull(UnitEnum|string $key, mixed $default = null): mixed;

    /**
     * Put a key / value pair or array of key / value pairs in the session.
     *
     * @param array<array-key, mixed>|string|UnitEnum $key
     */
    public function put(array|UnitEnum|string $key, mixed $value = null): void;

    /**
     * Get an item from the session, or store the default value.
     *
     * @template TValue
     *
     * @param Closure(): TValue $callback
     * @return TValue
     */
    public function remember(UnitEnum|string $key, Closure $callback): mixed;

    /**
     * Push a value onto a session array.
     */
    public function push(UnitEnum|string $key, mixed $value): void;

    /**
     * Increment the value of an item in the session.
     */
    public function increment(UnitEnum|string $key, int $amount = 1): int|float;

    /**
     * Decrement the value of an item in the session.
     */
    public function decrement(UnitEnum|string $key, int $amount = 1): int|float;

    /**
     * Replace the given session attributes entirely.
     *
     * @param array<array-key, mixed> $attributes
     */
    public function replace(array $attributes): void;

    /**
     * Flash a key / value pair to the session.
     */
    public function flash(UnitEnum|string $key, mixed $value = true): void;

    /**
     * Flash a key / value pair to the session for immediate use.
     */
    public function now(UnitEnum|string $key, mixed $value): void;

    /**
     * Flash an array of input to the session.
     *
     * @param array<array-key, mixed> $value
     */
    public function flashInput(array $value): void;

    /**
     * Reflash all of the session flash data.
     */
    public function reflash(): void;

    /**
     * Reflash a subset of the current flash data.
     *
     * @param null|array<int, string|UnitEnum>|string|UnitEnum $keys
     */
    public function keep(array|UnitEnum|string|null $keys = null): void;

    /**
     * Get the session cache instance.
     */
    public function cache(): CacheRepository;

    /**
     * Get a subset of the session data.
     *
     * @param array<int, string|UnitEnum> $keys
     * @return array<array-key, mixed>
     */
    public function only(array $keys): array;

    /**
     * Get all the session data except for a specified array of items.
     *
     * @param array<int, string|UnitEnum> $keys
     * @return array<array-key, mixed>
     */
    public function except(array $keys): array;

    /**
     * Determine if the flashed input contains an item.
     */
    public function hasOldInput(UnitEnum|string|null $key = null): bool;

    /**
     * Get the requested item from the flashed input array.
     */
    public function getOldInput(UnitEnum|string|null $key = null, mixed $default = null): mixed;

    /**
     * Get the CSRF token value.
     */
    public function token(): ?string;

    /**
     * Regenerate the CSRF token value.
     */
    public function regenerateToken(): void;

    /**
     * Remove an item from the session, returning its value.
     */
    public function remove(UnitEnum|string $key): mixed;

    /**
     * Remove one or many items from the session.
     *
     * @param array<int, string|UnitEnum>|string|UnitEnum $keys
     */
    public function forget(array|UnitEnum|string $keys): void;

    /**
     * Remove all of the items from the session.
     */
    public function flush(): void;

    /**
     * Flush the session data and regenerate the ID.
     */
    public function invalidate(): bool;

    /**
     * Generate a new session identifier.
     */
    public function regenerate(bool $destroy = false): bool;

    /**
     * Generate a new session ID for the session.
     */
    public function migrate(bool $destroy = false): bool;

    /**
     * Determine if the session has been started.
     */
    public function isStarted(): bool;

    /**
     * Mark the session as read-only for the current request.
     */
    public function markAsReadOnly(): void;

    /**
     * Determine if the session is read-only for the current request.
     */
    public function isReadOnly(): bool;

    /**
     * Determine if the previous URI is available.
     */
    public function hasPreviousUri(): bool;

    /**
     * Get the previous URL from the session as a URI instance.
     *
     * @throws RuntimeException
     */
    public function previousUri(): Uri;

    /**
     * Get the previous URL from the session.
     */
    public function previousUrl(): ?string;

    /**
     * Store the previous URL as a full URL or a path relative to the application root.
     */
    public function setPreviousUrl(string $url): void;

    /**
     * Get the previous route name from the session.
     */
    public function previousRoute(): ?string;

    /**
     * Set the "previous" route name in the session.
     */
    public function setPreviousRoute(?string $route): void;

    /**
     * Specify that the user has confirmed their password.
     */
    public function passwordConfirmed(?string $guard = null): void;

    /**
     * Get the session handler instance.
     */
    public function getHandler(): SessionHandlerInterface;

    /**
     * Determine if the session handler needs a request.
     */
    public function handlerNeedsRequest(): bool;

    /**
     * Set the request on the handler instance.
     */
    public function setRequestOnHandler(Request $request): void;
}
