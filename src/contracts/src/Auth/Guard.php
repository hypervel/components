<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Auth;

use Hypervel\Auth\AuthenticationException;
use SensitiveParameter;

interface Guard
{
    /**
     * Determine if the current user is authenticated. If not, throw an exception.
     *
     * @throws AuthenticationException
     *
     * @phpstan-impure
     */
    public function authenticate(): Authenticatable;

    /**
     * Determine if the current user is authenticated.
     *
     * @phpstan-impure Authentication state may change mid-request through login(), logout(), and setUser().
     */
    public function check(): bool;

    /**
     * Determine if the current user is a guest.
     *
     * @phpstan-impure
     */
    public function guest(): bool;

    /**
     * Get the currently authenticated user.
     *
     * @phpstan-impure
     */
    public function user(): ?Authenticatable;

    /**
     * Get the ID for the currently authenticated user.
     *
     * @phpstan-impure
     */
    public function id(): int|string|null;

    /**
     * Validate a user's credentials.
     *
     * @param array<array-key, mixed> $credentials
     *
     * @phpstan-impure
     */
    public function validate(#[SensitiveParameter] array $credentials = []): bool;

    /**
     * Determine if the guard has a user instance.
     *
     * @phpstan-impure
     */
    public function hasUser(): bool;

    /**
     * Set the current user.
     *
     * @return $this
     */
    public function setUser(Authenticatable $user): static;

    /**
     * Forget the current user.
     *
     * @return $this
     */
    public function forgetUser(): static;

    /**
     * Get the user provider used by the guard.
     */
    public function getProvider(): ?UserProvider;
}
