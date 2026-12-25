<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Closure;
use Hypervel\Console\GeneratorCommand;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Support\Collection as BaseCollection;
use Hypervel\Support\Facades\Gate;
use Hypervel\Support\Str;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use SplFileObject;

use function array_any;
use function array_column;
use function array_filter;
use function array_flip;
use function array_replace;
use function class_exists;
use function count;
use function get_class_methods;
use function Hypervel\Support\enum_value;
use function in_array;
use function interface_exists;
use function is_a;
use function is_array;
use function is_dir;
use function is_numeric;
use function is_object;
use function is_string;
use function ltrim;
use function preg_match;
use function str_contains;
use function str_replace;
use function stripos;
use function trim;

class ModelInspector
{
    /**
     * The methods that can be called in a model to indicate a relation.
     *
     * @var list<string>
     */
    protected array $relationMethods = [
        'hasMany',
        'hasManyThrough',
        'hasOneThrough',
        'belongsToMany',
        'hasOne',
        'belongsTo',
        'morphOne',
        'morphTo',
        'morphMany',
        'morphToMany',
        'morphedByMany',
    ];

    /**
     * Create a new model inspector instance.
     */
    public function __construct(
        protected Application $app,
    ) {
    }

    /**
     * Extract model details for the given model.
     *
     * @param class-string<Model>|string $model
     *
     * @throws BindingResolutionException
     */
    public function inspect(string $model, ?string $connection = null): ModelInfo
    {
        $class = $this->qualifyModel($model);

        // build() instead of make() — this is a throwaway instance for inspection,
        // and setConnection() below mutates it, which would pollute a shared singleton.
        /** @var Model $model */
        $model = $this->app->build($class);

        if ($connection !== null) {
            $model->setConnection($connection);
        }

        return new ModelInfo(
            class: $model::class,
            database: $model->getConnection()->getName(),
            table: $model->getConnection()->getTablePrefix() . $model->getTable(),
            policy: $this->getPolicy($model),
            attributes: $this->getAttributes($model),
            relations: $this->getRelations($model),
            events: $this->getEvents($model),
            observers: $this->getObservers($model),
            collection: $this->getCollectedBy($model),
            builder: $this->getBuilder($model),
            resource: $this->getResource($model),
        );
    }

    /**
     * Get the column attributes for the given model.
     *
     * @return BaseCollection<int, array<string, mixed>>
     */
    protected function getAttributes(Model $model): BaseCollection
    {
        $connection = $model->getConnection();
        $schema = $connection->getSchemaBuilder();
        $table = $model->getTable();
        $columns = $schema->getColumns($table);
        $indexes = $schema->getIndexes($table);

        return (new BaseCollection($columns))
            ->map(fn ($column) => [
                'name' => $column['name'],
                'type' => $column['type'],
                'increments' => $column['auto_increment'],
                'nullable' => $column['nullable'],
                'default' => $this->getColumnDefault($column, $model),
                'unique' => $this->columnIsUnique($column['name'], $indexes),
                'fillable' => $model->isFillable($column['name']),
                'hidden' => $this->attributeIsHidden($column['name'], $model),
                'appended' => null,
                'cast' => $this->getCastType($column['name'], $model),
            ])
            ->merge($this->getVirtualAttributes($model, $columns));
    }

    /**
     * Get the virtual (non-column) attributes for the given model.
     *
     * @param array<int, array<string, mixed>> $columns
     * @return BaseCollection<int, array<string, mixed>>
     */
    protected function getVirtualAttributes(Model $model, array $columns): BaseCollection
    {
        $class = new ReflectionClass($model);

        return (new BaseCollection($class->getMethods()))
            ->reject(
                fn (ReflectionMethod $method) => $method->isStatic()
                    || $method->isAbstract()
                    || $method->getDeclaringClass()->getName() === Model::class
            )
            ->mapWithKeys(function (ReflectionMethod $method) use ($model) {
                if (preg_match('/^get(.+)Attribute$/', $method->getName(), $matches) === 1) {
                    return [Str::snake($matches[1]) => 'accessor'];
                }
                if ($model->hasAttributeMutator($method->getName())) {
                    return [Str::snake($method->getName()) => 'attribute'];
                }
                return [];
            })
            ->diffKeys(array_column($columns, 'name', 'name'))
            ->map(function (string $cast, int|string $name) use ($model): array {
                $name = (string) $name;

                return [
                    'name' => $name,
                    'type' => null,
                    'increments' => false,
                    'nullable' => null,
                    'default' => null,
                    'unique' => null,
                    'fillable' => $model->isFillable($name),
                    'hidden' => $this->attributeIsHidden($name, $model),
                    'appended' => $model->hasAppended($name),
                    'cast' => $cast,
                ];
            })
            ->values();
    }

    /**
     * Get the relations from the given model.
     *
     * @return BaseCollection<int, array{name: string, type: string, related: class-string<Model>}>
     */
    protected function getRelations(Model $model): BaseCollection
    {
        return (new BaseCollection(get_class_methods($model)))
            ->map(fn ($method) => new ReflectionMethod($model, $method))
            ->reject(
                fn (ReflectionMethod $method) => $method->isStatic()
                    || $method->isAbstract()
                    || $method->getDeclaringClass()->getName() === Model::class
                    || $method->getNumberOfParameters() > 0
            )
            ->filter(function (ReflectionMethod $method) {
                $returnType = $method->getReturnType();

                if ($returnType !== null) {
                    $types = $returnType instanceof ReflectionUnionType ? $returnType->getTypes() : [$returnType];

                    if (array_any($types, static fn (ReflectionType $type) => $type instanceof ReflectionNamedType
                        && ! $type->isBuiltin() && is_a($type->getName(), Relation::class, true))) {
                        return true;
                    }

                    // A method that uses a relationship may perform a write instead of returning it.
                    if (! array_any($types, static fn (ReflectionType $type) => ! $type instanceof ReflectionNamedType
                        || in_array($type->getName(), ['mixed', 'object'], true)
                        || (! $type->isBuiltin() && interface_exists($type->getName())))) {
                        return false;
                    }
                }

                // @phpstan-ignore argument.type (reflected userland methods have filenames)
                $file = new SplFileObject($method->getFileName());
                $file->seek($method->getStartLine() - 1);
                $code = '';
                while ($file->key() < $method->getEndLine()) {
                    // @phpstan-ignore argument.type (the default file flags yield text within the method's lines)
                    $code .= trim($file->current());
                    $file->next();
                }

                return stripos($code, 'return') !== false
                    && array_any($this->relationMethods, static fn ($relationMethod) => str_contains($code, '$this->' . $relationMethod . '('));
            })
            ->map(function (ReflectionMethod $method) use ($model) {
                $relation = $method->invoke($model);

                if (! $relation instanceof Relation) {
                    return null;
                }

                return [
                    'name' => $method->getName(),
                    'type' => Str::afterLast($relation::class, '\\'),
                    'related' => $relation->getRelated()::class,
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * Get the first policy associated with this model.
     *
     * @return null|class-string
     */
    protected function getPolicy(Model $model): ?string
    {
        $policy = Gate::getPolicyFor($model::class);

        return $policy ? $policy::class : null;
    }

    /**
     * Get the events that the model dispatches.
     *
     * @return BaseCollection<int, array{event: string, class: string}>
     */
    protected function getEvents(Model $model): BaseCollection
    {
        return (new BaseCollection($model->dispatchesEvents()))
            ->map(fn (string $class, string $event) => [
                'event' => $event,
                'class' => $class,
            ])->values();
    }

    /**
     * Get the observers watching this model.
     *
     * @return BaseCollection<int, array{event: string, observer: array<int, string>}>
     *
     * @throws BindingResolutionException
     */
    protected function getObservers(Model $model): BaseCollection
    {
        $listeners = $this->app->make('events')->getRawListeners();

        // Get the Eloquent observers for this model...
        $listeners = array_filter($listeners, function ($v, $key) use ($model) {
            return Str::startsWith($key, 'eloquent.') && Str::endsWith($key, $model::class);
        }, ARRAY_FILTER_USE_BOTH);

        // Format listeners Eloquent verb => Observer methods...
        $extractVerb = function ($key) {
            preg_match('/eloquent\.([a-zA-Z]+): /', $key, $matches);

            return $matches[1] ?? '?';
        };

        $formatted = [];

        foreach ($listeners as $key => $observerMethods) {
            $observers = [];

            foreach ($observerMethods as $observer) {
                if (is_string($observer)) {
                    $observers[] = $observer;
                } elseif ($observer instanceof Closure) {
                    $observers[] = 'Closure';
                } elseif (is_object($observer)) {
                    $observers[] = $observer::class . '@__invoke';
                } elseif (is_array($observer)) {
                    $class = is_object($observer[0]) ? $observer[0]::class : $observer[0];
                    $observers[] = $class . '@' . $observer[1];
                }
            }

            $formatted[] = [
                'event' => $extractVerb($key),
                'observer' => $observers,
            ];
        }

        return new BaseCollection($formatted);
    }

    /**
     * Get the collection class being used by the model.
     *
     * @return class-string<Collection<*, *>>
     */
    protected function getCollectedBy(Model $model): string
    {
        return $model->newCollection()::class;
    }

    /**
     * Get the builder class being used by the model.
     *
     * @return class-string<Builder<*>>
     */
    protected function getBuilder(Model $model): string
    {
        return $model->newQuery()::class;
    }

    /**
     * Get the class used for JSON response transforming.
     *
     * @return null|class-string<JsonResource>
     */
    protected function getResource(Model $model): ?string
    {
        return rescue(static fn () => $model->toResource()::class, null, false);
    }

    /**
     * Qualify the given model class base name.
     *
     * @see GeneratorCommand
     */
    protected function qualifyModel(string $model): string
    {
        if (str_contains($model, '\\') && class_exists($model)) {
            return $model;
        }

        $model = ltrim($model, '\/');

        $model = str_replace('/', '\\', $model);

        $rootNamespace = $this->app->getNamespace();

        if (Str::startsWith($model, $rootNamespace)) {
            return $model;
        }

        return is_dir(app_path('Models'))
            ? $rootNamespace . 'Models\\' . $model
            : $rootNamespace . $model;
    }

    /**
     * Get the cast type for the given column.
     */
    protected function getCastType(string $column, Model $model): ?string
    {
        if ($model->hasGetMutator($column) || $model->hasSetMutator($column)) {
            return 'accessor';
        }

        if ($model->hasAttributeMutator($column)) {
            return 'attribute';
        }

        return $this->getCastsWithDates($model)->get($column) ?? null;
    }

    /**
     * Get the model casts, including any date casts.
     *
     * @return BaseCollection<array-key, string>
     */
    protected function getCastsWithDates(Model $model): BaseCollection
    {
        $dates = [];

        foreach ($model->getDates() as $column) {
            if ($column !== null && $column !== '') {
                $dates[$column] = 'datetime';
            }
        }

        return new BaseCollection(array_replace($dates, $model->getCasts()));
    }

    /**
     * Determine if the given attribute is hidden.
     */
    protected function attributeIsHidden(string $attribute, Model $model): bool
    {
        $visible = $model->getVisible();

        // Match the array keys used by getArrayableItems() for numeric column names.
        if (is_numeric($attribute)) {
            return isset(array_flip($model->getHidden())[$attribute])
                || ($visible !== [] && ! isset(array_flip($visible)[$attribute]));
        }

        return in_array($attribute, $model->getHidden(), true)
            || ($visible !== [] && ! in_array($attribute, $visible, true));
    }

    /**
     * Get the default value for the given column.
     *
     * @param array<string, mixed> $column
     */
    protected function getColumnDefault(array $column, Model $model): mixed
    {
        $attributeDefault = $model->getAttributes()[$column['name']] ?? null;

        return enum_value($attributeDefault) ?? $column['default'];
    }

    /**
     * Determine if the given attribute is unique.
     *
     * @param array<int, array<string, mixed>> $indexes
     */
    protected function columnIsUnique(string $column, array $indexes): bool
    {
        return (new BaseCollection($indexes))->contains(
            fn ($index) => count($index['columns']) === 1 && $index['columns'][0] === $column && $index['unique'] && ! $index['partial']
        );
    }
}
