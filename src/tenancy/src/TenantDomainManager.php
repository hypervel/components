<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\UniqueConstraintViolationException;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\Events\DomainActivated;
use Hypervel\Tenancy\Events\DomainAdded;
use Hypervel\Tenancy\Events\DomainDisabled;
use Hypervel\Tenancy\Events\DomainEnabled;
use Hypervel\Tenancy\Events\DomainRenamed;
use Hypervel\Tenancy\Events\DomainTypeChanged;
use Hypervel\Tenancy\Events\PrimaryDomainChanged;
use Hypervel\Tenancy\Exceptions\InvalidDomainException;
use Hypervel\Tenancy\Models\Builders\TenantEloquentBuilder;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Resolution\DomainNormalizer;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\Support\ModelPersistence;
use Throwable;

use function count;
use function is_array;
use function is_bool;
use function is_string;
use function str_contains;
use function str_ends_with;
use function strlen;
use function strtolower;
use function substr;

class TenantDomainManager
{
    private const int REBASE_CHUNK_SIZE = 100;

    private const int REBASE_SAMPLE_LIMIT = 20;

    /**
     * Create the tenant-domain manager.
     */
    public function __construct(
        protected Repository $config,
        protected Dispatcher $events,
        protected TenancyManager $tenancy,
        protected CustomDomainChecker $checker,
        protected DomainNormalizer $normalizer,
    ) {
    }

    /**
     * Find a tenant domain by its stable key for operator tooling.
     */
    public function find(string $id): ?TenantDomain
    {
        if ($id !== strtolower($id) || ! Str::isUuid($id)) {
            return null;
        }

        return $this->tenancy->withoutTenantScope(
            fn (): ?TenantDomain => $this->domainQuery()->requireWriter()->find($id),
        );
    }

    /**
     * Add a custom domain to a tenant.
     */
    public function add(
        Tenant&Model $tenant,
        string $hostname,
        string $type,
    ): TenantDomain {
        return $this->tenancy->forTenant(
            $tenant,
            function () use ($hostname, $type): TenantDomain {
                $domain = $this->domainQuery()->make([
                    'domain' => $hostname,
                    'type' => $type,
                ]);
                ModelPersistence::save($domain);

                $this->dispatchAfterCommit(
                    $domain,
                    DomainAdded::class,
                    static fn (): DomainAdded => new DomainAdded($domain),
                );

                return $domain;
            },
        );
    }

    /**
     * Add a configured platform domain to a tenant.
     */
    public function addPlatform(
        Tenant&Model $tenant,
        string $platformDomainKey,
        string $subdomain,
    ): TenantDomain {
        $platform = $this->platform($platformDomainKey);

        return $this->tenancy->forTenant(
            $tenant,
            function () use (
                $platformDomainKey,
                $subdomain,
                $platform,
            ): TenantDomain {
                $model = new TenantDomain;
                $connection = $model->getConnection();

                return $connection->transaction(
                    function () use (
                        $platformDomainKey,
                        $subdomain,
                        $platform,
                    ): TenantDomain {
                        $primary = (bool) $platform['primary'];

                        if ($primary) {
                            $this->demotePrimaryDomains(
                                (string) $platform['role'],
                            );
                        }

                        $domain = $this->domainQuery()->make([
                            'platform_domain_key' => $platformDomainKey,
                            'subdomain' => $subdomain,
                            'base_domain' => $platform['base_domain'],
                            'type' => $platform['role'],
                            'is_primary' => $primary,
                        ]);
                        ModelPersistence::save($domain);

                        $this->dispatchAfterCommit(
                            $domain,
                            DomainAdded::class,
                            static fn (): DomainAdded => new DomainAdded(
                                $domain,
                            ),
                        );

                        if ($primary) {
                            $this->dispatchAfterCommit(
                                $domain,
                                PrimaryDomainChanged::class,
                                static fn (): PrimaryDomainChanged => new PrimaryDomainChanged(
                                    $domain,
                                ),
                            );
                        }

                        return $domain;
                    },
                );
            },
        );
    }

    /**
     * Rename a tenant domain without changing its identity.
     */
    public function rename(
        TenantDomain $domain,
        string $hostname,
    ): TenantDomain {
        return $this->forDomain(
            $domain,
            function (TenantDomain $domain) use ($hostname): TenantDomain {
                $normalized = $this->normalizer->normalize($hostname);
                $oldHostname = $domain->domain;

                if ($domain->isPlatformManaged()) {
                    $this->ensurePlatformConfigurationIsCurrent($domain);
                }

                if ($normalized->hostname === $oldHostname) {
                    return $domain;
                }

                if ($domain->isPlatformManaged()) {
                    $base = (string) $domain->base_domain;
                    $suffix = ".{$base}";

                    if (! str_ends_with($normalized->hostname, $suffix)) {
                        throw InvalidDomainException::crossBaseRename(
                            $normalized->hostname,
                            $base,
                        );
                    }

                    $label = substr(
                        $normalized->hostname,
                        0,
                        -strlen($suffix),
                    );

                    if ($label === '' || str_contains($label, '.')) {
                        throw InvalidDomainException::crossBaseRename(
                            $normalized->hostname,
                            $base,
                        );
                    }

                    $domain->withRecomposition(
                        function () use ($domain, $label): void {
                            $domain->subdomain = $label;
                            ModelPersistence::save($domain);
                        },
                    );
                } else {
                    $domain->domain = $normalized->hostname;
                    ModelPersistence::save($domain);
                }

                $this->dispatchAfterCommit(
                    $domain,
                    DomainRenamed::class,
                    static fn (): DomainRenamed => new DomainRenamed(
                        $domain,
                        $oldHostname,
                        $domain->domain,
                    ),
                );

                return $domain;
            },
        );
    }

    /**
     * Recompose every stale row for one platform-domain key.
     */
    public function rebasePlatform(
        string $platformDomainKey,
        ?string $after = null,
        bool $dryRun = false,
    ): TenantDomainRebaseResult {
        $platform = $this->platform($platformDomainKey);
        $base = $platform['base_domain'];
        $role = $platform['role'];
        $examined = 0;
        $changed = 0;
        $collisions = 0;
        $failures = 0;
        $cursor = $after;
        $collisionSamples = [];
        $failureSamples = [];

        $this->tenancy->withoutTenantScope(
            function () use (
                $platformDomainKey,
                $base,
                $role,
                $after,
                $dryRun,
                &$examined,
                &$changed,
                &$collisions,
                &$failures,
                &$cursor,
                &$collisionSamples,
                &$failureSamples,
            ): void {
                $query = $this->domainQuery()
                    ->requireWriter()
                    ->where('platform_domain_key', $platformDomainKey)
                    ->where('base_domain', '!=', $base);

                if ($after !== null) {
                    $query->where('id', '>', $after);
                }

                $query->chunkById(
                    self::REBASE_CHUNK_SIZE,
                    function (Collection $domains) use (
                        $base,
                        $platformDomainKey,
                        $role,
                        $dryRun,
                        &$examined,
                        &$changed,
                        &$collisions,
                        &$failures,
                        &$cursor,
                        &$collisionSamples,
                        &$failureSamples,
                    ): void {
                        foreach ($domains as $domain) {
                            /** @var TenantDomain $domain */
                            ++$examined;
                            $cursor = $domain->id;

                            try {
                                $this->ensurePlatformConfigurationMatches(
                                    $domain,
                                    $platformDomainKey,
                                    $base,
                                    $role,
                                    allowBaseDrift: true,
                                );

                                if ($dryRun) {
                                    ++$changed;

                                    continue;
                                }

                                $renamed = $this->rebaseRow(
                                    $domain,
                                    $platformDomainKey,
                                    $base,
                                    $role,
                                );
                                $changed += (int) $renamed;
                            } catch (UniqueConstraintViolationException $exception) {
                                ++$collisions;

                                if (count($collisionSamples) < self::REBASE_SAMPLE_LIMIT) {
                                    $collisionSamples[] = [
                                        'domain' => $domain->domain,
                                        'error' => $exception->getMessage(),
                                    ];
                                }
                            } catch (Throwable $exception) {
                                if (Coroutine::causedByCancellation($exception)) {
                                    throw $exception;
                                }

                                ++$failures;

                                if (count($failureSamples) < self::REBASE_SAMPLE_LIMIT) {
                                    $failureSamples[] = [
                                        'domain' => $domain->domain,
                                        'error' => $exception->getMessage(),
                                    ];
                                }
                            }
                        }
                    },
                );
            },
        );

        return new TenantDomainRebaseResult(
            examined: $examined,
            changed: $changed,
            collisions: $collisions,
            failures: $failures,
            cursor: $cursor,
            collisionSamples: $collisionSamples,
            failureSamples: $failureSamples,
        );
    }

    /**
     * Verify ownership of a custom domain.
     */
    public function verify(TenantDomain $domain): TenantDomain
    {
        return $this->tenancy->forTenant(
            $domain->tenant_id,
            fn (): TenantDomain => $this->checker->verify($domain),
        );
    }

    /**
     * Validate routing for a custom domain.
     */
    public function validate(TenantDomain $domain): TenantDomain
    {
        return $this->tenancy->forTenant(
            $domain->tenant_id,
            fn (): TenantDomain => $this->checker->validate($domain),
        );
    }

    /**
     * Mark a proved custom domain as ready to serve.
     */
    public function activate(TenantDomain $domain): TenantDomain
    {
        return $this->forDomain(
            $domain,
            function (TenantDomain $domain): TenantDomain {
                if ($domain->isPlatformManaged()) {
                    throw InvalidDomainException::customOnly('activate');
                }

                if ($domain->activated_at !== null) {
                    return $domain;
                }

                if (! $domain->is_verified
                    || ! $domain->is_validated
                    || $domain->disabled_at !== null) {
                    throw InvalidDomainException::notReadyForActivation(
                        $domain->domain,
                    );
                }

                $domain->activated_at = CarbonImmutable::now();
                ModelPersistence::save($domain);

                $this->dispatchAfterCommit(
                    $domain,
                    DomainActivated::class,
                    static fn (): DomainActivated => new DomainActivated(
                        $domain,
                    ),
                );

                return $domain;
            },
        );
    }

    /**
     * Enable a disabled tenant domain.
     */
    public function enable(TenantDomain $domain): TenantDomain
    {
        return $this->tenancy->forTenant(
            $domain->tenant_id,
            function () use ($domain): TenantDomain {
                if (! $domain->isPlatformManaged()) {
                    return $this->checker->enable($domain);
                }

                return $this->mutateDomain(
                    $domain,
                    function (TenantDomain $domain): TenantDomain {
                        $this->ensurePlatformConfigurationIsCurrent($domain);

                        if ($domain->disabled_at === null) {
                            return $domain;
                        }

                        $domain->withRecomposition(
                            function () use ($domain): void {
                                $domain->disabled_at = null;
                                ModelPersistence::save($domain);
                            },
                        );
                        $this->dispatchAfterCommit(
                            $domain,
                            DomainEnabled::class,
                            static fn (): DomainEnabled => new DomainEnabled(
                                $domain,
                            ),
                        );

                        return $domain;
                    },
                );
            },
        );
    }

    /**
     * Make a domain primary for its role.
     */
    public function makePrimary(TenantDomain $domain): TenantDomain
    {
        return $this->tenancy->forTenant(
            $domain->tenant_id,
            function () use ($domain): TenantDomain {
                $connection = $domain->getConnection();

                return $connection->transaction(
                    function () use ($domain): TenantDomain {
                        $query = $this->domainQuery();
                        $query->orderBy('id');
                        $query->lockForUpdate();
                        $domains = $query->get();
                        /** @var TenantDomain $target */
                        $target = $domains->first(
                            static fn (TenantDomain $candidate): bool => $candidate->is(
                                $domain,
                            ),
                        ) ?? throw InvalidDomainException::forInput(
                            (string) $domain->getKey(),
                            'the domain no longer exists for its owning tenant',
                        );

                        if ($target->isPlatformManaged()) {
                            $this->ensurePlatformConfigurationIsCurrent($target);
                        }

                        if ($target->is_primary) {
                            return $target;
                        }

                        foreach ($domains as $candidate) {
                            if (
                                $candidate->type === $target->type
                                && $candidate->is_primary
                            ) {
                                $candidate->is_primary = false;
                                ModelPersistence::save($candidate);
                            }
                        }

                        $target->is_primary = true;
                        ModelPersistence::save($target);
                        $this->dispatchAfterCommit(
                            $target,
                            PrimaryDomainChanged::class,
                            static fn (): PrimaryDomainChanged => new PrimaryDomainChanged(
                                $target,
                            ),
                        );

                        return $target;
                    },
                );
            },
        );
    }

    /**
     * Change the role of a custom domain.
     */
    public function changeType(
        TenantDomain $domain,
        string $type,
    ): TenantDomain {
        return $this->forDomain(
            $domain,
            function (TenantDomain $domain) use ($type): TenantDomain {
                if ($domain->isPlatformManaged()) {
                    throw InvalidDomainException::customOnly('changeType');
                }

                if ($domain->type === $type) {
                    return $domain;
                }

                $domain->type = $type;
                ModelPersistence::save($domain);
                $this->dispatchAfterCommit(
                    $domain,
                    DomainTypeChanged::class,
                    static fn (): DomainTypeChanged => new DomainTypeChanged(
                        $domain,
                    ),
                );

                return $domain;
            },
        );
    }

    /**
     * Disable a tenant domain.
     */
    public function disable(TenantDomain $domain): TenantDomain
    {
        return $this->forDomain(
            $domain,
            function (TenantDomain $domain): TenantDomain {
                if ($domain->disabled_at !== null) {
                    return $domain;
                }

                $domain->disabled_at = CarbonImmutable::now();
                $domain->activated_at = null;
                ModelPersistence::save($domain);
                $this->dispatchAfterCommit(
                    $domain,
                    DomainDisabled::class,
                    static fn (): DomainDisabled => new DomainDisabled(
                        $domain,
                    ),
                );

                return $domain;
            },
        );
    }

    /**
     * Remove a tenant domain.
     */
    public function remove(TenantDomain $domain): void
    {
        $this->forDomain(
            $domain,
            static function (TenantDomain $domain): void {
                ModelPersistence::delete($domain);
            },
        );
    }

    /**
     * Run one domain mutation under its authoritative target frame and lock.
     *
     * @template TReturn
     *
     * @param Closure(TenantDomain): TReturn $callback
     * @return TReturn
     */
    protected function forDomain(
        TenantDomain $domain,
        Closure $callback,
    ): mixed {
        return $this->tenancy->forTenant(
            $domain->tenant_id,
            fn (): mixed => $this->mutateDomain($domain, $callback),
        );
    }

    /**
     * Lock and mutate one domain.
     *
     * @template TReturn
     *
     * @param Closure(TenantDomain): TReturn $callback
     * @return TReturn
     */
    protected function mutateDomain(
        TenantDomain $domain,
        Closure $callback,
    ): mixed {
        $connection = $domain->getConnection();

        return $connection->transaction(
            function () use ($domain, $callback): mixed {
                $query = $this->domainQuery()->whereKey(
                    $domain->getKey(),
                );
                $query->lockForUpdate();
                $locked = $query->firstOrFail();

                return $callback($locked);
            },
        );
    }

    /**
     * Rebase one platform-domain row.
     */
    protected function rebaseRow(
        TenantDomain $domain,
        string $platformDomainKey,
        string $base,
        string $role,
    ): bool {
        $connection = $domain->getConnection();

        return $connection->transaction(
            function () use (
                $domain,
                $platformDomainKey,
                $base,
                $role,
            ): bool {
                $query = $this->domainQuery()->whereKey(
                    $domain->getKey(),
                );
                $query->lockForUpdate();
                $locked = $query->firstOrFail();

                $this->ensurePlatformConfigurationMatches(
                    $locked,
                    $platformDomainKey,
                    $base,
                    $role,
                    allowBaseDrift: true,
                );

                if ($locked->base_domain === $base) {
                    return false;
                }

                $oldHostname = $locked->domain;
                $locked->withRecomposition(
                    function () use ($locked, $base): void {
                        $locked->base_domain = $base;
                        ModelPersistence::save($locked);
                    },
                );
                $this->dispatchAfterCommit(
                    $locked,
                    DomainRenamed::class,
                    static fn (): DomainRenamed => new DomainRenamed(
                        $locked,
                        $oldHostname,
                        $locked->domain,
                    ),
                );

                return true;
            },
        );
    }

    /**
     * Demote every primary domain for one role.
     */
    protected function demotePrimaryDomains(string $type): void
    {
        $query = $this->domainQuery()
            ->where('type', $type)
            ->where('is_primary', true);
        $query->orderBy('id');
        $query->lockForUpdate();
        $domains = $query->get();

        foreach ($domains as $domain) {
            $domain->is_primary = false;
            ModelPersistence::save($domain);
        }
    }

    /**
     * Return one configured platform-domain definition.
     *
     * @return array{base_domain: string, role: string, primary: bool}
     */
    protected function platform(string $key): array
    {
        $platform = $this->config->array(
            'tenancy.domains.platform_domains',
        )[$key] ?? null;

        if (! is_array($platform)) {
            throw InvalidDomainException::unknownPlatformDomain($key);
        }

        $base = $platform['base_domain'] ?? null;
        $role = $platform['role'] ?? null;
        $primary = $platform['primary'] ?? null;

        if (
            ! is_string($base)
            || ! is_string($role)
            || ! is_bool($primary)
        ) {
            throw InvalidDomainException::unknownPlatformDomain($key);
        }

        if ($role === DomainRole::LANDLORD_NAME) {
            throw InvalidDomainException::landlordRole();
        }

        return [
            'base_domain' => $this->normalizer->normalize($base)->hostname,
            'role' => $role,
            'primary' => $primary,
        ];
    }

    /**
     * Ensure a platform row agrees with its current keyed config.
     */
    protected function ensurePlatformConfigurationIsCurrent(
        TenantDomain $domain,
        bool $allowBaseDrift = false,
    ): void {
        $key = (string) $domain->platform_domain_key;
        $platform = $this->platform($key);

        $this->ensurePlatformConfigurationMatches(
            $domain,
            $key,
            $platform['base_domain'],
            $platform['role'],
            $allowBaseDrift,
        );
    }

    /**
     * Ensure a platform row agrees with captured keyed config.
     */
    protected function ensurePlatformConfigurationMatches(
        TenantDomain $domain,
        string $expectedKey,
        string $expectedBase,
        string $expectedRole,
        bool $allowBaseDrift = false,
    ): void {
        $key = (string) $domain->platform_domain_key;

        if ($key !== $expectedKey) {
            throw InvalidDomainException::platformConfigurationMismatch(
                $expectedKey,
                'platform_domain_key',
                $expectedKey,
                $key,
            );
        }

        if ($domain->type !== $expectedRole) {
            throw InvalidDomainException::platformConfigurationMismatch(
                $key,
                'role',
                $expectedRole,
                $domain->type,
            );
        }

        if (! $allowBaseDrift && $domain->base_domain !== $expectedBase) {
            throw InvalidDomainException::platformConfigurationMismatch(
                $key,
                'base_domain',
                $expectedBase,
                (string) $domain->base_domain,
            );
        }
    }

    /**
     * Begin a tenant-domain query.
     *
     * @return TenantEloquentBuilder<TenantDomain>
     */
    protected function domainQuery(): TenantEloquentBuilder
    {
        return (new TenantDomain)->newQuery();
    }

    /**
     * Dispatch an optional domain event after the outermost commit.
     *
     * @param class-string $eventClass
     * @param Closure(): object $factory
     */
    protected function dispatchAfterCommit(
        TenantDomain $domain,
        string $eventClass,
        Closure $factory,
    ): void {
        $domain->getConnection()->afterCommit(
            function () use ($eventClass, $factory): void {
                if ($this->events->hasListeners($eventClass)) {
                    $this->events->dispatch($factory());
                }
            },
        );
    }
}
