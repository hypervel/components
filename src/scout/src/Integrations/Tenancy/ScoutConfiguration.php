<?php

declare(strict_types=1);

namespace Hypervel\Scout\Integrations\Tenancy;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelDiscovery;
use Hypervel\Scout\Contracts\ConfiguresFilterAttributes;
use Hypervel\Scout\Contracts\DeletesByFilter;
use Hypervel\Scout\Contracts\IssuesScopedSearchKeys;
use Hypervel\Scout\Contracts\PreparesPartitionedSearch;
use Hypervel\Scout\Contracts\SearchableInterface;
use Hypervel\Scout\Contracts\UpdatesIndexSettings;
use Hypervel\Scout\Engines\CollectionEngine;
use Hypervel\Scout\Engines\DatabaseEngine;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Engines\NullEngine;
use Hypervel\Scout\Integrations\Tenancy\Exceptions\TenantScoutException;
use Hypervel\Scout\Searchable;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use ReflectionClass;

use function array_diff;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_push;
use function class_exists;
use function get_debug_type;
use function in_array;
use function is_a;
use function is_array;
use function is_string;
use function reset;
use function spl_object_id;
use function trim;

class ScoutConfiguration
{
    public const string TENANT_FIELD = '__tenant_id';

    public const int DEFAULT_CREDENTIAL_TTL_SECONDS = 300;

    /**
     * Tenant-scoped trait membership by model class.
     *
     * @var array<class-string<Model>, bool>
     */
    protected array $tenantScoped = [];

    /**
     * Cached conventional model directory membership by model class.
     *
     * @var array<class-string<Model>, bool>
     */
    protected array $conventionalModels = [];

    /**
     * Create the Scout configuration owner.
     */
    public function __construct(
        protected Repository $config,
        protected ModelDiscovery $discovery,
    ) {
    }

    /**
     * Validate explicitly configured models and credential settings without walking model directories.
     */
    public function validateConfigured(): void
    {
        $validated = $this->validateModelSet($this->configuredModels(), requirePurgeCapability: false);
        $this->validateCredentials($validated);
    }

    /**
     * Validate the complete tenant Scout configuration, including discovered conventional models.
     */
    public function validate(bool $requirePurgeCapability = false): void
    {
        $validated = $this->validateModelSet($this->models(), $requirePurgeCapability);
        $this->validateCredentials($validated);
    }

    /**
     * Validate engine capabilities, index prefixes, and per-engine index ownership for a set of models.
     *
     * @param array<class-string<Model&SearchableInterface>, Model&SearchableInterface> $models
     * @return array<class-string<Model&SearchableInterface>, array{model: Model&SearchableInterface, engine: Engine, external: bool, write: string, indexes: non-empty-list<string>}>
     */
    public function validateModelSet(
        array $models,
        bool $requirePurgeCapability = false,
    ): array {
        $ownersByEngine = [];
        $validated = [];
        $declarations = $this->declarations();
        $prefix = $this->config->string('scout.prefix');

        foreach ($models as $modelClass => $model) {
            $engine = $model->searchableUsing();
            $isExternal = $this->ensurePartitionedEngine($engine, $modelClass);

            if ($isExternal && $requirePurgeCapability && ! $engine instanceof DeletesByFilter) {
                throw TenantScoutException::unsupportedPurgeEngine($modelClass, $engine::class);
            }

            if ($isExternal && $engine instanceof UpdatesIndexSettings && ! $engine instanceof ConfiguresFilterAttributes) {
                throw TenantScoutException::unsupportedSettingsEngine($modelClass, $engine::class);
            }

            $targets = $this->resolveModelTargets($modelClass, $model, $declarations);
            $validated[$modelClass] = [
                'model' => $model,
                'engine' => $engine,
                'external' => $isExternal,
                'write' => $targets['write'],
                'indexes' => $targets['indexes'],
            ];

            if (! $isExternal) {
                continue;
            }

            if (
                $engine instanceof UpdatesIndexSettings
                && $targets['read'] !== $targets['write']
                && $prefix !== ''
                && ! Str::startsWith($targets['read'], $prefix)
            ) {
                throw MisconfigurationException::because(
                    "Scout read index [{$targets['read']}] for [{$modelClass}] must include configured prefix [{$prefix}] because distinct searchableAs() targets are added to native settings by effective name.",
                );
            }

            $engineId = spl_object_id($engine);

            foreach ($targets['indexes'] as $index) {
                if (isset($ownersByEngine[$engineId][$index])) {
                    $existingClass = $ownersByEngine[$engineId][$index];

                    throw MisconfigurationException::because(
                        "Scout index [{$index}] is claimed by both [{$existingClass}] and [{$modelClass}]. Give every tenant-searchable index exactly one model owner.",
                    );
                }

                $ownersByEngine[$engineId][$index] = $modelClass;
            }
        }

        return $validated;
    }

    /**
     * Return every declared and discovered tenant-searchable model instance keyed by class.
     *
     * @return array<class-string<Model&SearchableInterface>, Model&SearchableInterface>
     */
    public function models(): array
    {
        $models = $this->declaredModels();

        foreach ($this->discovery->discover() as $modelClass) {
            if (isset($models[$modelClass])) {
                continue;
            }

            if (
                ! isset(class_uses_recursive($modelClass)[Searchable::class])
                || ! $this->isTenantScoped($modelClass)
            ) {
                continue;
            }

            /** @var class-string<Model&SearchableInterface> $modelClass */
            $models[$modelClass] = new $modelClass;
        }

        return $models;
    }

    /**
     * Return every explicitly declared model instance keyed by class.
     *
     * @return array<class-string<Model&SearchableInterface>, Model&SearchableInterface>
     */
    public function declaredModels(): array
    {
        $models = [];

        foreach (array_keys($this->declarations()) as $modelClass) {
            $validatedClass = $this->validateModelClass($modelClass);
            $models[$validatedClass] = new $validatedClass;
        }

        return $models;
    }

    /**
     * Resolve and validate the shared external engine and unique effective indexes for direct-search credentials.
     *
     * @param null|array<class-string<Model&SearchableInterface>, array{model: Model&SearchableInterface, engine: Engine, external: bool, write: string, indexes: non-empty-list<string>}> $validatedModels
     * @return null|array{engine: Engine&IssuesScopedSearchKeys, indexes: non-empty-list<string>}
     */
    public function resolveCredentialTarget(?array $validatedModels = null): ?array
    {
        $credentialModels = $this->credentialModelClasses();

        if ($credentialModels === []) {
            return null;
        }

        $validatedModels ??= $this->validateModelSet(
            $this->configuredModels($credentialModels),
            requirePurgeCapability: false,
        );

        $credentialEngine = null;
        $indexes = [];

        foreach ($credentialModels as $modelClass) {
            $entry = $validatedModels[$modelClass]
                ?? throw MisconfigurationException::because(
                    "Scout credential model [{$modelClass}] must be in a conventional Models directory or declared in [scout.tenancy.models].",
                );
            $engine = $entry['engine'];

            if (! $entry['external'] || ! $engine instanceof IssuesScopedSearchKeys) {
                throw MisconfigurationException::because(
                    "Scout credential model [{$modelClass}] must use an external engine implementing [" . IssuesScopedSearchKeys::class . '].',
                );
            }

            if ($credentialEngine !== null && $credentialEngine !== $engine) {
                throw MisconfigurationException::because(
                    'Scout credential models must use one external engine because one credential cannot span search services.',
                );
            }

            $credentialEngine = $engine;
            array_push($indexes, ...$entry['indexes']);
        }

        /** @var Engine&IssuesScopedSearchKeys $credentialEngine */
        /** @var non-empty-list<string> $indexes */
        return [
            'engine' => $credentialEngine,
            'indexes' => $indexes,
        ];
    }

    /**
     * Return explicitly declared models plus any admitted credential models without walking directories.
     *
     * @param null|list<class-string<Model&SearchableInterface>> $credentialModels
     * @return array<class-string<Model&SearchableInterface>, Model&SearchableInterface>
     */
    protected function configuredModels(?array $credentialModels = null): array
    {
        $models = $this->declaredModels();

        foreach ($credentialModels ?? $this->credentialModelClasses() as $modelClass) {
            if (isset($models[$modelClass])) {
                continue;
            }

            if (! $this->isInConventionalDirectory($modelClass)) {
                throw MisconfigurationException::because(
                    "Scout credential model [{$modelClass}] must be in a conventional Models directory or declared in [scout.tenancy.models].",
                );
            }

            $validatedClass = $this->validateModelClass($modelClass);
            $models[$validatedClass] = new $validatedClass;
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
     * Determine whether a tenant-scoped model is admitted via explicit declaration or conventional directory.
     *
     * @param class-string<Model> $modelClass
     */
    public function isModelAdmitted(string $modelClass): bool
    {
        if (array_key_exists($modelClass, $this->declarations())) {
            return true;
        }

        return $this->isInConventionalDirectory($modelClass);
    }

    /**
     * Ensure a tenant-scoped model is admitted before dispatching an external operation.
     */
    public function ensureModelIsAdmitted(Model $model): void
    {
        if (! $this->isModelAdmitted($model::class)) {
            throw TenantScoutException::undeclaredModel($model::class);
        }
    }

    /**
     * Determine whether an engine is local and needs no external tenant partitioning.
     */
    public function isLocalEngine(Engine $engine): bool
    {
        return $engine instanceof DatabaseEngine
            || $engine instanceof CollectionEngine
            || $engine instanceof NullEngine;
    }

    /**
     * Verify that an engine is either local or implements PreparesPartitionedSearch.
     *
     * Returns true when the engine is external and supported, or false when local.
     */
    public function ensurePartitionedEngine(Engine $engine, string $model): bool
    {
        if ($this->isLocalEngine($engine)) {
            return false;
        }

        if (! $engine instanceof PreparesPartitionedSearch) {
            throw TenantScoutException::unsupportedEngine($model, $engine::class);
        }

        return true;
    }

    /**
     * Return the owning model for an effective index on the given engine.
     *
     * @return null|(Model&SearchableInterface)
     */
    public function ownerOf(string $index, Engine $engine): ?Model
    {
        $declarations = $this->declarations();

        foreach ($this->models() as $modelClass => $model) {
            if ($model->searchableUsing() !== $engine) {
                continue;
            }

            if (in_array($index, $this->resolveModelTargets($modelClass, $model, $declarations)['indexes'], true)) {
                return $model;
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
        $models = $this->config->array('scout.tenancy.credentials.models', []);

        if (! array_is_list($models)) {
            throw MisconfigurationException::because(
                'scout.tenancy.credentials.models must be a list of model classes.',
            );
        }

        $validated = [];

        foreach ($models as $model) {
            if (! is_string($model) || $model === '') {
                throw MisconfigurationException::because(
                    'scout.tenancy.credentials.models must contain only non-empty model class names.',
                );
            }

            if (in_array($model, $validated, true)) {
                throw MisconfigurationException::because(
                    "Scout credential model [{$model}] is declared more than once.",
                );
            }

            /** @var class-string<Model&SearchableInterface> $model */
            $validated[] = $model;
        }

        return $validated;
    }

    /**
     * Validate configured direct-search credential models and TTL.
     *
     * @param array<class-string<Model&SearchableInterface>, array{model: Model&SearchableInterface, engine: Engine, external: bool, write: string, indexes: non-empty-list<string>}> $validatedModels
     */
    protected function validateCredentials(array $validatedModels): void
    {
        $this->resolveCredentialTarget($validatedModels);

        if ($this->config->integer('scout.tenancy.credentials.ttl_seconds', self::DEFAULT_CREDENTIAL_TTL_SECONDS) <= 0) {
            throw MisconfigurationException::because(
                'scout.tenancy.credentials.ttl_seconds must be a positive integer.',
            );
        }
    }

    /**
     * Resolve and validate the write, read, and additional effective indexes for a model once.
     *
     * @param class-string<Model&SearchableInterface> $modelClass
     * @param Model&SearchableInterface $model
     * @param array<mixed, mixed> $declarations
     * @return array{write: string, read: string, indexes: non-empty-list<string>}
     */
    protected function resolveModelTargets(
        string $modelClass,
        Model $model,
        array $declarations,
    ): array {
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

        if (array_key_exists($modelClass, $declarations)) {
            foreach ($this->additionalIndexes($modelClass, $declarations[$modelClass]) as $additionalIndex) {
                if (in_array($additionalIndex, $indexes, true)) {
                    throw MisconfigurationException::because(
                        "Scout additional index [{$additionalIndex}] for [{$modelClass}] repeats an index inferred from indexableAs() or searchableAs().",
                    );
                }

                $indexes[] = $additionalIndex;
            }
        }

        return [
            'write' => $writeIndex,
            'read' => $readIndex,
            'indexes' => $indexes,
        ];
    }

    /**
     * Validate that a value names an instantiable tenant-scoped Searchable model.
     *
     * @return class-string<Model&SearchableInterface>
     */
    protected function validateModelClass(mixed $modelClass): string
    {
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
        return $modelClass;
    }

    /**
     * Check and cache whether a class lives in a conventional model directory.
     */
    protected function isInConventionalDirectory(string $modelClass): bool
    {
        if (! class_exists($modelClass) || ! is_a($modelClass, Model::class, true)) {
            return false;
        }

        /** @var class-string<Model> $modelClass */
        return $this->conventionalModels[$modelClass] ??= $this->discovery->isInConventionalDirectory($modelClass);
    }

    /**
     * Return the raw model declarations.
     *
     * @return array<mixed, mixed>
     */
    protected function declarations(): array
    {
        return $this->config->array('scout.tenancy.models', []);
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

        $prefix = $this->config->string('scout.prefix');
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
