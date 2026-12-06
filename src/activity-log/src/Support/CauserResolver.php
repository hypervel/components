<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Support;

use Closure;
use Hypervel\ActivityLog\Exceptions\CouldNotLogActivity;
use Hypervel\Auth\AuthManager;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Eloquent\Model;

use function is_int;
use function is_string;
use function method_exists;

class CauserResolver
{
    protected const string RESOLVING_CONTEXT_KEY = '__activity-log.resolving-causer';

    protected ?string $authDriver;

    /** @var null|Closure(null|int|Model|string):(null|int|Model|string) */
    protected ?Closure $resolverOverride = null;

    protected ?Model $causerOverride = null;

    public function __construct(
        ActivityLogConfiguration $configuration,
        protected AuthManager $authManager,
    ) {
        $this->authDriver = $configuration->defaultAuthDriver();
    }

    /**
     * Resolve an activity causer.
     */
    public function resolve(Model|int|string|null $subject = null): ?Model
    {
        if ($this->causerOverride !== null) {
            return $this->causerOverride;
        }

        if ($subject instanceof Model && $this->resolverOverride === null) {
            return $this->getCauser($subject);
        }

        // Hydrating an auth user can itself log a retrieved event. A copied
        // coroutine context belongs to a different lookup, so compare owners.
        $owner = Coroutine::id();
        if (CoroutineContext::get(self::RESOLVING_CONTEXT_KEY) === $owner) {
            return $subject === null ? null : $this->resolveCauser($subject);
        }

        CoroutineContext::set(self::RESOLVING_CONTEXT_KEY, $owner);
        try {
            return $this->resolveCauser($subject);
        } finally {
            CoroutineContext::forget(self::RESOLVING_CONTEXT_KEY);
        }
    }

    /**
     * Resolve the causer through the configured resolver or authentication guard.
     */
    protected function resolveCauser(Model|int|string|null $subject): ?Model
    {
        if ($this->resolverOverride !== null) {
            $causer = ($this->resolverOverride)($subject);

            if (! $this->isResolvable($causer)) {
                throw CouldNotLogActivity::invalidCauserResolverResult($causer);
            }

            if ($causer instanceof Model || $causer === null) {
                return $causer;
            }

            return $this->resolveUsingId($causer);
        }

        return $this->getCauser($subject);
    }

    /**
     * Resolve a causer by its authentication identifier.
     */
    protected function resolveUsingId(int|string $subject): Model
    {
        $guard = $this->authManager->guard($this->authDriver);

        if (! method_exists($guard, 'getProvider')) {
            throw CouldNotLogActivity::couldNotDetermineUser($subject);
        }

        $provider = $guard->getProvider();
        $model = $provider instanceof UserProvider
            ? $provider->retrieveById($subject)
            : null;

        if (! $model instanceof Model) {
            throw CouldNotLogActivity::couldNotDetermineUser($subject);
        }

        return $model;
    }

    /**
     * Resolve the given causer input.
     */
    protected function getCauser(Model|int|string|null $subject = null): ?Model
    {
        if ($subject instanceof Model) {
            return $subject;
        }

        if ($subject === null) {
            return $this->getDefaultCauser();
        }

        return $this->resolveUsingId($subject);
    }

    /**
     * Override causer resolution for the current scope.
     *
     * @param Closure(null|int|Model|string):(null|int|Model|string) $callback
     */
    public function resolveUsing(Closure $callback): static
    {
        $this->resolverOverride = $callback;

        return $this;
    }

    /**
     * Override the default causer for the current scope.
     */
    public function setCauser(Model|int|string|null $causer): static
    {
        $this->causerOverride = $causer === null
            ? null
            : $this->getCauser($causer);

        return $this;
    }

    /**
     * Run a callback with a specific default causer.
     *
     * @template TResult
     *
     * @param Closure(): TResult $callback
     * @return TResult
     */
    public function withCauser(Model|int|string|null $causer, Closure $callback): mixed
    {
        $previousCauser = $this->causerOverride;
        $this->causerOverride = $causer === null
            ? null
            : $this->getCauser($causer);

        try {
            return $callback();
        } finally {
            $this->causerOverride = $previousCauser;
        }
    }

    /**
     * Determine whether a resolver result can identify a causer.
     */
    protected function isResolvable(mixed $model): bool
    {
        return $model instanceof Model
            || is_int($model)
            || is_string($model)
            || $model === null;
    }

    /**
     * Get the current authenticated causer.
     */
    protected function getDefaultCauser(): ?Model
    {
        $guard = $this->authDriver ?? $this->authManager->getDefaultDriver();
        $causer = $this->authManager->guard($guard)->user();

        if ($causer !== null && ! $causer instanceof Model) {
            throw CouldNotLogActivity::invalidAuthenticatedCauser($guard, $causer);
        }

        return $causer;
    }
}
