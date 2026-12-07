<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Cookie;

use Closure;
use Symfony\Component\HttpFoundation\Cookie;
use UnitEnum;

interface QueueingFactory extends Factory
{
    /**
     * Determine if a cookie exists in the current request.
     */
    public function has(UnitEnum|string $key): bool;

    /**
     * Get a cookie value from the current request.
     *
     * @param null|array<array-key, mixed>|string $default
     * @return ($default is null ? null|array<array-key, mixed>|string : array<array-key, mixed>|string)
     */
    public function get(UnitEnum|string $key, string|array|null $default = null): string|array|null;

    /**
     * Get a string cookie authenticated by this request's encryption middleware.
     */
    public function getDecrypted(UnitEnum|string $name): ?string;

    /**
     * Queue a cookie to send with the next response.
     */
    public function queue(mixed ...$parameters): void;

    /**
     * Queue a cookie to expire with the next response.
     */
    public function expire(UnitEnum|string $name, ?string $path = null, ?string $domain = null): void;

    /**
     * Determine if a cookie has been queued.
     */
    public function hasQueued(UnitEnum|string $key, ?string $path = null): bool;

    /**
     * Get a queued cookie instance.
     *
     * @template TQueuedDefault
     *
     * @param (Closure(): TQueuedDefault)|TQueuedDefault $default
     * @return ($default is null ? null|Cookie : Cookie|TQueuedDefault)
     */
    public function queued(UnitEnum|string $key, mixed $default = null, ?string $path = null): mixed;

    /**
     * Remove a cookie from the queue.
     */
    public function unqueue(UnitEnum|string $name, ?string $path = null): void;

    /**
     * Get the cookies which have been queued for the next request.
     *
     * @return list<Cookie>
     */
    public function getQueuedCookies(): array;
}
