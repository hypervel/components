<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Scout;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Contracts\SearchableInterface;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\ModelObserver;
use Hypervel\Scout\Scout;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Scout\Searchable;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Exceptions\TenantScoutException;
use Hypervel\Tenancy\TenancyManager;

use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_values;
use function class_exists;
use function in_array;
use function is_a;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function trim;

class ScoutIntegration
{
    /**
     * Create the Scout integration.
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
     * Scout stores the callbacks for the worker lifetime, and the settings
     * maps are process-global configuration shared by all requests.
     */
    #[BootOnly]
    public function initialize(): void
    {
        if (! $this->app->providerIsLoaded(ScoutServiceProvider::class)) {
            return;
        }

        $this->scout->validate();
        $this->composeIndexSettings();
        $this->app->tag(
            TenantScoutIndexPurger::class,
            TenantExternalStateCleaner::TAG,
        );
        $this->app->singletonIf(
            ModelObserver::class,
            fn (): TenantModelObserver => new TenantModelObserver(
                $this->tenancy,
                $this->scout,
            ),
        );

        Scout::prepareBuilderUsing($this->prepareBuilder(...));
        Scout::prepareSearchableDocumentUsing(
            $this->prepareDocument(...),
        );
        Scout::prepareIndexSettingsUsing($this->prepareSettings(...));
        Scout::guardModelFlushUsing($this->guardFlush(...));
    }

    /**
     * Apply the current tenant to one terminal external search.
     */
    protected function prepareBuilder(
        Builder $builder,
        Engine $engine,
    ): void {
        $model = $builder->model;

        if (! $this->scout->isTenantScoped($model::class)) {
            return;
        }

        if ($this->scout->externalDriver($engine, $model::class) === null) {
            return;
        }

        $this->scout->ensureModelIsDeclared($model);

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
    }

    /**
     * Add the model's owner to one final external document.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    protected function prepareDocument(
        array $document,
        Model $model,
        Engine $engine,
    ): array {
        if (! $this->scout->isTenantScoped($model::class)) {
            return $document;
        }

        if ($this->scout->externalDriver($engine, $model::class) === null) {
            return $document;
        }

        $this->scout->ensureModelIsDeclared($model);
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
    protected function prepareSettings(
        array $settings,
        ?Model $model,
        Engine $engine,
        string $index,
    ): array {
        if ($model === null) {
            $owner = $this->scout->ownerOf($index);

            if ($owner === null) {
                return $settings;
            }

            $model = new $owner;
        }

        if (! $this->scout->isTenantScoped($model::class)) {
            return $settings;
        }

        $driver = $this->scout->externalDriver(
            $engine,
            $model::class,
        );

        if ($driver === null) {
            return $settings;
        }

        $this->scout->ensureModelIsDeclared($model);

        return match ($driver) {
            'algolia' => $this->prepareAlgoliaSettings(
                $settings,
                $index,
            ),
            'meilisearch' => $this->prepareMeilisearchSettings(
                $settings,
                $index,
            ),
            'typesense' => $this->prepareTypesenseSettings(
                $settings,
            ),
        };
    }

    /**
     * Guard a whole shared-index flush.
     */
    protected function guardFlush(
        Model $model,
        Engine $engine,
        bool $force,
    ): void {
        if (! $this->scout->isTenantScoped($model::class)) {
            return;
        }

        if ($this->scout->externalDriver($engine, $model::class) === null) {
            return;
        }

        $this->scout->ensureModelIsDeclared($model);

        if ($force || $this->tenancy->isBypassed()) {
            return;
        }

        throw TenantScoutException::sharedIndexFlush($model::class);
    }

    /**
     * Add missing declarations to Scout's native settings maps.
     */
    protected function composeIndexSettings(): void
    {
        foreach ($this->scout->declaredModels() as $modelClass => $model) {
            $driver = $this->scout->externalDriver(
                $model->searchableUsing(),
                $modelClass,
            );

            if (! in_array($driver, ['algolia', 'meilisearch'], true)) {
                continue;
            }

            $key = "scout.{$driver}.index-settings";
            $settings = $this->config->array($key, []);

            foreach ($this->scout->indexesFor($modelClass, $model) as $index) {
                if ($this->settingsContainIndex($settings, $index)) {
                    continue;
                }

                $settings[
                    $index === $model->indexableAs()
                        ? $modelClass
                        : $index
                ] = [];
            }

            $this->config->set($key, $settings);
        }
    }

    /**
     * Determine whether settings already target an effective index.
     *
     * @param array<mixed, mixed> $settings
     */
    protected function settingsContainIndex(
        array $settings,
        string $target,
    ): bool {
        foreach ($settings as $name => $value) {
            if (is_int($name)) {
                if (! is_string($value)) {
                    continue;
                }

                $name = $value;
            }

            if ($this->effectiveSettingsIndex($name) === $target) {
                return true;
            }
        }

        return false;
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

            /** @var Model&SearchableInterface $model */
            $model = new $name;

            return $model->indexableAs();
        }

        $prefix = $this->config->string('scout.prefix', '');

        return Str::startsWith($name, $prefix)
            ? $name
            : $prefix . $name;
    }

    /**
     * Normalize Algolia's reserved faceting attribute.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    protected function prepareAlgoliaSettings(
        array $settings,
        string $index,
    ): array {
        $attributes = $settings['attributesForFaceting'] ?? [];

        if (! is_array($attributes) || ! array_is_list($attributes)) {
            throw TenantScoutException::invalidSettings(
                'algolia',
                $index,
                'attributesForFaceting',
            );
        }

        $settings['attributesForFaceting'] = [
            ...array_values(array_filter(
                $attributes,
                fn (mixed $attribute): bool => ! is_string($attribute)
                    || $this->unwrapAlgoliaAttribute($attribute)
                        !== ScoutConfiguration::TENANT_FIELD,
            )),
            'filterOnly(' . ScoutConfiguration::TENANT_FIELD . ')',
        ];

        return $settings;
    }

    /**
     * Return the innermost Algolia faceting attribute.
     */
    protected function unwrapAlgoliaAttribute(string $attribute): string
    {
        $attribute = trim($attribute);

        while (preg_match(
            '/^(?:filterOnly|searchable|afterDistinct)\((.*)\)$/',
            $attribute,
            $matches,
        ) === 1) {
            $attribute = trim($matches[1]);
        }

        return $attribute;
    }

    /**
     * Normalize Meilisearch's reserved filter rule.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    protected function prepareMeilisearchSettings(
        array $settings,
        string $index,
    ): array {
        $attributes = $settings['filterableAttributes'] ?? [];

        if (! is_array($attributes) || ! array_is_list($attributes)) {
            throw TenantScoutException::invalidSettings(
                'meilisearch',
                $index,
                'filterableAttributes',
            );
        }

        $normalized = [];

        foreach ($attributes as $attribute) {
            if ($attribute === ScoutConfiguration::TENANT_FIELD) {
                continue;
            }

            if (
                ! is_array($attribute)
                || ! isset($attribute['attributePatterns'])
                || ! is_array($attribute['attributePatterns'])
                || ! array_is_list($attribute['attributePatterns'])
            ) {
                $normalized[] = $attribute;

                continue;
            }

            $patterns = array_values(array_filter(
                $attribute['attributePatterns'],
                static fn (mixed $pattern): bool => $pattern
                    !== ScoutConfiguration::TENANT_FIELD,
            ));

            if ($patterns === []) {
                continue;
            }

            $attribute['attributePatterns'] = $patterns;
            $normalized[] = $attribute;
        }

        $settings['filterableAttributes'] = [
            ...$normalized,
            [
                'attributePatterns' => [
                    ScoutConfiguration::TENANT_FIELD,
                ],
                'features' => [
                    'facetSearch' => false,
                    'filter' => [
                        'equality' => true,
                        'comparison' => false,
                    ],
                ],
            ],
        ];

        return $settings;
    }

    /**
     * Normalize Typesense's reserved collection field.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    protected function prepareTypesenseSettings(array $settings): array
    {
        $fields = $settings['fields'] ?? null;

        if (! is_array($fields) || ! array_is_list($fields)) {
            return $settings;
        }

        $settings['fields'] = [
            ...array_values(array_filter(
                $fields,
                static fn (mixed $field): bool => ! is_array($field)
                    || ($field['name'] ?? null)
                        !== ScoutConfiguration::TENANT_FIELD,
            )),
            [
                'name' => ScoutConfiguration::TENANT_FIELD,
                'type' => 'string',
            ],
        ];

        return $settings;
    }
}
