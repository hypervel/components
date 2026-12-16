<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy;

use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Passport\Integrations\Tenancy\Events\PassportKeyRotationDue;
use Hypervel\Passport\Integrations\Tenancy\Jobs\RotatePassportKeys;
use Hypervel\Passport\KeyGenerator;
use Hypervel\Passport\Passport;
use Hypervel\Passport\ServerFactory;
use Hypervel\Passport\SigningKeyRepository;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;

use function array_filter;
use function in_array;
use function is_array;

class TenantSigningKeyRepository extends SigningKeyRepository
{
    /**
     * Create the tenant key store using Passport's existing mutation boundaries.
     */
    public function __construct(
        CacheFactory $cache,
        Repository $config,
        KeyGenerator $generator,
        ServerFactory $servers,
        protected TenancyManager $tenancy,
        protected Dispatcher $events,
    ) {
        parent::__construct($cache, $config, $generator, $servers);
    }

    /**
     * Queue central rotation work or maintain the current tenant's key set.
     */
    public function rotateDueKeys(int $length = KeyGenerator::DEFAULT_LENGTH): void
    {
        $this->ensureNoTransaction();
        /** @var null|Tenant $tenant */
        $tenant = $this->tenancy->tenant();

        if ($tenant === null) {
            $this->dispatchDueRotations($length);

            return;
        }

        if (! $tenant->getTenantStatus()->processesBackgroundWork()) {
            return;
        }

        $this->tenancy->ensureTenantWriteAllowed(static::class);
        // Include waiting keys: their future activation already satisfies this rotation period.
        $key = Passport::signingKey()->newQuery()->useWritePdo()
            ->whereNotNull('private_key')->latest('activates_at')->latest('id')->first();

        if ($key !== null && $key->activates_at <= CarbonImmutable::now()->subDays($this->config->integer('passport.key_rotation.days'))) {
            if ($this->rotationMode($tenant) === 'automatic') {
                $this->rotate($length);

                return;
            }

            if ($this->events->hasListeners(PassportKeyRotationDue::class)) {
                $this->events->dispatch(new PassportKeyRotationDue($tenant->getTenantKey(), $key->id, $key->activates_at));
            }
        }

        $this->prune();
    }

    /**
     * Scan eligible tenants in bounded batches without generating keys in the scheduler.
     */
    protected function dispatchDueRotations(int $length): void
    {
        $this->tenancy->withoutTenantScope(function () use ($length): void {
            $keys = Passport::signingKey();
            $keys->newQuery()->select('tenant_id')->whereNotNull('private_key')
                ->groupBy('tenant_id')
                ->havingRaw('max(activates_at) <= ?', [CarbonImmutable::now()->subDays($this->config->integer('passport.key_rotation.days'))])
                // Advance the key query itself so each page skips previously aggregated owners.
                ->toBase()->chunkById(1000, function (Collection $owners) use ($length): void {
                    foreach ($this->eligibleTenants()->whereIn('id', $owners->pluck('tenant_id'))->get() as $tenant) {
                        $this->tenancy->forTenant($tenant, function () use ($tenant, $length): void {
                            if ($this->rotationMode($tenant) === 'automatic') {
                                RotatePassportKeys::dispatch($tenant->getTenantKey(), $length);
                            } else {
                                $this->rotateDueKeys($length);
                            }
                        });
                    }
                }, 'tenant_id');

            $keys->newQuery()->select('tenant_id')->distinct()
                ->where('retires_at', '<=', CarbonImmutable::now())
                ->toBase()->chunkById(1000, function (Collection $owners): void {
                    foreach ($this->eligibleTenants()->whereIn('id', $owners->pluck('tenant_id'))->get() as $tenant) {
                        // Pruning must not send a newly due automatic tenant through inline RSA generation.
                        $this->tenancy->forTenant($tenant, fn () => $this->prune());
                    }
                }, 'tenant_id');
        });
    }

    /**
     * Select tenants that can process key maintenance, including the landlord.
     *
     * @return Builder<Tenant>
     */
    protected function eligibleTenants(): Builder
    {
        $model = $this->config->string('tenancy.tenant_model');

        return (new $model)->newQuery()->useWritePdo()
            ->whereIn('status', array_filter(TenantStatus::cases(), static fn (TenantStatus $status): bool => $status->processesBackgroundWork()))
            // Exclude the remaining write-frozen state from Tenant::isWriteFrozenState().
            ->where(static fn (Builder $query) => $query
                ->where('status', '!=', TenantStatus::Provisioning)
                ->orWhereNull('imported_manifest_hash'));
    }

    /**
     * Return the tenant's replacement policy without changing an uploaded key implicitly.
     */
    protected function rotationMode(Tenant $tenant): string
    {
        $settings = $tenant->settings['passport'] ?? [];
        $mode = is_array($settings) ? ($settings['key_rotation_mode'] ?? 'automatic') : null;

        if (! in_array($mode, ['automatic', 'manual'], true)) {
            throw MisconfigurationException::because('Tenant passport.key_rotation_mode must be automatic or manual.');
        }

        return $mode;
    }

    /**
     * Serialize all management operations for this tenant's key set.
     */
    protected function keySetName(): string
    {
        return $this->tenancy->tenantOrFail()->getTenantKey();
    }
}
