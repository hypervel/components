<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Auth;

use Hypervel\Auth\AuthenticationException;
use SensitiveParameter;

interface StatefulGuard extends Guard
{
    /**
     * Attempt to authenticate a user using the given credentials.
     *
     * @param array<array-key, mixed> $credentials
     *
     * @phpstan-impure
     */
    public function attempt(#[SensitiveParameter] array $credentials = [], bool $remember = false): bool;

    /**
     * Attempt to authenticate a user with credentials and additional callbacks.
     *
     * @param array<array-key, mixed> $credentials
     * @param null|array<array-key, callable>|callable $callbacks
     *
     * @phpstan-impure
     */
    public function attemptWhen(#[SensitiveParameter] array $credentials = [], array|callable|null $callbacks = null, bool $remember = false): bool;

    /**
     * Log a user into the application without sessions or cookies.
     *
     * @param array<array-key, mixed> $credentials
     *
     * @phpstan-impure
     */
    public function once(#[SensitiveParameter] array $credentials = []): bool;

    /**
     * Log a user into the application.
     */
    public function login(Authenticatable $user, bool $remember = false): void;

    /**
     * Log the given user ID into the application.
     *
     * @phpstan-impure
     */
    public function loginUsingId(mixed $id, bool $remember = false): Authenticatable|false;

    /**
     * Log the given user ID into the application without sessions or cookies.
     *
     * @phpstan-impure
     */
    public function onceUsingId(mixed $id): Authenticatable|false;

    /**
     * Determine if the user was authenticated via "remember me" cookie.
     *
     * @phpstan-impure
     */
    public function viaRemember(): bool;

    /**
     * Get the name of the cookie used to store the "recaller".
     */
    public function getRecallerName(): string;

    /**
     * Hash the user's password hash for storage in the remember cookie and session.
     *
     * Remember cookies must store this value in their third `|`-separated segment.
     */
    public function hashPasswordForCookie(?string $passwordHash): string;

    /**
     * Log the user out of the application.
     */
    public function logout(): void;

    /**
     * Log the user out of the application on their current device only.
     */
    public function logoutCurrentDevice(): void;

    /**
     * Invalidate other sessions for the current user.
     *
     * @throws AuthenticationException
     */
    public function logoutOtherDevices(#[SensitiveParameter] string $password): void;
}
