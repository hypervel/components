<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Graph;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Model;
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
     * Cached global-table lookups keyed by concrete model class.
     *
     * @var array<class-string<Model>, array{table: string, global: bool}>
     */
    protected array $modelGlobalTables = [];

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
        $this->modelGlobalTables = [];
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
     * Determine whether a model's current table is explicitly declared as global.
     *
     * @internal
     */
    public function declaresGlobalForModel(Model $model): bool
    {
        $table = $model->getTable();
        $cached = $this->modelGlobalTables[$model::class] ?? null;

        if ($cached !== null && $cached['table'] === $table) {
            return $cached['global'];
        }

        $global = $this->declaresGlobal($table);
        $this->modelGlobalTables[$model::class] = [
            'table' => $table,
            'global' => $global,
        ];

        return $global;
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
