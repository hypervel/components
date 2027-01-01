<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Seeders;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Seeder;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenantRepository;
use RuntimeException;

use function sprintf;

class LandlordSeeder extends Seeder
{
    /**
     * Create the landlord seeder.
     */
    public function __construct(
        protected TenantRepository $repository,
        protected Repository $config,
    ) {
    }

    /**
     * Ensure the reserved landlord tenant exists.
     */
    public function run(): void
    {
        $this->ensureLandlordExists();
    }

    /**
     * Ensure the reserved landlord tenant exists.
     */
    public function ensureLandlordExists(): Tenant
    {
        $model = $this->tenantModel();
        $landlord = $model->newQuery()->requireWriter()->whereKey(Tenant::LANDLORD_KEY)->first();

        if ($landlord !== null) {
            if ($landlord->getTenantIdentifier() !== Tenant::LANDLORD_SLUG) {
                throw new RuntimeException(
                    sprintf(
                        'The landlord tenant [%s] must use the reserved slug [%s]. Restore that slug before continuing.',
                        Tenant::LANDLORD_KEY,
                        Tenant::LANDLORD_SLUG,
                    ),
                );
            }

            return $landlord;
        }

        $holder = $model->newQuery()
            ->requireWriter()
            ->where('slug', Tenant::LANDLORD_SLUG)
            ->first();

        if ($holder !== null) {
            throw new RuntimeException(
                sprintf(
                    'Tenant [%s] owns the reserved landlord slug [%s]. Rename or delete that tenant before restoring the landlord row.',
                    $holder->getTenantKey(),
                    Tenant::LANDLORD_SLUG,
                ),
            );
        }

        $now = CarbonImmutable::now();

        $model->getConnection()
            ->table($model->getTable())
            ->insert([
                'id' => Tenant::LANDLORD_KEY,
                'name' => 'Landlord',
                'slug' => Tenant::LANDLORD_SLUG,
                'status' => TenantStatus::Active->value,
                'settings' => '{}',
                'activated_at' => $now->ceilSecond(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

        $landlord = $model->newQuery()->requireWriter()->whereKey(Tenant::LANDLORD_KEY)->firstOrFail();
        $keys = $this->repository->cacheKeysFor($landlord);
        $model->getConnection()->afterCommit(fn () => $this->repository->forgetMany($keys));

        return $landlord;
    }

    /**
     * Create the configured tenant model.
     */
    protected function tenantModel(): Tenant
    {
        /** @var class-string<Tenant> $class */
        $class = $this->config->string('tenancy.tenant_model');

        return new $class;
    }
}
