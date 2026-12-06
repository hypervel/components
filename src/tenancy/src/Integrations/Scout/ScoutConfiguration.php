<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Scout;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Contracts\SearchableInterface;
use Hypervel\Scout\Engines\AlgoliaEngine;
use Hypervel\Scout\Engines\CollectionEngine;
use Hypervel\Scout\Engines\DatabaseEngine;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Engines\MeilisearchEngine;
use Hypervel\Scout\Engines\NullEngine;
use Hypervel\Scout\Engines\TypesenseEngine;
use Hypervel\Scout\Searchable;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantScoutException;
use ReflectionClass;

use function array_diff;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function class_exists;
use function get_debug_type;
use function in_array;
use function is_a;
use function is_array;
use function is_string;
use function reset;
use function trim;

class ScoutConfiguration
{
    public const string TENANT_FIELD = '__tenant_id';

    /**
     * Tenant-scoped trait membership by model class.
     *
     * @var array<class-string<Model>, bool>
     */
    protected array $tenantScoped = [];

    /**
     * Create the Scout configuration owner.
     */
    public function __construct(protected Repository $config)
    {
    }

    /**
     * Validate the complete tenant Scout configuration.
     */
    public function validate(): void
    {
        $models = $this->declaredModels();
        $owners = [];

        foreach ($models as $modelClass => $model) {
            $driver = $this->externalDriver(
                $model->searchableUsing(),
                $modelClass,
            );
            $indexes = $this->indexesFor($modelClass, $model);
            $writeIndex = $model->indexableAs();
            $readIndex = $model->searchableAs();
            $prefix = $this->config->string('scout.prefix', '');

            if (
                in_array($driver, ['algolia', 'meilisearch'], true)
                && $readIndex !== $writeIndex
                && $prefix !== ''
                && ! Str::startsWith($readIndex, $prefix)
            ) {
                throw MisconfigurationException::because(
                    "Scout read index [{$readIndex}] for [{$modelClass}] must include configured prefix [{$prefix}] because distinct searchableAs() targets are added to native settings by effective name.",
                );
            }

            foreach ($indexes as $index) {
                if (isset($owners[$index])) {
                    throw MisconfigurationException::because(
                        "Scout index [{$index}] is claimed by both [{$owners[$index]}] and [{$modelClass}]. Give every tenant-searchable index exactly one model owner.",
                    );
                }

                $owners[$index] = $modelClass;
            }
        }

        $credentialModels = $this->credentialModelClasses();
        $credentialDriver = null;

        foreach ($credentialModels as $modelClass) {
            if (! array_key_exists($modelClass, $models)) {
                throw MisconfigurationException::because(
                    "Scout credential model [{$modelClass}] must also be declared in [tenancy.scout.models].",
                );
            }

            $model = $models[$modelClass];
            $driver = $this->externalDriver(
                $model->searchableUsing(),
                $modelClass,
            );

            if ($driver === null) {
                throw MisconfigurationException::because(
                    "Scout credential model [{$modelClass}] must use Algolia, Meilisearch, or Typesense. Local Scout engines do not issue direct-search credentials.",
                );
            }

            if ($credentialDriver !== null && $credentialDriver !== $driver) {
                throw MisconfigurationException::because(
                    'Scout credential models must use one external engine because one credential cannot span search services.',
                );
            }

            $credentialDriver = $driver;
        }

        if ($this->config->integer('tenancy.scout.credentials.ttl_seconds') <= 0) {
            throw MisconfigurationException::because(
                'scout.credentials.ttl_seconds must be a positive integer.',
            );
        }
    }

    /**
     * Return every declared model instance keyed by class.
     *
     * @return array<class-string<Model&SearchableInterface>, Model&SearchableInterface>
     */
    public function declaredModels(): array
    {
        $declarations = $this->declarations();
        $models = [];

        foreach ($declarations as $modelClass => $options) {
            if (
                ! is_string($modelClass)
                || ! class_exists($modelClass)
                || ! is_a($modelClass, Model::class, true)
            ) {
                $description = is_string($modelClass)
                    ? $modelClass
                    : get_debug_type($modelClass);

                throw MisconfigurationException::because(
                    "Scout model declaration [{$description}] must name an Eloquent model class.",
                );
            }

            $reflection = new ReflectionClass($modelClass);

            if (! $reflection->isInstantiable()) {
                throw MisconfigurationException::because(
                    "Scout model declaration [{$modelClass}] must be instantiable.",
                );
            }

            $traits = class_uses_recursive($modelClass);

            if (! isset($traits[Searchable::class])) {
                throw MisconfigurationException::because(
                    "Scout model declaration [{$modelClass}] must use [" . Searchable::class . '].',
                );
            }

            if (! $this->isTenantScoped($modelClass)) {
                throw MisconfigurationException::because(
                    "Scout model declaration [{$modelClass}] must use [" . TenantScoped::class . '] so database and external search paths share one ownership rule.',
                );
            }

            /** @var class-string<Model&SearchableInterface> $modelClass */
            // Validate index declarations before any consumer builds its final list.
            $this->additionalIndexes($modelClass, $options);
            $models[$modelClass] = new $modelClass;
        }

        return $models;
    }

    /**
     * Determine whether a model is tenant scoped.
     *
     * @param class-string<Model> $model
     */
    public function isTenantScoped(string $model): bool
    {
        return $this->tenantScoped[$model] ??= isset(
            class_uses_recursive($model)[TenantScoped::class],
        );
    }

    /**
     * Ensure a tenant-scoped model is declared.
     */
    public function ensureModelIsDeclared(Model $model): void
    {
        if (! array_key_exists($model::class, $this->declarations())) {
            throw TenantScoutException::undeclaredModel($model::class);
        }
    }

    /**
     * Return the supported external driver for an engine.
     *
     * @return null|'algolia'|'meilisearch'|'typesense'
     */
    public function externalDriver(Engine $engine, string $model): ?string
    {
        return match (true) {
            $engine instanceof AlgoliaEngine => 'algolia',
            $engine instanceof MeilisearchEngine => 'meilisearch',
            $engine instanceof TypesenseEngine => 'typesense',
            $engine instanceof DatabaseEngine,
            $engine instanceof CollectionEngine,
            $engine instanceof NullEngine => null,
            default => throw TenantScoutException::unsupportedEngine(
                $model,
                $engine::class,
            ),
        };
    }

    /**
     * Return every effective index owned by a declared model.
     *
     * @param class-string<Model&SearchableInterface> $modelClass
     * @return non-empty-list<string>
     */
    public function indexesFor(
        string $modelClass,
        ?Model $model = null,
    ): array {
        $declarations = $this->declarations();

        if (! array_key_exists($modelClass, $declarations)) {
            throw TenantScoutException::undeclaredModel($modelClass);
        }

        $model ??= new $modelClass;
        /** @var Model&SearchableInterface $model */
        $writeIndex = $model->indexableAs();
        $readIndex = $model->searchableAs();

        if (trim($writeIndex) === '') {
            throw MisconfigurationException::because(
                "Scout model [{$modelClass}] must return a non-empty indexableAs() name.",
            );
        }

        if (trim($readIndex) === '') {
            throw MisconfigurationException::because(
                "Scout model [{$modelClass}] must return a non-empty searchableAs() name.",
            );
        }

        $indexes = [$writeIndex];

        if ($readIndex !== $writeIndex) {
            $indexes[] = $readIndex;
        }

        foreach ($this->additionalIndexes(
            $modelClass,
            $declarations[$modelClass],
        ) as $additionalIndex) {
            if (in_array($additionalIndex, $indexes, true)) {
                throw MisconfigurationException::because(
                    "Scout additional index [{$additionalIndex}] for [{$modelClass}] repeats an index inferred from indexableAs() or searchableAs().",
                );
            }

            $indexes[] = $additionalIndex;
        }

        return $indexes;
    }

    /**
     * Return the declared owner of an effective index.
     *
     * @return null|class-string<Model&SearchableInterface>
     */
    public function ownerOf(string $index): ?string
    {
        foreach ($this->declaredModels() as $modelClass => $model) {
            if (in_array($index, $this->indexesFor($modelClass, $model), true)) {
                return $modelClass;
            }
        }

        return null;
    }

    /**
     * Return the models exposed through direct-search credentials.
     *
     * @return list<class-string<Model&SearchableInterface>>
     */
    public function credentialModelClasses(): array
    {
        $models = $this->config->array('tenancy.scout.credentials.models');

        if (! array_is_list($models)) {
            throw MisconfigurationException::because(
                'scout.credentials.models must be a list of declared model classes.',
            );
        }

        $validated = [];

        foreach ($models as $model) {
            if (! is_string($model) || $model === '') {
                throw MisconfigurationException::because(
                    'scout.credentials.models must contain only non-empty model class names.',
                );
            }

            if (in_array($model, $validated, true)) {
                throw MisconfigurationException::because(
                    "Scout credential model [{$model}] is declared more than once.",
                );
            }

            $validated[] = $model;
        }

        return $validated;
    }

    /**
     * Return the raw model declarations.
     *
     * @return array<mixed, mixed>
     */
    protected function declarations(): array
    {
        return $this->config->array('tenancy.scout.models');
    }

    /**
     * Return and validate a model's additional effective indexes.
     *
     * @param class-string<Model&SearchableInterface> $modelClass
     * @return list<string>
     */
    protected function additionalIndexes(
        string $modelClass,
        mixed $options,
    ): array {
        if (! is_array($options)) {
            throw MisconfigurationException::because(
                "Scout model [{$modelClass}] options must be an array.",
            );
        }

        $unknown = array_diff(array_keys($options), ['indexes']);

        if ($unknown !== []) {
            throw MisconfigurationException::because(
                "Scout model [{$modelClass}] has unknown option [" . (string) reset($unknown) . ']. Supported options: indexes.',
            );
        }

        $indexes = $options['indexes'] ?? [];

        if (! is_array($indexes) || ! array_is_list($indexes)) {
            throw MisconfigurationException::because(
                "Scout model [{$modelClass}] indexes must be a list of effective index names.",
            );
        }

        $prefix = $this->config->string('scout.prefix', '');
        $validated = [];

        foreach ($indexes as $index) {
            if (! is_string($index) || trim($index) === '') {
                throw MisconfigurationException::because(
                    "Scout model [{$modelClass}] indexes must contain only non-empty strings.",
                );
            }

            if ($prefix !== '' && ! Str::startsWith($index, $prefix)) {
                throw MisconfigurationException::because(
                    "Scout additional index [{$index}] for [{$modelClass}] must include configured prefix [{$prefix}] because within() does not add it.",
                );
            }

            if (in_array($index, $validated, true)) {
                throw MisconfigurationException::because(
                    "Scout additional index [{$index}] is repeated for [{$modelClass}].",
                );
            }

            $validated[] = $index;
        }

        return $validated;
    }
}
