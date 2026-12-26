<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Hypervel\Contracts\Auth\Authenticatable as UserContract;
use SensitiveParameter;

trait InteractsWithAuthentication
{
    /**
     * Set the currently logged in user for the application.
     *
     * @return $this
     */
    public function actingAs(UserContract $user, ?string $guard = null): static
    {
        return $this->be($user, $guard);
    }

    /**
     * Clear the currently logged in user for the application.
     *
     * @return $this
     */
    public function actingAsGuest(?string $guard = null): static
    {
        $auth = $this->app->make('auth');

        $auth->guard($guard)->forgetUser();

        $auth->shouldUse($guard);

        return $this;
    }

    /**
     * Set the currently logged in user for the application.
     *
     * @return $this
     */
    public function be(UserContract $user, ?string $guard = null): static
    {
        if (isset($user->wasRecentlyCreated) && $user->wasRecentlyCreated) {
            $user->wasRecentlyCreated = false;
        }

        $auth = $this->app->make('auth');

        $auth->guard($guard)->setUser($user);

        $auth->shouldUse($guard);

        return $this;
    }

    /**
     * Assert that the user is authenticated.
     *
     * @return $this
     */
    public function assertAuthenticated(?string $guard = null): static
    {
        $this->assertTrue($this->isAuthenticated($guard), 'The user is not authenticated');

        return $this;
    }

    /**
     * Assert that the user is not authenticated.
     *
     * @return $this
     */
    public function assertGuest(?string $guard = null): static
    {
        $this->assertFalse($this->isAuthenticated($guard), 'The user is authenticated');

        return $this;
    }

    /**
     * Return true if the user is authenticated, false otherwise.
     */
    protected function isAuthenticated(?string $guard = null): bool
    {
        return $this->app->make('auth')->guard($guard)->check();
    }

    /**
     * Assert that the user is authenticated as the given user.
     *
     * @return $this
     */
    public function assertAuthenticatedAs(UserContract $user, ?string $guard = null): static
    {
        $expected = $this->app->make('auth')->guard($guard)->user();

        $this->assertNotNull($expected, 'The current user is not authenticated.');

        $this->assertInstanceOf(
            $expected::class,
            $user,
            'The currently authenticated user is not who was expected'
        );

        $this->assertSame(
            $expected->getAuthIdentifier(),
            $user->getAuthIdentifier(),
            'The currently authenticated user is not who was expected'
        );

        return $this;
    }

    /**
     * Assert that the given credentials are valid.
     *
     * @param array<array-key, mixed> $credentials
     * @return $this
     */
    public function assertCredentials(#[SensitiveParameter] array $credentials, ?string $guard = null): static
    {
        $this->assertTrue(
            $this->hasCredentials($credentials, $guard),
            'The given credentials are invalid.'
        );

        return $this;
    }

    /**
     * Assert that the given credentials are invalid.
     *
     * @param array<array-key, mixed> $credentials
     * @return $this
     */
    public function assertInvalidCredentials(#[SensitiveParameter] array $credentials, ?string $guard = null): static
    {
        $this->assertFalse(
            $this->hasCredentials($credentials, $guard),
            'The given credentials are valid.'
        );

        return $this;
    }

    /**
     * Return true if the credentials are valid, false otherwise.
     *
     * @param array<array-key, mixed> $credentials
     */
    protected function hasCredentials(#[SensitiveParameter] array $credentials, ?string $guard = null): bool
    {
        $provider = $this->app->make('auth')->guard($guard)->getProvider();

        // @phpstan-ignore method.nonObject (credentials are asserted against a guard that has a provider)
        $user = $provider->retrieveByCredentials($credentials);

        // @phpstan-ignore method.nonObject (credentials are asserted against a guard that has a provider)
        return $user && $provider->validateCredentials($user, $credentials);
    }
}
