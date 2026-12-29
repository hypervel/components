<?php

declare(strict_types=1);

namespace Hypervel\Auth;

use Closure;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Database\ConnectionResolverInterface;
use InvalidArgumentException;
use UnitEnum;

use function array_key_exists;
use function call_user_func;
use function Hypervel\Support\enum_value;
use function is_int;
use function is_null;

trait CreatesUserProviders
{
    /**
     * The registered custom provider creators.
     *
     * @var array<string, Closure>
     */
    protected array $customProviderCreators = [];

    /**
     * Create the user provider implementation for the driver.
     *
     * @throws InvalidArgumentException
     */
    public function createUserProvider(?string $provider = null): ?UserProvider
    {
        if (is_null($config = $this->getProviderConfiguration($provider))) {
            return null;
        }

        if (isset($this->customProviderCreators[$driver = ($config['driver'] ?? null)])) {
            return call_user_func(
                $this->customProviderCreators[$driver],
                $this->app,
                $config
            );
        }

        return match ($driver) {
            'database' => $this->createDatabaseProvider($config),
            'eloquent' => $this->createEloquentProvider($config),
            default => throw new InvalidArgumentException(
                "Authentication user provider [{$driver}] is not defined."
            ),
        };
    }

    /**
     * Get the user provider name declared by the given guard.
     */
    public function getUserProviderName(UnitEnum|string|null $guard = null): ?string
    {
        if ($guard instanceof UnitEnum) {
            $guard = (string) enum_value($guard);
        }

        $guard = $guard === null || $guard === ''
            ? $this->getDefaultDriver()
            : $guard;
        $provider = $this->app->make('config')->nullableString("auth.guards.{$guard}.provider", null);

        return $provider === '' ? null : $provider;
    }

    /**
     * Get the provider name declared by the current default guard.
     */
    public function getDefaultUserProvider(): ?string
    {
        return $this->getUserProviderName();
    }

    /**
     * Get the user provider configuration.
     *
     * @return null|array<string, mixed>
     */
    protected function getProviderConfiguration(?string $provider): ?array
    {
        if (is_null($provider)) {
            return null;
        }

        return $this->app->make('config')->nullableArray('auth.providers.' . $provider, null);
    }

    /**
     * Create an instance of the database user provider.
     *
     * @param array<string, mixed> $config
     */
    protected function createDatabaseProvider(array $config): DatabaseUserProvider
    {
        /** @var ConnectionResolverInterface $connectionResolver */
        $connectionResolver = $this->app->make('db');

        return new DatabaseUserProvider(
            $connectionResolver,
            $this->app->make('hash'),
            $config['table'],
            $config['connection'] ?? null,
        );
    }

    /**
     * Create an instance of the Eloquent user provider.
     *
     * @param array<string, mixed> $config
     */
    protected function createEloquentProvider(array $config): EloquentUserProvider
    {
        $provider = new EloquentUserProvider($this->app->make('hash'), $config['model']);
        $cache = EloquentUserProvider::enabledCacheConfiguration($config['cache'] ?? null);

        if ($cache !== null) {
            $ttl = array_key_exists('ttl', $cache) ? $cache['ttl'] : EloquentUserProvider::DEFAULT_CACHE_TTL;

            if (! is_int($ttl) || $ttl <= 0) {
                throw new InvalidArgumentException('The auth user cache TTL must be a positive integer.');
            }

            $provider->enableCache(
                $cache['store'] ?? null,
                $ttl,
                $cache['prefix'] ?? EloquentUserProvider::DEFAULT_CACHE_PREFIX,
                $cache['tags'] ?? null,
            );
        }

        return $provider;
    }
}
