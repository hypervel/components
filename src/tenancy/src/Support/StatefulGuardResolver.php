<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Support;

use Hypervel\Auth\AuthConfig;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Contracts\Config\Repository;
use InvalidArgumentException;

use function is_string;

class StatefulGuardResolver
{
    /**
     * Create the stateful-guard resolver.
     */
    public function __construct(
        protected AuthFactory $auth,
        protected Repository $config,
    ) {
    }

    /**
     * Resolve a stateful guard and its configured user provider.
     *
     * @return null|array{guard: StatefulGuard, provider: string, users: UserProvider}
     */
    public function resolve(
        string $guardName,
        ?string $expectedProvider = null,
    ): ?array {
        $guardConfig = AuthConfig::guard($this->config, $guardName);

        if ($guardConfig === null) {
            return null;
        }

        $driver = $guardConfig['driver'] ?? null;
        $provider = $guardConfig['provider'] ?? null;

        if (
            ! is_string($driver)
            || $driver === ''
            || ! is_string($provider)
            || $provider === ''
            || ($expectedProvider !== null && $provider !== $expectedProvider)
        ) {
            return null;
        }

        try {
            $guard = $this->auth->guard($guardName);
            $users = $this->auth->createUserProvider($provider);
        } catch (InvalidArgumentException) {
            return null;
        }

        if (! $guard instanceof StatefulGuard || $users === null) {
            return null;
        }

        return [
            'guard' => $guard,
            'provider' => $provider,
            'users' => $users,
        ];
    }
}
