<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\NonCopyableContext;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Foundation\CachesRoutes;
use Hypervel\Contracts\Routing\Registrar;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Exceptions\TenantNotFoundException;
use Hypervel\Tenancy\Http\Controllers\ConsumeImpersonation;
use Hypervel\Tenancy\Http\Controllers\ConsumeSessionHandoff;
use Hypervel\Tenancy\Http\Controllers\HandleTenantCorsPreflight;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Throwable;
use WeakMap;

use function is_string;

class TenancyManager
{
    private const string STACK_CONTEXT_KEY = '__tenancy.state_stack';

    private const string REFRESH_TOKEN_CONTEXT_KEY = '__tenancy.refresh_token';

    public const string LOG_CONTEXT_KEY = 'tenancy.tenant_key';

    protected const bool DEFAULT_REGISTERS_ROUTES = true;

    /**
     * Whether tenancy should register its credential routes automatically.
     */
    protected static bool $registersRoutes = self::DEFAULT_REGISTERS_ROUTES;

    /**
     * Create the tenancy manager.
     */
    public function __construct(
        protected TenantRepository $repository,
        protected Repository $config,
        protected ContainerContract $app,
    ) {
    }

    /**
     * Determine whether tenancy should register its credential routes automatically.
     */
    public static function shouldRegisterRoutes(): bool
    {
        return static::$registersRoutes;
    }

    /**
     * Prevent tenancy from registering its credential routes automatically.
     *
     * The route registration flag persists in shared static state for the worker
     * lifetime and affects route bootstrapping.
     */
    #[BootOnly]
    public static function ignoreRoutes(): void
    {
        static::$registersRoutes = false;
    }

    /**
     * Register the host-neutral session handoff and impersonation routes.
     *
     * @param null|array<string, mixed> $attributes
     */
    public function routes(?array $attributes = null): void
    {
        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }

        $attributes = $attributes ?: [
            'middleware' => [
                'web',
                'tenancy.resolve-domain',
                'tenancy.session',
            ],
        ];

        /** @var Registrar $router */
        $router = $this->app->make('router');

        $router->group($attributes, static function (Registrar $router): void {
            $router->get(
                '/_tenancy/handoff/{token}',
                ConsumeSessionHandoff::class,
            )->name(TenantSessionHandoff::ROUTE_NAME);

            $router->get(
                '/_tenancy/impersonation/{token}',
                ConsumeImpersonation::class,
            )->name(TenantImpersonation::ROUTE_NAME);
        });
    }

    /**
     * Register the CORS preflight route inside a path-resolved tenant route group.
     */
    public function corsRoutes(): void
    {
        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }

        /** @var Registrar $router */
        $router = $this->app->make('router');

        $router->options('{tenancyCorsPlaceholder?}', HandleTenantCorsPreflight::class)
            ->where('tenancyCorsPlaceholder', '.*');
    }

    /**
     * Return the established tenant.
     */
    public function tenant(): (TenantContract&Model)|null
    {
        return $this->captureState()?->tenant();
    }

    /**
     * Return the established tenant or fail.
     */
    public function tenantOrFail(): TenantContract&Model
    {
        return $this->tenant()
            ?? throw TenantContextMissingException::forCurrentTenant();
    }

    /**
     * Return the established tenant key.
     */
    public function tenantKey(): ?string
    {
        return $this->captureState()?->tenantKey;
    }

    /**
     * Determine whether a tenant is established.
     */
    public function hasTenant(): bool
    {
        return $this->tenantKey() !== null;
    }

    /**
     * Establish a tenant model without HTTP provenance.
     */
    public function setTenant((TenantContract&Model)|null $tenant): void
    {
        $bypassed = $this->captureState()?->bypassed === true;

        if ($tenant === null && ! $bypassed) {
            $this->replaceState(null);

            return;
        }

        $this->replaceState(new TenancyState(
            tenantKey: $tenant?->getTenantKey(),
            bypassed: $bypassed,
            tenant: $tenant,
        ));
    }

    /**
     * Resolve and establish a tenant by key.
     */
    public function setTenantByKey(string $key): void
    {
        $this->setTenant($this->loadTenantByKey($key));
    }

    /**
     * Establish a completed HTTP resolution outcome.
     */
    public function establish(ResolutionOutcome $outcome): void
    {
        $this->replaceState(new TenancyState(
            tenantKey: $outcome->tenant->getTenantKey(),
            role: $outcome->role,
            resolution: $outcome,
            tenant: $outcome->tenant,
        ));
    }

    /**
     * Set the effective request role before tenant resolution.
     */
    public function setRole(?DomainRole $role): void
    {
        $current = $this->state();

        $this->replaceState(new TenancyState(
            tenantKey: $current->tenantKey,
            bypassed: $current->bypassed,
            role: $role,
            externalStateCleanup: $current->externalStateCleanup,
            tenant: $current->tenant(),
            finalizingManifestHash: $current->finalizingManifestHash,
        ));
    }

    /**
     * Return the effective request role.
     */
    public function currentRole(): ?DomainRole
    {
        $state = $this->captureState();

        if ($state === null) {
            return null;
        }

        return $state->role ?? $state->resolution?->role;
    }

    /**
     * Refresh this tenant in the current execution and its suspended callers.
     */
    public function refreshTenant(TenantContract&Model $tenant): void
    {
        $current = $this->captureState();
        if ($current !== null && $current->tenantKey === $tenant->getTenantKey()) {
            $this->replaceState($current->withTenant($tenant));
        }

        CoroutineContext::get(self::STACK_CONTEXT_KEY)?->refreshTenant($tenant);
        CoroutineContext::forget(self::REFRESH_TOKEN_CONTEXT_KEY);
    }

    /**
     * Forget the current tenant and HTTP provenance.
     */
    public function forgetTenant(): void
    {
        $this->setTenant(null);
    }

    /**
     * Run a callback with a tenant established.
     *
     * @template TResult
     * @param Closure(): TResult $callback
     * @return TResult
     */
    public function forTenant((TenantContract&Model)|string $tenant, Closure $callback): mixed
    {
        $target = is_string($tenant) ? $this->loadTenantByKey($tenant) : $tenant;

        $this->pushState();
        try {
            $this->replaceState(new TenancyState(
                tenantKey: $target->getTenantKey(),
                tenant: $target,
            ));

            return $callback();
        } finally {
            $this->popState();
        }
    }

    /**
     * Run a callback with the landlord tenant established.
     *
     * @template TResult
     * @param Closure(): TResult $callback
     * @return TResult
     */
    public function forLandlord(Closure $callback): mixed
    {
        return $this->forTenant($this->landlord(), $callback);
    }

    /**
     * Run a callback with no current tenant or scope bypass.
     *
     * @template TResult
     *
     * @param Closure(): TResult $callback
     * @return TResult
     */
    public function withoutTenant(Closure $callback): mixed
    {
        $this->pushState();
        try {
            $this->replaceState(null);

            return $callback();
        } finally {
            $this->popState();
        }
    }

    /**
     * Run one purger-owned cleaner against an Archived tenant.
     *
     * @internal
     */
    public function withExternalStateCleanup(Closure $callback): mixed
    {
        $current = $this->state();
        $tenant = $current->tenant();

        if ($current->bypassed
            || ! $tenant instanceof Tenant
            || $tenant->getTenantStatus() !== TenantStatus::Archived) {
            throw new TenancyException(
                'Tenant external-state cleanup requires a scoped Archived tenant.',
            );
        }

        $this->pushState();
        try {
            $this->replaceState(new TenancyState(
                tenantKey: $current->tenantKey,
                role: $current->role,
                resolution: $current->resolution,
                externalStateCleanup: true,
                tenant: $tenant,
            ));

            return $callback();
        } finally {
            $this->popState();
        }
    }

    /**
     * Run destination setup with normal tenant scoping after the restore commits.
     *
     * @internal
     * @param Closure(): void $callback
     */
    public function withImportFinalization(Tenant $tenant, string $manifestHash, Closure $callback): void
    {
        $this->pushState();
        try {
            $this->replaceState(new TenancyState(
                tenantKey: $tenant->getTenantKey(),
                tenant: $tenant,
                finalizingManifestHash: $manifestHash,
            ));
            $callback();
        } finally {
            $this->popState();
        }
    }

    /**
     * Run a callback without tenant query scoping.
     *
     * @template TResult
     * @param Closure(): TResult $callback
     * @return TResult
     */
    public function withoutTenantScope(Closure $callback): mixed
    {
        $current = $this->state();

        $this->pushState();
        try {
            $this->replaceState(new TenancyState(
                tenantKey: $current->tenantKey,
                bypassed: true,
                role: $current->role,
                resolution: $current->resolution,
                externalStateCleanup: $current->externalStateCleanup,
                tenant: $current->tenant(),
            ));

            return $callback();
        } finally {
            $this->popState();
        }
    }

    /**
     * Determine whether tenant query scoping is bypassed.
     */
    public function isBypassed(): bool
    {
        return $this->captureState()?->bypassed === true;
    }

    /**
     * Guard an ordinary write against the current tenant lifecycle.
     *
     * @param string $target The model class or table name shown in a denied-write error
     */
    public function ensureTenantWriteAllowed(string $target): void
    {
        $state = $this->captureState();
        $tenant = $state?->tenant();

        if (! $tenant instanceof Tenant) {
            return;
        }

        $status = $tenant->getTenantStatus();

        if (! Tenant::isWriteFrozenState($status, $tenant->imported_manifest_hash)) {
            return;
        }

        if ($status === TenantStatus::Archived) {
            if ($state->externalStateCleanup) {
                return;
            }

            throw TenantArchivedException::forWrite($target);
        }

        if (! $state->isFinalizingImport($tenant)) {
            throw TenantLifecycleException::importShellWrite($target);
        }
    }

    /**
     * Return the completed HTTP resolution outcome.
     */
    public function resolution(): ?ResolutionOutcome
    {
        return $this->captureState()?->resolution;
    }

    /**
     * Return the landlord tenant.
     */
    public function landlord(): TenantContract&Model
    {
        return $this->loadTenantByKey(Tenant::LANDLORD_KEY);
    }

    /**
     * Establish the landlord tenant.
     */
    public function actAsLandlord(): void
    {
        $this->setTenantByKey(Tenant::LANDLORD_KEY);
    }

    /**
     * Determine whether the landlord tenant is established.
     */
    public function isLandlord(): bool
    {
        return $this->tenantKey() === Tenant::LANDLORD_KEY;
    }

    /**
     * Run a callback once for each selected tenant.
     *
     * A null selection enumerates every customer tenant in every lifecycle
     * status, with optional landlord inclusion. Builders page by primary key in
     * ascending or requested descending order. Limited selections honor their
     * explicit order, and iterables keep their own order.
     *
     * @param null|Builder<covariant Model&TenantContract>|iterable<mixed, Model&TenantContract> $tenants
     */
    public function runForEach(Builder|iterable|null $tenants, Closure $callback, bool $includeLandlord = false): TenantBatchResult
    {
        $selection = match (true) {
            $tenants === null => $this->repository->tenantSelection($includeLandlord)->lazyById(),
            $tenants instanceof Builder => $this->iterateSelection($tenants),
            default => $tenants,
        };
        $attempted = 0;
        $succeeded = 0;
        $failures = [];

        foreach ($selection as $tenant) {
            if (! $tenant instanceof TenantContract || ! $tenant instanceof Model) {
                throw new TenancyException('Tenant batches must contain Eloquent models implementing the Tenant contract.');
            }

            ++$attempted;

            try {
                $this->forTenant($tenant, fn () => $callback($tenant));
                ++$succeeded;
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    throw $throwable;
                }

                $failures[$tenant->getTenantKey()] = $throwable;
            }
        }

        return new TenantBatchResult($attempted, $succeeded, $failures);
    }

    /**
     * Preserve bounded selections while paging ordinary batches by primary key.
     *
     * @param Builder<covariant Model&TenantContract> $selection
     * @return iterable<int, Model&TenantContract>
     */
    protected function iterateSelection(Builder $selection): iterable
    {
        $query = $selection->toBase();
        $key = $selection->getModel()->getKeyName();

        if ($query->canIterateById($key)) {
            return $selection->lazyById();
        }

        if ($query->canIterateById($key, descending: true)) {
            return $selection->lazyByIdDesc();
        }

        return $query->getLimit() === null ? $selection->lazyById() : $selection->get();
    }

    /**
     * Qualify a named resource with a tenant key.
     */
    public function tenantScopedKey(string $key, TenantContract|string|null $tenant = null): string
    {
        $tenantKey = match (true) {
            $tenant instanceof TenantContract => $tenant->getTenantKey(),
            is_string($tenant) => $tenant,
            default => $this->tenantKey() ?? throw TenantContextMissingException::forRedisKey(),
        };

        return $this->config->string('tenancy.redis.prefix') . ":{$tenantKey}:{$key}";
    }

    /**
     * Replicate the parent tenancy frame into the current child coroutine.
     *
     * @internal
     */
    public function inheritFromParent(int $parentCoroutineId): void
    {
        $parent = CoroutineContext::get(TenancyState::CONTEXT_KEY, null, $parentCoroutineId);

        if (! $parent instanceof TenancyState) {
            return;
        }

        $this->replaceState($parent->replicate());
    }

    /**
     * Save the caller while tenant context changes for a callback or job.
     *
     * @internal
     */
    public function pushState(): void
    {
        $stack = CoroutineContext::getOrSet(self::STACK_CONTEXT_KEY, static fn (): TenancyStateStack => new TenancyStateStack);
        $stack->push($this->captureState());
    }

    /**
     * Restore the caller after a callback or job attempt.
     *
     * @internal
     */
    public function popState(): void
    {
        $stack = CoroutineContext::get(self::STACK_CONTEXT_KEY);
        if ($stack === null) {
            return;
        }

        $previous = $stack->pop();

        if ($previous !== $this->captureState()) {
            $this->replaceState($previous);
        }

        if ($stack->isEmpty()) {
            CoroutineContext::forget(self::STACK_CONTEXT_KEY);
        }
    }

    /**
     * Return the current immutable frame, if one exists.
     *
     * @internal
     */
    public function captureState(): ?TenancyState
    {
        $state = CoroutineContext::get(TenancyState::CONTEXT_KEY);

        return $state instanceof TenancyState ? $state : null;
    }

    /**
     * Restore an immutable frame for package lifecycle integrations.
     *
     * @internal
     */
    public function restoreState(?TenancyState $state): void
    {
        $this->replaceState($state);
    }

    /**
     * Reconcile the hydrated log context with the active tenant frame.
     *
     * @internal
     */
    public function reconcileLogContext(ContextRepository $context): void
    {
        $tenantKey = $this->tenantKey();

        if ($tenantKey === null) {
            $context->forget(self::LOG_CONTEXT_KEY);

            return;
        }

        if ($context->get(self::LOG_CONTEXT_KEY) !== $tenantKey) {
            $context->add(self::LOG_CONTEXT_KEY, $tenantKey);
        }
    }

    /**
     * Create an execution-local tenant resolver invalidated by local lifecycle refreshes.
     *
     * Accepts a persisted tenant key (loaded fresh per execution) or an unsaved tenant
     * model (captured as a detached snapshot and cloned once per execution).
     *
     * @internal
     *
     * @return Closure(): (Model&TenantContract)
     */
    public function lazyTenantResolver(string|(TenantContract&Model) $target): Closure
    {
        $source = is_string($target) ? $target : TenancyState::cloneTenant($target);
        /** @var WeakMap<NonCopyableContext, Model&TenantContract> $resolved */
        $resolved = new WeakMap;

        return function () use ($source, $resolved): TenantContract&Model {
            /** @var NonCopyableContext $token */
            $token = CoroutineContext::getOrSet(
                self::REFRESH_TOKEN_CONTEXT_KEY,
                static fn (): NonCopyableContext => new class implements NonCopyableContext {},
            );

            return $resolved[$token] ??= is_string($source)
                ? $this->loadTenantByKey($source)
                : TenancyState::cloneTenant($source);
        };
    }

    /**
     * Return the current state or an empty frame.
     */
    protected function state(): TenancyState
    {
        return $this->captureState() ?? new TenancyState;
    }

    /**
     * Resolve a tenant model or fail.
     */
    protected function loadTenantByKey(string $key): TenantContract&Model
    {
        return $this->repository->findConfirmedByKey($key)
            ?? throw TenantNotFoundException::forKey($key);
    }

    /**
     * Replace the complete tenancy frame and its visible transport mirror.
     */
    protected function replaceState(?TenancyState $state): void
    {
        if ($state === null) {
            CoroutineContext::forget(TenancyState::CONTEXT_KEY);
        } else {
            CoroutineContext::set(TenancyState::CONTEXT_KEY, $state);
        }

        if ($state?->tenantKey !== null) {
            ContextRepository::getInstance()->add(self::LOG_CONTEXT_KEY, $state->tenantKey);
        } elseif (ContextRepository::hasInstance()) {
            ContextRepository::getInstance()->forget(self::LOG_CONTEXT_KEY);
        }
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$registersRoutes = self::DEFAULT_REGISTERS_ROUTES;
    }
}
