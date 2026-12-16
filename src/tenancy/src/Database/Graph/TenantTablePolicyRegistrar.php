<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Graph;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;

use function array_keys;
use function array_map;
use function in_array;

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
     * Registered global foreign-key references.
     *
     * @var list<array{owner: string, reference: array<string, mixed>, optional: bool}>
     */
    protected array $globalReferences = [];

    /**
     * Registered global polymorphic relationships.
     *
     * @var list<array{owner: string, morph: array<string, mixed>, optional: bool}>
     */
    protected array $globalMorphs = [];

    /**
     * Live schema inspection policy resolvers.
     *
     * @var list<array{owner: string, resolver: Closure(): array{policies?: list<TenantTablePolicy>, globalTables?: list<string>}}>
     */
    protected array $liveResolvers = [];

    /**
     * Create the table policy registrar.
     */
    public function __construct(
        protected Repository $config,
    ) {
    }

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
     * Register a foreign-key reference from a tenant-owned table to a global table.
     *
     * On the shared registrar, registrations affect every later archive
     * schema check and tenant data operation.
     *
     * @param array<string, mixed> $reference
     */
    #[BootOnly(whenShared: true)]
    public function registerGlobalReference(
        string $owner,
        array $reference,
        bool $optional = false,
    ): void {
        $this->globalReferences[] = [
            'owner' => $owner,
            'reference' => $reference,
            'optional' => $optional,
        ];
    }

    /**
     * Register a polymorphic reference from a tenant-owned table to a global table.
     *
     * On the shared registrar, registrations affect every later archive
     * schema check and tenant data operation.
     *
     * @param array<string, mixed> $morph
     */
    #[BootOnly(whenShared: true)]
    public function registerGlobalMorph(
        string $owner,
        array $morph,
        bool $optional = false,
    ): void {
        $this->globalMorphs[] = [
            'owner' => $owner,
            'morph' => $morph,
            'optional' => $optional,
        ];
    }

    /**
     * Register a live policy resolver evaluated during schema inspection.
     *
     * @internal
     *
     * @param Closure(): array{policies?: list<TenantTablePolicy>, globalTables?: list<string>} $resolver
     */
    #[BootOnly(whenShared: true)]
    public function registerLivePolicyResolver(string $owner, Closure $resolver): void
    {
        $this->liveResolvers[] = [
            'owner' => $owner,
            'resolver' => $resolver,
        ];
    }

    /**
     * Resolve all policies and global tables including live inspection resolvers.
     *
     * @internal
     *
     * @return array{policies: array<string, TenantTablePolicy>, globalTables: list<string>}
     */
    public function resolveForInspection(): array
    {
        if ($this->liveResolvers === []) {
            return [
                'policies' => $this->policies(),
                'globalTables' => $this->globalTables(),
            ];
        }

        $inspection = clone $this;

        foreach ($this->liveResolvers as ['owner' => $owner, 'resolver' => $resolver]) {
            $resolved = $resolver();

            foreach ($resolved['policies'] ?? [] as $policy) {
                $inspection->register($owner, $policy);
            }

            foreach ($resolved['globalTables'] ?? [] as $table) {
                $inspection->registerGlobal($owner, $table);
            }
        }

        return [
            'policies' => $inspection->policies(),
            'globalTables' => $inspection->globalTables(),
        ];
    }

    /**
     * Determine whether a table is explicitly declared as global.
     */
    public function declaresGlobal(string $table): bool
    {
        return isset($this->globalTables[$table])
            || in_array(
                $table,
                $this->config->array('tenancy.schema.global_tables', []),
                true,
            );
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
        return array_map(
            static fn (int|string $table): string => (string) $table,
            array_keys($this->globalTables),
        );
    }

    /**
     * Return all registered global foreign-key references.
     *
     * @return list<array{owner: string, reference: array<string, mixed>, optional: bool}>
     */
    public function globalReferences(): array
    {
        return $this->globalReferences;
    }

    /**
     * Return all registered global polymorphic relationships.
     *
     * @return list<array{owner: string, morph: array<string, mixed>, optional: bool}>
     */
    public function globalMorphs(): array
    {
        return $this->globalMorphs;
    }
}
