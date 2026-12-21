<?php

declare(strict_types=1);

namespace Hypervel\Scout\Integrations\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Contracts\ConfiguresFilterAttributes;
use Hypervel\Scout\Contracts\UpdatesIndexSettings;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Engines\TypesenseEngine;
use Hypervel\Scout\Integrations\Tenancy\Exceptions\TenantScoutException;
use Hypervel\Scout\Scout;
use Hypervel\Scout\Searchable;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\TenancyManager;

use function array_key_exists;
use function class_exists;
use function is_a;
use function is_int;
use function is_string;

class TenancyIntegration
{
    /**
     * Whether this integration has already booted for the application.
     */
    protected bool $booted = false;

    /**
     * Create the Scout tenancy integration.
     */
    public function __construct(
        protected Application $app,
        protected Repository $config,
        protected ScoutConfiguration $scout,
        protected TenancyManager $tenancy,
    ) {
    }

    /**
     * Initialize tenant isolation for Scout.
     *
     * Scout stores the integration for the worker lifetime so every search,
     * document, settings, and flush boundary enforces tenant ownership.
     */
    #[BootOnly]
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;

        $this->app->tag(
            TenantScoutIndexPurger::class,
            TenantExternalStateCleaner::TAG,
        );

        Scout::useTenancyIntegration($this);

        $this->app->booted(function (): void {
            $this->scout->validateConfigured();
        });
    }

    /**
     * Guard a tenant-scoped model operation before entering an external engine.
     *
     * Returns true when the model is tenant-scoped on an external engine.
     */
    public function guardEngine(Model $model, Engine $engine): bool
    {
        if (! $this->scout->isTenantScoped($model::class)) {
            return false;
        }

        if (! $this->scout->ensurePartitionedEngine($engine, $model::class)) {
            return false;
        }

        $this->scout->ensureModelIsAdmitted($model);

        return true;
    }

    /**
     * Return the owning model for an effective index on the given engine.
     */
    public function ownerOf(string $index, Engine $engine): ?Model
    {
        return $this->scout->ownerOf($index, $engine);
    }

    /**
     * Guard index creation before creating an external index and return the resolved owner model.
     */
    public function guardIndexCreation(?Model $model, Engine $engine, string $index): ?Model
    {
        $owner = $model ?? $this->scout->ownerOf($index, $engine);

        if ($owner === null) {
            return null;
        }

        if (! $this->guardEngine($owner, $engine)) {
            return $owner;
        }

        if ($engine instanceof UpdatesIndexSettings && ! $engine instanceof ConfiguresFilterAttributes) {
            throw TenantScoutException::unsupportedSettingsEngine($owner::class, $engine::class);
        }

        return $owner;
    }

    /**
     * Apply the current tenant to one terminal external search.
     *
     * @param Builder<*> $builder
     */
    public function prepareBuilder(
        Builder $builder,
        Engine $engine,
    ): void {
        $model = $builder->model;

        if (! $this->guardEngine($model, $engine)) {
            return;
        }

        if ($this->tenancy->isBypassed()) {
            return;
        }

        if ($builder->callback !== null) {
            throw TenantScoutException::rawCallback($model::class);
        }

        $tenantKey = $this->tenancy->tenantKey()
            ?? throw TenantContextMissingException::forScoutSearch(
                $model::class,
            );

        if (
            array_key_exists(
                ScoutConfiguration::TENANT_FIELD,
                $builder->whereIns,
            )
            || array_key_exists(
                ScoutConfiguration::TENANT_FIELD,
                $builder->whereNotIns,
            )
        ) {
            throw TenantScoutException::unsafeFilter($model::class);
        }

        $wheres = [];

        foreach ($builder->wheres as $where) {
            if ($where['field'] !== ScoutConfiguration::TENANT_FIELD) {
                $wheres[] = $where;

                continue;
            }

            if ($where['operator'] !== '=') {
                throw TenantScoutException::unsafeFilter($model::class);
            }

            if ($where['value'] !== $tenantKey) {
                throw TenantMismatchException::forScoutSearch(
                    $model::class,
                    $where['value'],
                    $tenantKey,
                );
            }
        }

        $builder->wheres = $wheres;
        $builder->where(ScoutConfiguration::TENANT_FIELD, $tenantKey);

        if ($engine instanceof TypesenseEngine && ! $builder->explicitFiltersOnly) {
            // Typesense skips filter_by on curated and pinned hits unless explicitly enabled.
            $builder->options['filter_curated_hits'] = true;
        }
    }

    /**
     * Add the model's owner to one final external document.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public function prepareDocument(
        array $document,
        Model $model,
        Engine $engine,
    ): array {
        if (! $this->guardEngine($model, $engine)) {
            return $document;
        }

        $tenantKey = $model->getAttribute('tenant_id');

        if (! is_string($tenantKey) || $tenantKey === '') {
            throw TenantScoutException::missingDocumentOwner(
                $model::class,
            );
        }

        $document[ScoutConfiguration::TENANT_FIELD] = $tenantKey;

        return $document;
    }

    /**
     * Add the reserved tenant field to one owned external index.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public function prepareSettings(
        array $settings,
        ?Model $owner,
        Engine $engine,
    ): array {
        if ($owner === null || ! $this->guardEngine($owner, $engine)) {
            return $settings;
        }

        if (! $engine instanceof ConfiguresFilterAttributes) {
            throw TenantScoutException::unsupportedSettingsEngine($owner::class, $engine::class);
        }

        return $engine->configureFilterAttribute($settings, ScoutConfiguration::TENANT_FIELD);
    }

    /**
     * Guard a whole shared-index flush.
     */
    public function guardFlush(
        Model $model,
        Engine $engine,
        bool $force,
    ): void {
        if (! $this->guardEngine($model, $engine)) {
            return;
        }

        if ($force || $this->tenancy->isBypassed()) {
            return;
        }

        throw TenantScoutException::sharedIndexFlush($model::class);
    }

    /**
     * Compose missing tenant index-settings targets and resolved owners for one sync command run.
     *
     * @param array<int|string, mixed> $indexes
     * @return array{0: array<int|string, mixed>, 1: array<string, Model>}
     */
    public function prepareSyncIndexSettings(array $indexes, Engine $engine): array
    {
        $validated = $this->scout->validateModelSet(
            $this->scout->models(),
            requirePurgeCapability: false,
        );

        $owners = [];
        $targets = [];

        foreach ($validated as $modelClass => $entry) {
            if (! $entry['external'] || $entry['engine'] !== $engine) {
                continue;
            }

            foreach ($entry['indexes'] as $index) {
                $owners[$index] = $entry['model'];
                $targets[] = [$index, $index === $entry['write'] ? $modelClass : $index];
            }
        }

        if ($owners === []) {
            return [$indexes, []];
        }

        $existingIndexes = [];

        foreach ($indexes as $name => $value) {
            if (is_int($name)) {
                if (! is_string($value)) {
                    continue;
                }

                $name = $value;
            }

            $existingIndexes[$this->effectiveSettingsIndex($name)] = true;
        }

        foreach ($targets as [$index, $settingsKey]) {
            if (isset($existingIndexes[$index])) {
                continue;
            }

            $indexes[$settingsKey] = [];
            $existingIndexes[$index] = true;
        }

        return [$indexes, $owners];
    }

    /**
     * Resolve a settings-map name exactly like Scout's settings commands.
     */
    protected function effectiveSettingsIndex(string $name): string
    {
        if (class_exists($name)) {
            if (
                ! is_a($name, Model::class, true)
                || ! isset(class_uses_recursive($name)[Searchable::class])
            ) {
                // Scout treats every existing class key as a model, so guessing here could erase its settings.
                throw MisconfigurationException::because(
                    "Scout index-settings key [{$name}] must name an Eloquent model using [" . Searchable::class . '] or a raw index name that is not an existing class.',
                );
            }
        }

        return Scout::resolveIndexName($name, $this->config);
    }
}
