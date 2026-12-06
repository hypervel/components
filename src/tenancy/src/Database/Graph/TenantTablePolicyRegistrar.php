<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Graph;

use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;

use function array_keys;
use function array_map;

class TenantTablePolicyRegistrar
{
    /**
     * Registered policies keyed by table.
     *
     * @var array<string, array{owner: string, policy: TenantTablePolicy}>
     */
    protected array $policies = [];

    /**
     * Registered global table owners keyed by table.
     *
     * @var array<string, string>
     */
    protected array $globalTables = [];

    /**
     * Register a table policy.
     *
     * On the shared registrar, registrations affect every later schema
     * check and tenant data operation.
     */
    #[BootOnly(whenShared: true)]
    public function register(
        string $owner,
        TenantTablePolicy $policy,
    ): void {
        if (isset($this->policies[$policy->table])) {
            $registered = $this->policies[$policy->table]['owner'];

            throw MisconfigurationException::because(
                "tenant table [{$policy->table}] is registered by both [{$registered}] and [{$owner}]. Each table policy must have one owner.",
            );
        }

        $this->policies[$policy->table] = [
            'owner' => $owner,
            'policy' => $policy,
        ];
    }

    /**
     * Register a table that belongs to no tenant.
     *
     * On the shared registrar, registrations affect every later schema
     * check and tenant data operation.
     */
    #[BootOnly(whenShared: true)]
    public function registerGlobal(string $owner, string $table): void
    {
        if (isset($this->globalTables[$table])) {
            throw MisconfigurationException::because(
                "global table [{$table}] is registered by both [{$this->globalTables[$table]}] and [{$owner}]. Each global table must have one owner.",
            );
        }

        $this->globalTables[$table] = $owner;
    }

    /**
     * Return all registered table policies.
     *
     * @return array<string, TenantTablePolicy>
     */
    public function policies(): array
    {
        return array_map(
            static fn (array $registered): TenantTablePolicy => $registered['policy'],
            $this->policies,
        );
    }

    /**
     * Return all registered global tables.
     *
     * @return list<string>
     */
    public function globalTables(): array
    {
        return array_keys($this->globalTables);
    }
}
